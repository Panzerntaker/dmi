<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Models\Certificate;
use App\Models\Partner;
use App\Models\Program;
use App\Services\VerificationSecurityService;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Cache;

/**
 * Halaman publik yang dirender server.
 *
 * Query katalog & referensi statis di-cache di server (Cache::remember) dan otomatis
 * di-flush setiap kali program, kuota kursi batch, sertifikat, atau mitra berubah.
 */
class SiteController extends Controller
{
    private const CACHE_TTL_SECONDS = 600;

    public function __construct(private readonly VerificationSecurityService $security) {}

    public function home(): View
    {
        $programs = $this->cachedActivePrograms();

        return view('site.home', [
            'programs' => $programs,
            'categories' => $this->categories(),
            'stats' => $this->stats($programs),
            'regCaptcha' => request()->user() !== null
                ? $this->security->makeRegistrationChallenge((string) request()->user()->uid, (string) (request()->ip() ?: '127.0.0.1'))
                : null,
        ]);
    }

    public function katalog(Request $request): View
    {
        // Param array (?q[]=x) harus jatuh ke string kosong, bukan 500
        // "Array to string conversion" (TODO100 #62 / 73-07).
        $qRaw = $request->query('q', '');
        $catRaw = $request->query('cat', '');
        $q = trim(is_string($qRaw) ? $qRaw : '');
        $cat = trim(is_string($catRaw) ? $catRaw : '');

        $allActive = $this->cachedActivePrograms();
        $total = $allActive->count();

        if ($q === '') {
            $programs = $allActive->filter(function (Program $program) use ($cat): bool {
                if ($cat === 'bnsp') {
                    return $program->scheme === 'bnsp';
                }
                if ($cat !== '' && $cat !== 'semua') {
                    return $program->cat === $cat;
                }

                return true;
            })->values();
        } else {
            $query = Program::query()->active()->with('batches');
            $needle = '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $q).'%';
            $query->where(function ($sub) use ($needle): void {
                $sub->whereRaw("title LIKE ? ESCAPE '!'", [$needle])
                    ->orWhereRaw("scheme_code LIKE ? ESCAPE '!'", [$needle])
                    ->orWhereRaw("outcome LIKE ? ESCAPE '!'", [$needle])
                    ->orWhereRaw("units_json LIKE ? ESCAPE '!'", [$needle]);
            });

            if ($cat === 'bnsp') {
                $query->where('scheme', 'bnsp');
            } elseif ($cat !== '' && $cat !== 'semua') {
                $query->where('cat', $cat);
            }

            $programs = $query->orderBy('cat')->orderBy('title')->get();
        }

        // TODO100 #65 (wave-11): catCounts dihitung dari koleksi cache yang
        // sudah dimuat — blade tidak lagi query Program::active()->get() sendiri.
        $catCounts = [
            'semua' => $allActive->count(),
            'bnsp' => $allActive->where('scheme', 'bnsp')->count(),
            'data' => $allActive->where('cat', 'data')->count(),
            'rpl' => $allActive->where('cat', 'rpl')->count(),
            'bisnis' => $allActive->where('cat', 'bisnis')->count(),
        ];

        return view('site.katalog', [
            'programs' => $programs,
            'total' => $total,
            'q' => $q,
            'cat' => $cat,
            'categories' => $this->categories(),
            'catCounts' => $catCounts,
            'regCaptcha' => request()->user() !== null
                ? $this->security->makeRegistrationChallenge((string) request()->user()->uid, (string) (request()->ip() ?: '127.0.0.1'))
                : null,
        ]);
    }

    public function program(string $id): View
    {
        if (preg_match('/^[a-z0-9\-]+$/', $id) !== 1) {
            abort(404);
        }

        $program = Cache::remember(
            'dmi:public:program:'.$id.':v1',
            self::CACHE_TTL_SECONDS,
            static function () use ($id): Program {
                $program = Program::query()->active()->with('batches')->findOrFail($id);

                if ($program->getAttribute('id') !== $id) {
                    abort(404);
                }

                return $program;
            }
        );

        if ($program->getAttribute('id') !== $id) {
            Cache::forget('dmi:public:program:'.$id.':v1');
            abort(404);
        }

        return view('site.program', [
            'program' => $program,
            'totalPrice' => app(\App\Services\ProgramPricingService::class)->computeTotalPrice($program),
            'affiliations' => \App\Models\Registration::AFFILIATIONS,
            'regCaptcha' => request()->user() !== null
                ? $this->security->makeRegistrationChallenge((string) request()->user()->uid, (string) (request()->ip() ?: '127.0.0.1'))
                : null,
        ]);
    }

    public function verifikasi(Request $request): View|RedirectResponse
    {
        $input = $request->query('cert');

        // Parameter non-string (mis. ?cert[]=x) atau kepanjangan ditolak rapi,
        // bukan memicu TypeError 500.
        if ($input !== null && (! is_string($input) || mb_strlen($input) > 64)) {
            return redirect()
                ->route('verifikasi')
                ->withErrors(['cert' => 'Format ID sertifikat tidak valid (maksimal 64 karakter).']);
        }

        $raw = strtoupper(trim((string) $input));
        $certificate = null;
        $searched = $raw !== '';
        $isAdmin = $this->security->isAdminViewer($request);
        $ip = (string) ($request->ip() ?: '127.0.0.1');
        $blockedByChallenge = false;
        $challengeError = '';

        if ($searched) {
            if (! $isAdmin && $this->security->requiresChallengeForId($ip, $raw)) {
                $attempted = $request->filled('cf-turnstile-response')
                    || $request->filled('_challenge_token')
                    || $request->filled('_challenge_answer');

                if ($this->security->verifyChallenge($request, $raw)) {
                    $this->security->clearMisses($ip);
                } else {
                    $blockedByChallenge = true;
                    if ($attempted) {
                        $challengeError = 'Verifikasi keamanan belum valid atau kedaluwarsa. Silakan selesaikan ulang tantangan.';
                    }
                }
            }

            if (! $blockedByChallenge) {
                $certificate = preg_match('/^[A-Z0-9\-]+$/', $raw) === 1
                    ? Certificate::query()->where('cert_id', $raw)->first()
                    : null;

                // Dihitung untuk SETIAP pencarian, bukan hanya yang gagal:
                // kalau hanya miss yang dihitung, penebak yang menemukan ID
                // valid tidak pernah menaikkan penghitung dan PoW terhindari.
                if (! $isAdmin) {
                    $this->security->recordLookup($ip, $certificate !== null);
                }
            }
        }

        // Contoh ID yang bisa diklik.
        //
        // SEBELUMNYA daftar ini diambil dari registry nyata (3 sertifikat terbaru).
        // Itu berarti setiap pengunjung menerima tiga ID valid secara gratis —
        // sekaligus membocorkan siapa saja yang baru disertifikasi. Sekarang
        // contoh hanya diambil dari daftar eksplisit di config, kosong secara
        // default, sehingga produksi tidak mempublikasikan ID nyata sama sekali.
        // Saring ke sertifikat yang benar-benar ada & aktif, supaya tombol
        // contoh tidak pernah menunjuk ID mati (mis. setelah reissue/seed ulang).
        $samples = Certificate::resolveSampleIds((array) config('dmi.verify_samples', []));

        $challengeRequired = ! $isAdmin && $this->security->requiresChallengeForId($ip, $raw);
        $turnstileConfigured = $this->security->isTurnstileConfigured();
        $fallbackChallenge = ($challengeRequired && ! $turnstileConfigured && $raw !== '')
            ? $this->security->makeFallbackChallenge($ip, $raw)
            : null;

        $isMasked = $certificate !== null && $this->security->shouldMaskHolder($request);
        $displayHolder = $certificate !== null
            ? ($isMasked ? $this->security->maskHolderName((string) $certificate->holder) : (string) $certificate->holder)
            : '';
        // Cap tidak menyertakan nama pemegang, jadi tidak bisa dipakai
        // membuka masking lewat tebakan nama.
        $hexDigest = $certificate !== null
            ? $this->security->certificateDigestHex($certificate)
            : null;
        $digest = $hexDigest !== null ? $this->security->formatGroupedDigest($hexDigest) : null;

        $displayTuk = null;
        $diplomaSub = null;
        if ($certificate !== null) {
            $cleanTuk = trim((string) preg_replace('/^TUK-\d+-\d+\s*[-·]\s*/i', '', (string) $certificate->tuk));
            $displayTuk = $cleanTuk !== '' ? $cleanTuk : (string) config('dmi.name');
            $diplomaSub = strcasecmp($displayTuk, 'PT Dharma Masagi Indonesia') === 0
                || strcasecmp($displayTuk, (string) config('dmi.name')) === 0
                ? 'Lembaga Pelatihan & Tempat Uji Kompetensi'
                : $displayTuk;
        }

        return view('site.verifikasi', [
            'raw' => $raw,
            'searched' => $searched,
            'certificate' => $certificate,
            'displayHolder' => $displayHolder,
            'holderMasked' => $isMasked,
            'displayTuk' => $displayTuk,
            'diplomaSub' => $diplomaSub,
            // Cap integritas SHA-256 selalu dihitung dari data kanonik sertifikat.
            'digest' => $digest,
            'validUntil' => $certificate?->validUntilDate()?->format('Y-m-d'),
            'expired' => $certificate?->isExpired() ?? false,
            'hexDigest' => $hexDigest,
            'samples' => $samples,
            'challengeRequired' => $challengeRequired,
            'blockedByChallenge' => $blockedByChallenge,
            'challengeError' => $challengeError,
            'turnstileSiteKey' => $turnstileConfigured ? $this->security->turnstileSiteKey() : '',
            'fallbackChallenge' => $fallbackChallenge,
            'missThreshold' => $this->security->missThreshold(),
        ]);
    }

    public function kontak(): View
    {
        return view('site.kontak', [
            'topics' => config('dmi.inquiry_topics'),
        ]);
    }

    public function privasi(): View
    {
        return view('site.privasi');
    }

    public function robots(): Response
    {
        $appUrl = rtrim((string) config('app.url'), '/');
        $body = "User-agent: *\nDisallow:\nSitemap: {$appUrl}/sitemap.xml\n";

        return response($body, 200, [
            'Content-Type' => 'text/plain; charset=UTF-8',
            'Cache-Control' => 'public, max-age=3600',
        ]);
    }

    public function sitemap(): Response
    {
        $base = rtrim((string) config('app.url'), '/');
        $lines = [
            '<?xml version="1.0" encoding="UTF-8"?>',
            '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">',
        ];
        $url = static function (string $path, ?string $lastmod = null) use ($base): string {
            $loc = e($base.$path);
            $mod = $lastmod === null ? '' : '<lastmod>'.$lastmod.'</lastmod>';

            return '<url><loc>'.$loc.'</loc>'.$mod.'</url>';
        };
        $lines[] = $url('/');
        $lines[] = $url('/katalog');
        foreach ($this->cachedActivePrograms() as $program) {
            $lastmod = $program->updated_at === null
                ? null
                : $program->updated_at->toAtomString();
            $lines[] = $url('/katalog/'.$program->id, $lastmod);
        }
        $lines[] = $url('/kontak');
        $lines[] = $url('/privasi');
        $lines[] = $url('/ketentuan');
        $lines[] = '</urlset>';

        return response(implode("\n", $lines)."\n", 200, [
            'Content-Type' => 'application/xml; charset=UTF-8',
            'Cache-Control' => 'public, max-age=3600',
        ]);
    }

    public function ketentuan(): View
    {
        return view('site.ketentuan');
    }

    /**
     * @return Collection<int, Program>
     */
    private function cachedActivePrograms(): Collection
    {
        return Cache::remember(
            Program::CACHE_PROGRAMS_KEY,
            self::CACHE_TTL_SECONDS,
            static fn (): Collection => Program::query()
                ->active()
                ->with('batches')
                ->orderBy('cat')
                ->orderBy('title')
                ->get()
        );
    }

    /**
     * @return Collection<int, Program>
     */
    private function categories(): Collection
    {
        return Cache::remember(
            Program::CACHE_CATEGORIES_KEY,
            self::CACHE_TTL_SECONDS,
            static fn (): Collection => Program::query()
                ->active()
                ->selectRaw('cat, cat_label, COUNT(*) as total')
                ->groupBy('cat', 'cat_label')
                ->orderBy('cat')
                ->get()
        );
    }

    /**
     * @param  Collection<int, Program>  $programs
     * @return array{schemes:int, bnsp:int, mandiri:int, jp:int, partners:int, personnel:int}
     */
    private function stats(Collection $programs): array
    {
        return [
            'schemes' => $programs->count(),
            // Dua metrik ini mengisi strip hero (identik dengan HeroSection di desain OG).
            'bnsp' => $programs->where('scheme', 'bnsp')->count(),
            'mandiri' => $programs->where('scheme', 'mandiri')->count(),
            'jp' => (int) $programs->sum('jp'),
            'partners' => count(Partner::cachedPublicList()),
            'personnel' => count(config('dmi.personnel', [])),
        ];
    }
}
