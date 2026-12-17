<?php

namespace App\Services;

use App\Models\Certificate;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Perlindungan privasi (UU PDP) dan anti-enumerasi pada lookup verifikasi sertifikat publik:
 * - Tracking miss per IP: setelah ~5 pencarian tidak ditemukan, mewajibkan Cloudflare Turnstile
 *   (atau tantangan fallback bertanda tangan HMAC bila kunci Turnstile belum diisi).
 * - Penyamaran nama pemegang sertifikat (mis. "Hans Pratama" -> "Hans P****") untuk
 *   pencarian publik anonim, sementara admin terautentikasi dan cap SHA-256 tetap utuh.
 *
 * Wave-27: method captcha pendaftaran (`makeRegistrationChallenge` /
 * `verifyRegistrationChallenge`) memakai mesin fallback HMAC+PoW yang sama,
 * diikat ke `user_uid` + action `registration`, TTL 10 menit.
 */
class VerificationSecurityService
{
    public const REGISTRATION_ACTION = 'registration';
    /** Kunci cache penghitung miss global lintas IP. */
    private const GLOBAL_MISS_KEY = 'dmi:verify:global_misses';

    public function missThreshold(): int
    {
        return max(1, (int) config('services.turnstile.miss_threshold', 5));
    }

    /**
     * Ambang total miss lintas IP sebelum tantangan diberlakukan untuk semua.
     * Lalu lintas normal situs ini hanya beberapa pencarian per jam, jadi angka
     * ini jauh di atas pemakaian wajar namun cukup rendah untuk memotong
     * enumerasi terdistribusi.
     */
    public function globalMissThreshold(): int
    {
        return max(10, (int) config('services.turnstile.global_miss_threshold', 150));
    }

    public function missTtlMinutes(): int
    {
        return max(1, (int) config('services.turnstile.miss_ttl_minutes', 15));
    }

    public function turnstileSiteKey(): string
    {
        return trim((string) config('services.turnstile.site_key', ''));
    }

    public function turnstileSecretKey(): string
    {
        return trim((string) config('services.turnstile.secret_key', ''));
    }

    public function isTurnstileConfigured(): bool
    {
        return $this->turnstileSiteKey() !== '' && $this->turnstileSecretKey() !== '';
    }

    public function shouldMaskHolder(Request $request): bool
    {
        if (! (bool) config('services.turnstile.mask_holder', true)) {
            return false;
        }

        return ! $this->isAdminViewer($request);
    }

    public function isAdminViewer(Request $request): bool
    {
        $user = $request->user() ?? $request->user('sanctum');

        if (! $user instanceof User) {
            return false;
        }

        // Gerbang yang SAMA dengan EnsureAdmin/EnsureAdminWeb (role admin DAN
        // baris allowlist ber-uid sama). Dulu hanya `$user->isAdmin()` alias
        // cek kolom role, sehingga akun ber-role admin tanpa baris allowlist
        // tetap melihat nama pemegang sertifikat tanpa masking dan melewati
        // tantangan verifikasi — dua efek yang justru dikunci oleh allowlist.
        return \App\Models\Admin::grantsAdmin($user);
    }

    public function maskHolderName(string $name): string
    {
        $clean = preg_replace('/\s+/u', ' ', trim($name)) ?? '';
        if ($clean === '') {
            return '';
        }

        $words = preg_split('/\s+/u', $clean) ?: [];
        $count = count($words);

        if ($count === 1) {
            $single = $words[0];
            $keep = mb_strlen($single) >= 5 ? 2 : 1;

            return mb_substr($single, 0, $keep).'****';
        }

        $first = $words[0];
        $maskedTail = [];
        for ($i = 1; $i < $count; $i++) {
            $word = $words[$i];
            if ($word === '') {
                continue;
            }
            $maskedTail[] = mb_substr($word, 0, 1).'****';
        }

        return $maskedTail === [] ? $first : $first.' '.implode(' ', $maskedTail);
    }

    /**
     * Cap integritas SHA-256 atas data kredensial.
     *
     * NAMA PEMEGANG SENGAJA TIDAK DISERTAKAN. Dulu payload-nya menyertakan
     * `holder`; akibatnya, karena semua field lain tampil publik, siapa pun bisa
     * menebak nama belakang lalu menghitung SHA-256 sendiri untuk memastikan
     * tebakan benar — masking "Hans P****" jadi tidak ada gunanya. Penyerang
     * cukup mengiterasi kamus nama.
     *
     * Alternatif yang sempat dipakai (HMAC dengan app.key) juga ditolak: rotasi
     * APP_KEY akan mengubah cap SELURUH sertifikat, sehingga lembar yang sudah
     * dicetak tidak lagi cocok dengan basis data.
     *
     * Yang tetap terbinding: ID, skema, grup unit, tanggal terbit, dan nomor
     * registrasi BNSP — cukup untuk mendeteksi perubahan data kredensial.
     * Nama diverifikasi secara visual (masked/penuh) di halaman yang sama.
     */
    /** Versi skema cap integritas. Naikkan bila urutan/isi field berubah. */
    public const DIGEST_VERSION = 'v2';

    /**
     * Payload kanonik cap integritas.
     *
     * WAJIB memuat identitas pemegang, masa berlaku, dan status:
     * - tanpa `holder`, siapa pun bisa mengganti nama pada sertifikat cetak dan
     *   cap lama tetap "cocok" — cap tidak membuktikan pemiliknya;
     * - tanpa `status`, sertifikat yang dicabut bisa disajikan sebagai active
     *   dengan cap yang sama, sehingga overlay REVOKED tidak pernah muncul.
     *
     * Urutan field adalah kontrak: jangan diubah tanpa menaikkan DIGEST_VERSION.
     */
    public function certificateDigestPayload(Certificate $certificate): string
    {
        return implode('|', [
            self::DIGEST_VERSION,
            strtoupper((string) $certificate->cert_id),
            (string) $certificate->holder,
            (string) $certificate->scheme,
            (string) $certificate->unit_group,
            $certificate->issued?->format('Y-m-d') ?? '',
            (string) $certificate->valid_label,
            (string) $certificate->reg_bnsp,
            (string) $certificate->status,
        ]);
    }

    /**
     * Cap integritas = HMAC-SHA256 dengan kunci aplikasi.
     *
     * Kenapa HMAC, bukan SHA-256 biasa atas payload yang memuat nama: hash
     * tanpa kunci atas nama lengkap bisa diuji offline dengan daftar nama
     * Indonesia, sehingga penonton anonim dapat membuka masking UU PDP.
     * Dengan HMAC, cap tetap mengikat nama (diubah -> cap berubah) tetapi
     * tidak bisa dipakai untuk menebak nama.
     *
     * Konsekuensi: klien TIDAK boleh menghitung cap sendiri; nilainya selalu
     * dari server (API/HTML) dan hanya bisa dibandingkan, bukan direkonstruksi.
     */
    public function certificateDigestHex(Certificate $certificate): string
    {
        return strtoupper(hash_hmac('sha256', $this->certificateDigestPayload($certificate), $this->digestKey()));
    }

    private function digestKey(): string
    {
        // Kunci turunan dari APP_KEY: rotasi APP_KEY mengubah semua cap (dan
        // memang seharusnya — cap lama tidak lagi dipercaya).
        return hash('sha256', 'dmi-cert-digest|'.(string) config('app.key'), true);
    }

    public function formatGroupedDigest(string $hex): string
    {
        return trim(chunk_split(strtoupper(trim($hex)), 8, ' '));
    }

    public function missCount(string $ip): int
    {
        return (int) Cache::get($this->missKey($ip), 0);
    }

    /**
     * Jumlah tebakan salah dari SELURUH IP dalam jendela waktu yang sama.
     *
     * Pembatas per IP saja tidak menahan enumerasi terdistribusi: penyerang
     * dengan 1.000 IP masing-masing hanya perlu 5 tebakan sebelum tantangan
     * muncul, sehingga total 5.000 ID bisa diuji tanpa satu pun PoW. Ambang
     * global ini menutup celah tersebut — begitu total miss melonjak, SEMUA
     * pengunjung diminta menyelesaikan tantangan, sehingga biaya enumerasi
     * menjadi linear terhadap jumlah PoW yang harus diselesaikan.
     */
    public function globalMissCount(): int
    {
        return (int) Cache::get(self::GLOBAL_MISS_KEY, 0);
    }

    public function requiresChallenge(string $ip): bool
    {
        return $this->missCount($ip) >= $this->missThreshold()
            || $this->successCount($ip) >= $this->successThreshold()
            || $this->globalMissCount() >= $this->globalMissThreshold();
    }

    /**
     * Apakah tantangan wajib untuk ID tertentu.
     *
     * ID format lama (tanpa blok acak) berurutan sehingga bisa dienumerasi:
     * penyerang cukup mengiterasi 0001..9999. Karena itu SETIAP pencarian
     * dengan ID format lama langsung diwajibkan tantangan, tanpa menunggu
     * lima miss dulu — biaya PoW melekat pada tiap tebakan, bukan pada tiap
     * lima tebakan.
     */
    public function requiresChallengeForId(string $ip, ?string $certId): bool
    {
        if ($this->requiresChallenge($ip)) {
            return true;
        }

        if ($certId === null || $certId === '') {
            return false;
        }

        if (IdentifierService::isLegacyCertificateId($certId)) {
            return (bool) config('services.turnstile.challenge_legacy_ids', true);
        }

        return false;
    }

    /**
     * Catat SATU lookup (berhasil maupun tidak).
     *
     * Sebelumnya hanya lookup yang gagal (404) yang dihitung. Akibatnya
     * penyerang yang menebak ID valid — atau yang memakai ID miliknya sendiri
     * untuk menguji — tidak pernah menaikkan penghitung, sehingga PoW bisa
     * dihindari sepenuhnya. Sekarang setiap pencarian berbiaya.
     */
    public function recordLookup(string $ip, bool $success = false): int
    {
        // Lookup BERHASIL dihitung terpisah dengan ambang jauh lebih tinggi.
        // Dulu semua lookup berbagi satu penghitung: lima verifikasi sah dari
        // satu kantor/sekolah (satu IP publik) langsung memicu PoW untuk semua
        // orang di IP itu. Penyerang yang menguji ID valid tetap tertahan karena
        // ambang sukses 30x lebih tinggi dan penghitung global tidak berubah.
        if ($success) {
            $successKey = $this->successKey($ip);
            Cache::add($successKey, 0, now()->addMinutes($this->missTtlMinutes()));
            $count = (int) Cache::increment($successKey);

            // Kumulatif tetap dihitung: dipakai untuk kesulitan PoW adaptif.
            $cumulativeKey = $this->cumulativeKey($ip);
            Cache::add($cumulativeKey, 0, now()->addHours(6));
            Cache::increment($cumulativeKey);

            // Lookup berhasil TIDAK menaikkan penghitung miss/global; kalau ikut,
            // lima verifikasi sah langsung memicu PoW untuk seluruh IP.
            return $count;
        }

        $key = $this->missKey($ip);
        $ttl = now()->addMinutes($this->missTtlMinutes());
        Cache::add($key, 0, $ttl);
        $count = (int) Cache::increment($key);

        // Penghitung kumulatif untuk kesulitan PoW adaptif. SENGAJA tidak
        // di-reset oleh clearMisses(): kalau ikut di-reset, menyelesaikan satu
        // tantangan akan mengembalikan kesulitan ke basis sehingga kenaikan
        // bertahap tidak pernah tercapai.
        $cumulativeKey = $this->cumulativeKey($ip);
        Cache::add($cumulativeKey, 0, now()->addHours(6));
        Cache::increment($cumulativeKey);

        // Penghitung global sengaja TIDAK di-reset oleh clearMisses(): satu
        // pengunjung yang berhasil menyelesaikan tantangan tidak boleh
        // menghapus sinyal serangan yang sedang berlangsung.
        Cache::add(self::GLOBAL_MISS_KEY, 0, $ttl);
        $global = (int) Cache::increment(self::GLOBAL_MISS_KEY);

        if ($global === $this->globalMissThreshold()) {
            Log::warning('verify.enumeration_suspected', [
                'global_misses' => $global,
                'window_minutes' => $this->missTtlMinutes(),
                'threshold' => $this->globalMissThreshold(),
            ]);
        }

        return $count;
    }

    /**
     * Alias lama. Dipertahankan supaya pemanggil yang belum diperbarui tetap
     * menaikkan penghitung yang sama (bukan penghitung terpisah).
     */
    public function recordMiss(string $ip): int
    {
        return $this->recordLookup($ip);
    }

    /**
     * Satu tantangan selesai = satu tebakan "tertebus": kurangi penghitung
     * miss per-IP sebesar ambang (bukan nol penuh).
     *
     * clearMisses() lama menghapus penghitung (Cache::forget), sehingga
     * pemenang PoW menyenjata-turunkann gerbang per-IP dan sibling konkuren
     * yang mencapai cek gerbang sesudahnya selalu lolos tanpa token sama
     * sekali (fan-out OPFOR83-02) — bukan race used-key. Dengan decrement
     * sebesar missThreshold, solve hanya membeli tepat lookup yang
     * ditantang: counter kembali ke threshold-1 (atau 0 bila di bawah
     * ambang), sehingga lookup berikutnya digerbang lagi sampai miss baru
     * terkumpul. Sukses hit tetap gratis-hitung (jalur success terpisah,
     * {@see successThreshold()}); global & cumulative sengaja tidak
     * disentuh (kesulitan PoW tidak turun, sinyal serangan tidak terhapus).
     */
    public function clearMisses(string $ip): void
    {
        $key = $this->missKey($ip);
        $current = (int) Cache::get($key, 0);

        if ($current <= $this->missThreshold()) {
            // OPFOR102-03: turunkan sebesar 1, bukan forget penuh. Cabang ini
            // adalah jalur dominan (miss tepat di ambang yang me-arm gerbang,
            // lalu solve pertama): forget penuh membuat miss=0/req=false
            // sehingga sibling konkuren yang mencapai cek gerbang sesudah
            // pemenang lolos tanpa token sama sekali (fan-out 10/10x200 yang
            // terukur di HTTP). Turun 1 dari ambang menghentikan gerbang
            // untuk lookup yang ditantang ini saja; lookup berikutnya tetap
            // digerbang sampai miss baru terkumpul. Hanya miss==0 yang
            // boleh di-forget (tidak ada yang perlu dipertahankan).
            if ($current <= 0) {
                Cache::forget($key);

                return;
            }

            // wave-17 H3-01: decrement atomik menggantikan get/put yang
            // kehilangan update konkuren (terbukti di file & database store).
            Cache::decrement($key, 1);
            if ((int) Cache::get($key, 0) <= 0) {
                Cache::forget($key);
            }

            return;
        }

        Cache::decrement($key, $this->missThreshold());
        if ((int) Cache::get($key, 0) <= 0) {
            Cache::forget($key);
        }
    }

    public function verifyChallenge(Request $request, ?string $certId = null): bool
    {
        $ip = (string) ($request->ip() ?: '127.0.0.1');

        if ($this->isTurnstileConfigured()) {
            $rawToken = $request->input('cf-turnstile-response')
                ?? $request->input('turnstileToken')
                ?? $request->header('X-Turnstile-Token');
            $token = is_string($rawToken) ? trim($rawToken) : '';

            return $this->verifyTurnstileToken($token, $ip);
        }

        $rawChallengeToken = $request->input('_challenge_token')
            ?? $request->header('X-Verify-Challenge-Token');
        $rawChallengeAnswer = $request->input('_challenge_answer')
            ?? $request->header('X-Verify-Challenge-Answer');

        $challengeToken = is_string($rawChallengeToken) ? trim($rawChallengeToken) : '';
        $challengeAnswer = is_string($rawChallengeAnswer) ? trim($rawChallengeAnswer) : '';

        if ($challengeToken === '' || $challengeAnswer === '') {
            return false;
        }

        return $this->verifyFallbackChallenge($challengeToken, $challengeAnswer, $ip, $certId);
    }

    /**
     * @return array{mode:string, challenge:string, difficulty:int, token:string, prompt:string, siteKey:string}
     */
    public function makeRegistrationChallenge(string $userUid, string $ip): array
    {
        if ($this->isTurnstileConfigured()) {
            return [
                'mode' => 'turnstile',
                'challenge' => '',
                'difficulty' => 0,
                'token' => '',
                'prompt' => 'Selesaikan verifikasi keamanan untuk melanjutkan.',
                'siteKey' => $this->turnstileSiteKey(),
            ];
        }

        $challenge = bin2hex(random_bytes(16));
        $bits = $this->powBits($ip);
        $payload = $this->base64UrlEncode((string) json_encode([
            'c' => $challenge,
            'd' => $bits,
            'iat' => time(),
            'exp' => time() + 600,
            'act' => self::REGISTRATION_ACTION,
            'uid' => sha1($userUid),
        ]));
        $sig = hash_hmac('sha256', $payload, (string) config('app.key'));

        return [
            'mode' => 'pow',
            'challenge' => $challenge,
            'difficulty' => $bits,
            'token' => $payload.'.'.$sig,
            'prompt' => 'Bukti kerja anti-bot: perangkat Anda menghitung nonce SHA-256 ('.$bits.' bit).',
            'siteKey' => '',
        ];
    }

    public function verifyRegistrationChallenge(Request $request, string $userUid): bool
    {
        $ip = (string) ($request->ip() ?: '127.0.0.1');

        if ($this->isTurnstileConfigured()) {
            $rawToken = $request->input('cf-turnstile-response')
                ?? $request->input('turnstileToken')
                ?? $request->header('X-Turnstile-Token');
            $token = is_string($rawToken) ? trim($rawToken) : '';

            return $this->verifyTurnstileToken($token, $ip);
        }

        $rawChallengeToken = $request->input('_challenge_token')
            ?? $request->header('X-Registration-Challenge-Token');
        $rawChallengeAnswer = $request->input('_challenge_answer')
            ?? $request->header('X-Registration-Challenge-Answer');

        $challengeToken = is_string($rawChallengeToken) ? trim($rawChallengeToken) : '';
        $challengeAnswer = is_string($rawChallengeAnswer) ? trim($rawChallengeAnswer) : '';

        if ($challengeToken === '' || $challengeAnswer === '') {
            return false;
        }

        return $this->verifyRegistrationFallback($challengeToken, $challengeAnswer, $userUid);
    }

    /**
     * Refund klaim single-use token PoW pendaftaran: dipakai pemanggil yang
     * intakenya MELEMPAR ValidationException setelah verifikasi lolos, agar
     * retry terkoreksi dengan token sama bisa berjalan. Token yang dipakai
     * untuk submit sukses TIDAK direfund — replay tetap 422.
     */
    public function releaseRegistrationChallenge(Request $request): void
    {
        if ($this->isTurnstileConfigured()) {
            return;
        }

        $rawToken = $request->input('_challenge_token')
            ?? $request->header('X-Registration-Challenge-Token');
        $token = is_string($rawToken) ? trim($rawToken) : '';
        if ($token !== '') {
            Cache::forget('dmi:reg:pow:used:'.hash('sha256', $token));
        }
    }

    private function verifyRegistrationFallback(string $token, string $answer, string $userUid): bool
    {
        if (! str_contains($token, '.')) {
            return false;
        }

        [$payload, $sig] = explode('.', $token, 2);
        $expectedSig = hash_hmac('sha256', $payload, (string) config('app.key'));
        if (! hash_equals($expectedSig, $sig)) {
            return false;
        }

        $decoded = json_decode($this->base64UrlDecode($payload), true);
        if (! is_array($decoded)) {
            return false;
        }

        if ((int) ($decoded['exp'] ?? 0) < time()) {
            return false;
        }

        if (! hash_equals((string) ($decoded['act'] ?? ''), self::REGISTRATION_ACTION)) {
            return false;
        }

        if (! hash_equals((string) ($decoded['uid'] ?? ''), sha1($userUid))) {
            return false;
        }

        $challenge = (string) ($decoded['c'] ?? '');
        $bits = (int) ($decoded['d'] ?? 0);

        if (preg_match('/^[0-9a-f]{32}$/', $challenge) !== 1 || $bits < 1 || $bits > 28) {
            return false;
        }

        $nonce = trim($answer);
        if (preg_match('/^[0-9a-f]{1,16}$/', $nonce) !== 1) {
            return false;
        }

        $usedKey = 'dmi:reg:pow:used:'.hash('sha256', $token);
        if (! Cache::add($usedKey, 1, now()->addMinutes(10))) {
            return false;
        }

        if (! $this->powSatisfies($challenge, $nonce, $bits)) {
            Cache::forget($usedKey);

            return false;
        }

        return true;
    }

    /**
     * Jumlah bit kesulitan proof-of-work fallback (hashcash).
     *
     * 18 bit = rata-rata 262.144 hash SHA-256 per tantangan. Cukup berat untuk
     * enumerasi massal, tetap di bawah satu detik pada perangkat modern.
     */
    /**
     * Kesulitan PoW ADAPTIF.
     *
     * Basis 18 bit cukup untuk pengguna normal. Ketika satu IP sudah melakukan
     * banyak pencarian dalam jendela waktu ini, biaya per tantangan dinaikkan
     * bertahap sampai 24 bit — cukup berat untuk memindai registry, tetap
     * selesai di bawah beberapa detik pada perangkat modern.
     */
    public function powBits(?string $ip = null): int
    {
        // wave-17 H3-05/H3-06: cap 24 — pow-solver.js hanya sanggup ±2^26
        // percobaan; difficulty 28 tidak terpecahkan klien (2/3 gagal).
        $base = max(8, min(24, (int) config('services.turnstile.pow_bits', 18)));

        if ($ip === null || $ip === '') {
            return $base;
        }

        $lookups = $this->cumulativeLookups($ip);
        $surge = max(1, (int) config('services.turnstile.pow_surge_threshold', 20));

        if ($lookups < $surge) {
            return $base;
        }

        // +1 bit per 10 pencarian di atas ambang, dibatasi 24 bit.
        $extra = intdiv($lookups - $surge, 10) + 1;

        return max($base, min(24, $base + $extra));
    }

    /**
     * Buat tantangan fallback proof-of-work bertanda tangan HMAC saat TURNSTILE_* belum diisi.
     *
     * Sebelumnya tantangan ini berupa soal aritmetika ("Berapa hasil 5 + 7?")
     * sehingga jawabannya terbaca langsung dari pertanyaan: bot cukup mem-parse
     * angka pada HTML lalu mengirimkannya, tanpa biaya komputasi apa pun.
     * Sekarang klien harus mencari nonce yang membuat SHA-256(challenge.nonce)
     * berawalan nol sebanyak `difficulty` bit.
     *
     * TODO100 #43 (OPFOR123): token DIKAT pada certId yang ditantang
     * (`cert` = sha1(strtoupper(trim(certId)))) — tantangan yang dipanen untuk
     * sertifikat A tidak lagi bisa dibelanjakan untuk sertifikat B. CertId
     * kosong = tantangan generik (tetap sah untuk jalur lama yang belum
     * meneruskan certId; verifier menolak mismatch bila kedua sisi terikat).
     *
     * @return array{mode: string, challenge: string, difficulty: int, token: string, prompt: string}
     */
    public function makeFallbackChallenge(string $ip, ?string $certId = null): array
    {
        $challenge = bin2hex(random_bytes(16));
        $bits = $this->powBits($ip);
        $cert = $certId !== null && trim($certId) !== ''
            ? sha1(strtoupper(trim($certId)))
            : null;
        $payload = $this->base64UrlEncode((string) json_encode(array_filter([
            'c' => $challenge,
            'd' => $bits,
            'iat' => time(),
            'exp' => time() + 600,
            'ip' => sha1($ip),
            'cert' => $cert,
        ], static fn (mixed $v): bool => $v !== null)));
        $sig = hash_hmac('sha256', $payload, (string) config('app.key'));

        return [
            'mode' => 'pow',
            'challenge' => $challenge,
            'difficulty' => $bits,
            'token' => $payload.'.'.$sig,
            'prompt' => 'Bukti kerja anti-bot: perangkat Anda menghitung nonce SHA-256 ('.$bits.' bit).',
        ];
    }

    private function verifyTurnstileToken(string $token, string $ip): bool
    {
        if ($token === '') {
            return false;
        }

        try {
            $response = Http::asForm()
                ->timeout(5)
                ->post('https://challenges.cloudflare.com/turnstile/v0/siteverify', [
                    'secret' => $this->turnstileSecretKey(),
                    'response' => $token,
                    'remoteip' => $ip,
                ]);

            return $response->successful() && (bool) $response->json('success', false);
        } catch (\Throwable) {
            return false;
        }
    }

    private function verifyFallbackChallenge(string $token, string $answer, string $ip, ?string $certId = null): bool
    {
        if (! str_contains($token, '.')) {
            return false;
        }

        [$payload, $sig] = explode('.', $token, 2);
        $expectedSig = hash_hmac('sha256', $payload, (string) config('app.key'));
        if (! hash_equals($expectedSig, $sig)) {
            return false;
        }

        $decoded = json_decode($this->base64UrlDecode($payload), true);
        if (! is_array($decoded)) {
            return false;
        }

        if ((int) ($decoded['exp'] ?? 0) < time()) {
            return false;
        }

        if (! hash_equals((string) ($decoded['ip'] ?? ''), sha1($ip))) {
            return false;
        }

        // TODO100 #43 (OPFOR123) + wave-13: lookup sertifikat WAJIB token
        // terikat certId. Token generik (tanpa `cert`, mis. dipanen dari
        // GET /verifikasi tanpa ?cert=) ditolak bila pemanggil meneruskan
        // certId — keduanya sebelumnya bisa lolos karena cek hanya jalan
        // bila tokenCert non-empty. Pemanggil tanpa certId (null) tetap
        // boleh token generik (tidak ada penggunaan non-sertifikat kini).
        $tokenCert = (string) ($decoded['cert'] ?? '');
        if ($certId !== null && trim($certId) !== '') {
            if ($tokenCert === '' || ! hash_equals($tokenCert, sha1(strtoupper(trim($certId))))) {
                return false;
            }
        }

        $challenge = (string) ($decoded['c'] ?? '');
        $bits = (int) ($decoded['d'] ?? 0);

        if (preg_match('/^[0-9a-f]{32}$/', $challenge) !== 1 || $bits < 1 || $bits > 28) {
            return false;
        }

        $nonce = trim($answer);
        if (preg_match('/^[0-9a-f]{1,16}$/', $nonce) !== 1) {
            return false;
        }

        // Token sekali pakai: solusi PoW yang sama tidak boleh membuka blokir
        // berulang kali (kalau boleh, satu komputasi bisa dipakai selamanya).
        // Klaim atomik dengan Cache::add SEBELUM verifikasi PoW menutup jendela
        // race check-then-put (OPFOR83-02 butir 1). Klaim dilepas bila PoW
        // gagal agar jawaban salah dari pengguna sah tidak membakar token —
        // pemenang-race yang gagal PoW melepas klaim hanya setelah sibling
        // paralel sudah ditolak oleh add yang kalah, jadi tidak ada replay.
        $usedKey = 'dmi:verify:pow:used:'.hash('sha256', $token);
        if (! Cache::add($usedKey, 1, now()->addMinutes($this->missTtlMinutes()))) {
            return false;
        }

        if (! $this->powSatisfies($challenge, $nonce, $bits)) {
            Cache::forget($usedKey);

            return false;
        }

        return true;
    }

    /**
     * True bila SHA-256(challenge.nonce) berawalan `bits` bit nol.
     */
    private function powSatisfies(string $challenge, string $nonce, int $bits): bool
    {
        $hash = hash('sha256', $challenge.$nonce);
        $hexLen = (int) ceil($bits / 4);
        $head = substr($hash, 0, $hexLen);

        $binary = '';
        foreach (str_split($head) as $char) {
            $binary .= str_pad(decbin((int) hexdec($char)), 4, '0', STR_PAD_LEFT);
        }

        return substr($binary, 0, $bits) === str_repeat('0', $bits);
    }

    private function successKey(string $ip): string
    {
        return 'dmi:verify:success:'.sha1($ip !== '' ? $ip : '127.0.0.1');
    }

    public function successCount(string $ip): int
    {
        return (int) Cache::get($this->successKey($ip), 0);
    }

    private function successThreshold(): int
    {
        return max(1, (int) config('services.turnstile.success_threshold', 30));
    }

    private function cumulativeKey(string $ip): string
    {
        return 'dmi:verify:cumulative:'.sha1($ip !== '' ? $ip : '127.0.0.1');
    }

    /**
     * Total lookup dari IP ini dalam 6 jam terakhir — dipakai untuk menaikkan
     * kesulitan PoW secara bertahap.
     */
    public function cumulativeLookups(string $ip): int
    {
        return (int) Cache::get($this->cumulativeKey($ip), 0);
    }

    private function missKey(string $ip): string
    {
        return 'dmi:verify:misses:'.sha1($ip !== '' ? $ip : '127.0.0.1');
    }

    private function base64UrlEncode(string $raw): string
    {
        return rtrim(strtr(base64_encode($raw), '+/', '-_'), '=');
    }

    private function base64UrlDecode(string $encoded): string
    {
        $pad = strlen($encoded) % 4;
        if ($pad > 0) {
            $encoded .= str_repeat('=', 4 - $pad);
        }

        return (string) base64_decode(strtr($encoded, '-_', '+/'), true);
    }
}
