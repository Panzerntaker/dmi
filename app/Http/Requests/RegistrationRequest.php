<?php

namespace App\Http\Requests;

use App\Models\Registration;
use App\Rules\EmailDomainResolves;
use App\Rules\NotDisposableEmail;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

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
            'phone' => ['required', 'string', 'min:8', 'max:20', 'regex:/^[0-9+()\-\s]+$/'],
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

    public function batchIndex(): int
    {
        return (int) ($this->input('batchIndex') ?? 0);
    }
}
