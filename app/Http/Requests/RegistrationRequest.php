<?php

namespace App\Http\Requests;

use App\Models\ProgramBatch;
use App\Models\Registration;
use App\Rules\EmailDomainResolves;
use App\Rules\NotDisposableEmail;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * Payload pendaftaran peserta, dipakai bersama oleh transport Web dan API.
 *
 * Kedua jalur dulu mendeklarasikan aturan yang sama persis (kecuali validasi
 * `programId` dan `batchIndex` yang sempat berbeda diam-diam). Dengan satu
 * FormRequest, perubahan aturan hanya terjadi di satu tempat dan pesan galatnya
 * otomatis seragam — web menerima redirect + session errors, API menerima 422
 * JSON, sesuai negosiasi konten Laravel.
 */
final class RegistrationRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            // Hanya program AKTIF yang boleh didaftari. `exists` tanpa syarat
            // akan menerima program nonaktif yang barisnya masih ada di DB.
            'programId' => [
                'required', 'string', 'max:64',
                Rule::exists('programs', 'id')->where('active', true),
            ],
            'batchIndex' => ['nullable', 'integer', 'min:0', 'max:50'],
            'name' => ['required', 'string', 'min:3', 'max:120'],
            'email' => [
                'required', 'string', 'email:rfc', 'max:160',
                new NotDisposableEmail,
                new EmailDomainResolves,
            ],
            'phone' => [
                'required', 'string', 'min:8', 'max:20', 'regex:/^[0-9+()\-\s]+$/',
                // Form/API bisa mengirim delapan tanda hubung: lolos min:8 dan
                // regex, tetapi normalizePhone() menghasilkan '' sehingga cek
                // duplikat dilewati. Wajib ada digit nyata.
                static function (string $attribute, mixed $value, \Closure $fail): void {
                    if (strlen((string) preg_replace('/\D+/', '', (string) $value)) < 8) {
                        $fail('Nomor telepon harus berisi minimal 8 digit angka.');
                    }
                },
            ],
            'affiliation' => ['required', Rule::in(Registration::AFFILIATIONS)],
            // UU PDP: persetujuan pemrosesan data wajib, bukan opsional.
            'consent' => ['accepted'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'programId.exists' => 'Program ini sedang tidak dibuka untuk pendaftaran.',
            'consent.accepted' => 'Persetujuan pemrosesan data wajib dicentang.',
        ];
    }

    /**
     * Data yang siap diberikan ke RegistrationIntakeService.
     *
     * @return array{name:string,email:string,phone:string,affiliation:string}
     */
    public function intakePayload(): array
    {
        return [
            'name' => (string) $this->input('name'),
            'email' => (string) $this->input('email'),
            'phone' => (string) $this->input('phone'),
            'affiliation' => (string) $this->input('affiliation'),
        ];
    }

    /**
     * Validasi kontekstual: indeks batch harus benar-benar ada pada program
     * yang dipilih, dan batch yang sudah selesai tidak boleh didaftari.
     *
     * Sebelumnya aturannya global `0..50` lalu SeatQuotaService memaksa
     * indeks di luar rentang ke batch PERTAMA — pendaftar masuk kohort yang
     * tidak pernah dipilihnya dan kursi batch itu ikut terpotong.
     */
    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            if ($validator->errors()->isNotEmpty()) {
                return;
            }

            $programId = (string) $this->input('programId');
            $batches = ProgramBatch::query()
                ->where('program_id', $programId)
                ->orderBy('sort_order')
                ->orderBy('id')
                ->get();

            // Program tanpa batch memakai placeholder "Jadwal Menyusul".
            if ($batches->isEmpty()) {
                return;
            }

            $index = (int) ($this->input('batchIndex') ?? 0);

            if ($index < 0 || $index >= $batches->count()) {
                $validator->errors()->add(
                    'batchIndex',
                    'Jadwal yang dipilih tidak tersedia. Program ini memiliki '.$batches->count()
                    .' jadwal (indeks 0 sampai '.($batches->count() - 1).').'
                );

                return;
            }

            $batch = $batches->get($index);
            // TODO100 #36/#63 wave-11: pakai tanggal ter-resolve (label-aware + WIB), bukan kolom end_date mentah UTC.
            $endDate = $batch !== null ? app(\App\Services\BatchScheduleService::class)->resolveBatchDates($batch)['endDate'] ?? null : null;

            if ($endDate !== null && $endDate !== '') {
                try {
                    $ended = Carbon::parse((string) $endDate, 'Asia/Jakarta')->endOfDay();
                } catch (\Throwable) {
                    $ended = null;
                }

                if ($ended !== null && $ended->isPast()) {
                    $validator->errors()->add(
                        'batchIndex',
                        'Jadwal ini sudah selesai. Silakan pilih jadwal berikutnya.'
                    );
                }
            }
        });
    }

    public function batchIndex(): int
    {
        return (int) ($this->input('batchIndex') ?? 0);
    }
}
