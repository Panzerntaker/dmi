<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\InquiryResource;
use App\Models\Inquiry;
use App\Rules\NotDisposableEmail;
use App\Services\IdentifierService;
use App\Support\DbRetry;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * Pesan kontak admisi.
 *
 * Keamanan: `id` dan `status` awal ("new") ditentukan server, bukan dari body.
 */
class InquiryController extends Controller
{
    public function __construct(private readonly IdentifierService $ids)
    {
    }

    /**
     * POST /api/inquiries (publik) -> Inquiry
     */
    public function store(Request $request): JsonResponse
    {
        // wave-13: strip SEBELUM validasi panjang (lihat Web\InquiryController).
        foreach (['name', 'message'] as $field) {
            if (is_string($request->input($field))) {
                $request->merge([$field => trim(strip_tags((string) $request->input($field)))]);
            }
        }

        $data = $request->validate([
            'name' => ['required', 'string', 'min:2', 'max:120'],
            'email' => ['required', 'string', 'email:rfc', 'max:160', new NotDisposableEmail],
            // Topik WAJIB, sama seperti form web (/kontak). Dulu
            // `sometimes` membuat POST tanpa topic menghasilkan baris dengan
            // topic '' — data yang tidak bisa diklasifikasi di panel admin dan
            // tidak cocok dengan kontrak web. Tidak ada klien di repo (JS
            // halaman publik maupun tes) yang mengirim tanpa topic.
            'topic' => ['required', 'string', Rule::in(config('dmi.inquiry_topics'))],
            'message' => ['required', 'string', 'min:10', 'max:5000'],
        ]);

        $inquiry = Inquiry::create([
            'id' => $this->ids->makeInquiryId(),
            'full_name' => trim(strip_tags((string) $data['name'])),
            'email' => strtolower(trim((string) $data['email'])),
            'topic' => trim((string) ($data['topic'] ?? '')),
            'message' => trim(strip_tags((string) $data['message'])),
            'status' => Inquiry::STATUS_NEW,
        ]);

        return response()->json(new InquiryResource($inquiry), 201);
    }

    /**
     * GET /api/inquiries (admin) -> Inquiry[]
     */
    public function index(Request $request): AnonymousResourceCollection
    {
        $perPage = min(500, max(1, (int) $request->input('per_page', 100)));

        $inquiries = Inquiry::query()->orderByDesc('created_at')->orderByDesc('id')->paginate($perPage);

        return InquiryResource::collection($inquiries);
    }

    /**
     * PATCH /api/inquiries/{id} (admin) — body { status } -> Inquiry
     */
    public function update(Request $request, string $id): JsonResponse
    {
        $data = $request->validate([
            'status' => ['required', Rule::in(Inquiry::STATUSES)],
        ]);

        // W33-BE-03: retry deadlock + lock baris (paritas jalur mutasi lain).
        $inquiry = DbRetry::run(fn (): Inquiry => DB::transaction(function () use ($id, $data): Inquiry {
            $locked = Inquiry::query()->whereKey($id)->lockForUpdate()->firstOrFail();
            $locked->status = $data['status'];
            $locked->save();

            return $locked;
        }));

        return response()->json(new InquiryResource($inquiry->refresh()));
    }
}
