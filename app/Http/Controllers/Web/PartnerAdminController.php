<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Models\Partner;
use App\Services\PartnerLogoStorageService;
use Illuminate\Contracts\View\View;
use Illuminate\Database\QueryException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * Panel admin web — domain partner (TODO100 #21: pecahan dari Web\AdminController, nol perubahan perilaku).
 */
class PartnerAdminController extends Controller
{
    public function __construct(
        private readonly PartnerLogoStorageService $logoStorage,
    ) {}

    public function partners(): View
    {
        return view('admin.partners', [
            'partners' => Partner::query()->orderBy('sort_order')->orderBy('no')->get(),
            'kinds' => Partner::COLLABORATION_KINDS,
        ]);
    }

    public function storePartner(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'min:2', 'max:140'],
            'shortCode' => ['nullable', 'string', 'max:24'],
            'kind' => ['nullable', 'string', 'max:120'],
            'logoUrl' => ['nullable', 'string', 'max:3500000'],
            'logoFile' => ['nullable', 'file', 'max:2048'],
        ]);

        $submittedLogoUrl = $data['logoUrl'] ?? null;
        $data['logoUrl'] = $this->logoStorage->resolveLogoUrl($request->file('logoFile'), $data);

        try {
            $partner = Partner::createFromInput($data);
        } catch (QueryException $e) {
            // W34: race slug/id antara exists-loop dan insert (dua POST
            // paralel) -> 422, bukan 500. File logo sesi ini tetap dibersihkan.
            if (($data['logoUrl'] ?? null) !== $submittedLogoUrl) {
                $this->logoStorage->deleteManagedLogo($data['logoUrl'] ?? null);
            }
            if (str_contains($e->getMessage(), 'Duplicate entry') || str_contains($e->getMessage(), 'UNIQUE constraint')) {
                throw ValidationException::withMessages([
                    'name' => 'Mitra dengan nama/kode tersebut sudah ada. Muat ulang halaman lalu coba lagi.',
                ]);
            }
            throw $e;
        } catch (\Throwable $e) {
            // TODO100 #59 (OPFOR124-03): jangan tinggalkan file logo yatim
            // bila create gagal; hapus hanya file baru sesi ini.
            if (($data['logoUrl'] ?? null) !== $submittedLogoUrl) {
                $this->logoStorage->deleteManagedLogo($data['logoUrl'] ?? null);
            }
            throw $e;
        }

        return back()->with('status', 'Mitra "'.$partner->name.'" ditambahkan.');
    }

    public function destroyPartner(string $id): RedirectResponse
    {
        $partner = Partner::query()->findOrFail($id);
        $name = $partner->name;
        // wave-17 H4-H5: hapus record dulu — gagal DB tidak boleh
        // meninggalkan record yatim tanpa file logo.
        $partner->delete();
        $this->logoStorage->deleteManagedLogo($partner->logo_url);

        return back()->with('status', 'Mitra "'.$name.'" dihapus dari daftar.');
    }

}
