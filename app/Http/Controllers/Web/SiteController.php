<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Models\Certificate;
use App\Models\Program;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\Request;

/**
 * Halaman publik yang dirender server.
 *
 * Semua angka dihitung dari database pada setiap request; tidak ada state
 * klien, tidak ada fetch ke /api, tidak ada hidrasi.
 */
class SiteController extends Controller
{
    public function home(): View
    {
        $programs = Program::query()
            ->active()
            ->with('batches')
            ->orderBy('cat')
            ->orderBy('title')
            ->get();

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

        $query = Program::query()->active()->with('batches');

        if ($q !== '') {
            $needle = '%'.str_replace(['%', '_'], ['\%', '\_'], $q).'%';
            $query->where(function ($sub) use ($needle): void {
                $sub->where('title', 'like', $needle)
                    ->orWhere('scheme_code', 'like', $needle)
                    ->orWhere('outcome', 'like', $needle)
                    ->orWhere('units_json', 'like', $needle);
            });
        }

        if ($cat === 'bnsp') {
            $query->where('scheme', 'bnsp');
        } elseif ($cat !== '' && $cat !== 'semua') {
            $query->where('cat', $cat);
        }

        $programs = $query->orderBy('cat')->orderBy('title')->get();
        $total = Program::query()->active()->count();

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
        $program = Program::query()->active()->with('batches')->findOrFail($id);

        return view('site.program', [
            'program' => $program,
            'totalPrice' => app(\App\Services\ProgramPricingService::class)->computeTotalPrice($program),
            'affiliations' => \App\Models\Registration::AFFILIATIONS,
        ]);
    }

    public function verifikasi(Request $request): View
    {
        $raw = strtoupper(trim((string) $request->query('cert', '')));
        $certificate = null;
        $searched = $raw !== '';

        if ($raw !== '') {
            $certificate = Certificate::query()
                ->whereRaw('UPPER(cert_id) = ?', [$raw])
                ->first();
        }

        // Contoh ID yang bisa diklik: ambil dari registry nyata agar tautan tidak
        // pernah menunjuk sertifikat yang tidak ada.
        $samples = Certificate::query()
            ->where('status', Certificate::STATUS_ACTIVE)
            ->orderByDesc('issued')
            ->limit(3)
            ->pluck('cert_id')
            ->all();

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
    private function categories(): Collection
    {
        return Program::query()
            ->active()
            ->selectRaw('cat, cat_label, COUNT(*) as total')
            ->groupBy('cat', 'cat_label')
            ->orderBy('cat')
            ->get();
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
            'partners' => count(config('dmi.partners', [])),
            'personnel' => count(config('dmi.personnel', [])),
        ];
    }
}
