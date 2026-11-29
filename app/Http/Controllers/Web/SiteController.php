<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Models\Certificate;
use App\Models\Partner;
use App\Models\Program;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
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

    public function home(): View
    {
        $programs = $this->cachedActivePrograms();

        return view('site.home', [
            'programs' => $programs,
            'categories' => $this->categories(),
            'stats' => $this->stats($programs),
        ]);
    }

    public function katalog(Request $request): View
    {
        $q = trim((string) $request->query('q', ''));
        $cat = trim((string) $request->query('cat', ''));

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
            $needle = '%'.str_replace(['%', '_'], ['\%', '\_'], $q).'%';
            $query->where(function ($sub) use ($needle): void {
                $sub->where('title', 'like', $needle)
                    ->orWhere('scheme_code', 'like', $needle)
                    ->orWhere('outcome', 'like', $needle)
                    ->orWhere('units_json', 'like', $needle);
            });

            if ($cat === 'bnsp') {
                $query->where('scheme', 'bnsp');
            } elseif ($cat !== '' && $cat !== 'semua') {
                $query->where('cat', $cat);
            }

            $programs = $query->orderBy('cat')->orderBy('title')->get();
        }

        return view('site.katalog', [
            'programs' => $programs,
            'total' => $total,
            'q' => $q,
            'cat' => $cat,
            'categories' => $this->categories(),
        ]);
    }

    public function program(string $id): View
    {
        $program = Cache::remember(
            'dmi:public:program:'.$id.':v1',
            self::CACHE_TTL_SECONDS,
            static fn (): Program => Program::query()->active()->with('batches')->findOrFail($id)
        );

        return view('site.program', [
            'program' => $program,
            'totalPrice' => app(\App\Services\ProgramPricingService::class)->computeTotalPrice($program),
            'affiliations' => \App\Models\Registration::AFFILIATIONS,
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

        if ($raw !== '') {
            $certificate = Certificate::query()
                ->whereRaw('UPPER(cert_id) = ?', [$raw])
                ->first();
        }

        // Contoh ID yang bisa diklik: ambil dari registry nyata agar tautan tidak
        // pernah menunjuk sertifikat yang tidak ada.
        $samples = Cache::remember(
            Certificate::CACHE_SAMPLES_KEY,
            self::CACHE_TTL_SECONDS,
            static fn (): array => Certificate::query()
                ->where('status', Certificate::STATUS_ACTIVE)
                ->orderByDesc('issued')
                ->limit(3)
                ->pluck('cert_id')
                ->all()
        );

        return view('site.verifikasi', [
            'raw' => $raw,
            'searched' => $searched,
            'certificate' => $certificate,
            // Cap integritas SHA-256 (sama dengan certDigest pada desain OG).
            'digest' => $certificate !== null ? $this->digest($certificate) : null,
            'samples' => $samples,
        ]);
    }

    /**
     * Cap integritas: SHA-256 atas ID|holder|scheme|unitGroup|issued|regBnsp.
     * Identik dengan certDigest() di src/utils/crypto.ts.
     */
    private function digest(Certificate $certificate): string
    {
        $payload = implode('|', [
            strtoupper($certificate->cert_id),
            $certificate->holder,
            $certificate->scheme,
            $certificate->unit_group,
            $certificate->issued?->format('Y-m-d') ?? '',
            $certificate->reg_bnsp,
        ]);

        $hex = hash('sha256', $payload);

        return trim(chunk_split(strtoupper($hex), 8, ' '));
    }

    public function kontak(): View
    {
        return view('site.kontak', [
            'topics' => config('dmi.inquiry_topics'),
        ]);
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
