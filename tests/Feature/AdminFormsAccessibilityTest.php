<?php

namespace Tests\Feature;

use App\Models\Admin;
use App\Models\User;
use DOMDocument;
use DOMElement;
use DOMXPath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * U-01 + S-01/S-02/S-04: form akses admin harus berlabel, tanpa field UID
 * mati, memakai step-up current_password, dan hanya tampil untuk Super Admin.
 */
class AdminFormsAccessibilityTest extends TestCase
{
    use RefreshDatabase;

    private function makeSuperAdmin(): User
    {
        $admin = User::factory()->admin()->create();

        // Jadikan Super Admin eksplisit agar hierarki tidak bergantung pada
        // fallback "tidak ada Super Admin eksplisit".
        Admin::query()->where('uid', $admin->uid)->update(['is_super_admin' => true]);

        return $admin;
    }

    private function adminInquiriesHtml(User $actor): string
    {
        return (string) $this->actingAs($actor)
            ->get('/admin/pesan')
            ->assertOk()
            ->getContent();
    }

    private function xpath(string $html): DOMXPath
    {
        $document = new DOMDocument;
        $previous = libxml_use_internal_errors(true);
        $document->loadHTML('<?xml encoding="utf-8" ?>'.$html);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        return new DOMXPath($document);
    }

    private function formFor(DOMXPath $xpath, string $action): ?DOMElement
    {
        foreach ($xpath->query('//form') as $form) {
            if ($form instanceof DOMElement && $form->getAttribute('action') === $action) {
                return $form;
            }
        }

        return null;
    }

    /**
     * @return array<string, DOMElement>
     */
    private function namedInputs(DOMXPath $xpath, DOMElement $form): array
    {
        $inputs = [];

        foreach ($xpath->query('.//input[not(@type="hidden")]', $form) as $input) {
            if (! $input instanceof DOMElement) {
                continue;
            }

            $name = $input->getAttribute('name');
            if ($name !== '') {
                $inputs[$name] = $input;
            }
        }

        return $inputs;
    }

    private function assertInputHasAccessibleLabel(DOMXPath $xpath, DOMElement $input, string $context): void
    {
        $name = $input->getAttribute('name');
        $hasLabel = $input->getAttribute('aria-label') !== '';

        $id = $input->getAttribute('id');
        if (! $hasLabel && $id !== '') {
            foreach ($xpath->query('//label') as $label) {
                if ($label instanceof DOMElement
                    && $label->getAttribute('for') === $id
                    && trim($label->textContent) !== '') {
                    $hasLabel = true;
                    break;
                }
            }
        }

        $this->assertTrue(
            $hasLabel,
            "Input {$name} pada {$context} wajib memiliki <label> yang terhubung atau aria-label."
        );
    }

    private function assertStepUpPasswordInput(DOMXPath $xpath, DOMElement $input, string $context): void
    {
        $this->assertSame('password', $input->getAttribute('type'), "current_password di {$context} harus type=password.");
        $this->assertTrue($input->hasAttribute('required'), "current_password di {$context} harus required.");
        $this->assertSame('current-password', $input->getAttribute('autocomplete'), "current_password di {$context} harus autocomplete=current-password.");
        $this->assertInputHasAccessibleLabel($xpath, $input, $context);
    }

    public function test_add_admin_and_set_password_forms_have_labels_no_uid_and_step_up_password(): void
    {
        $superAdmin = $this->makeSuperAdmin();
        $target = User::factory()->admin()->create();

        $html = $this->adminInquiriesHtml($superAdmin);
        $xpath = $this->xpath($html);

        $this->assertStringNotContainsString('Hanya akun terverifikasi', $html);
        $this->assertStringContainsString(
            'Hak administrator hanya berlaku untuk akun yang terdaftar di daftar akses ini.',
            $html
        );
        $this->assertStringNotContainsString('ID pengguna (opsional)', $html);

        // --- Form tambah admin ---
        $addForm = $this->formFor($xpath, route('admin.admins.store'));
        $this->assertNotNull($addForm, 'Form tambah admin tidak dirender untuk Super Admin.');

        $addInputs = $this->namedInputs($xpath, $addForm);
        $this->assertArrayHasKey('email', $addInputs);
        $this->assertArrayHasKey('label', $addInputs);
        $this->assertArrayHasKey('current_password', $addInputs);
        $this->assertArrayNotHasKey('uid', $addInputs, 'Field uid tidak boleh ada di form tambah admin web.');

        foreach ($addInputs as $input) {
            $this->assertInputHasAccessibleLabel($xpath, $input, 'form Tambah Admin Baru');
        }
        $this->assertStepUpPasswordInput($xpath, $addInputs['current_password'], 'form Tambah Admin Baru');

        // --- Form setel sandi sementara ---
        $passwordForm = $this->formFor($xpath, route('admin.admins.password'));
        $this->assertNotNull($passwordForm, 'Form setel sandi sementara tidak dirender untuk Super Admin.');

        $passwordInputs = $this->namedInputs($xpath, $passwordForm);
        foreach (['email', 'current_password', 'password', 'password_confirmation'] as $field) {
            $this->assertArrayHasKey($field, $passwordInputs, "Input {$field} hilang dari form setel sandi.");
        }
        foreach ($passwordInputs as $input) {
            $this->assertInputHasAccessibleLabel($xpath, $input, 'form Setel Kata Sandi Sementara');
        }
        $this->assertStepUpPasswordInput($xpath, $passwordInputs['current_password'], 'form Setel Kata Sandi Sementara');

        // --- Form cabut per baris ---
        $revokeForm = $this->formFor($xpath, route('admin.admins.destroy', $target->uid));
        $this->assertNotNull($revokeForm, 'Form cabut admin per baris tidak dirender untuk Super Admin.');

        $revokeInputs = $this->namedInputs($xpath, $revokeForm);
        $this->assertArrayHasKey('current_password', $revokeInputs);
        $this->assertStepUpPasswordInput($xpath, $revokeInputs['current_password'], 'form cabut admin');
    }

    public function test_delete_form_is_hidden_for_super_admin_rows_and_the_current_user(): void
    {
        $superAdmin = $this->makeSuperAdmin();

        $otherSuperAdmin = User::factory()->admin()->create();
        Admin::query()->where('uid', $otherSuperAdmin->uid)->update(['is_super_admin' => true]);

        $html = $this->adminInquiriesHtml($superAdmin);
        $xpath = $this->xpath($html);

        $this->assertNull(
            $this->formFor($xpath, route('admin.admins.destroy', $superAdmin->uid)),
            'Akun sendiri tidak boleh punya form cabut admin.'
        );
        $this->assertNull(
            $this->formFor($xpath, route('admin.admins.destroy', $otherSuperAdmin->uid)),
            'Baris Super Admin tidak boleh punya form cabut admin.'
        );
    }

    public function test_regular_admin_can_see_the_list_but_not_admin_management_forms(): void
    {
        $superAdmin = $this->makeSuperAdmin();
        $regularAdmin = User::factory()->admin()->create();

        // Super Admin eksplisit sudah ada (flag di atas), jadi akun ini bukan
        // Super Admin dan tidak boleh melihat form pengelolaan allowlist.
        $this->assertFalse(Admin::isSuperAdmin($regularAdmin));

        $html = $this->adminInquiriesHtml($regularAdmin);

        $this->assertStringContainsString('Daftar Akses Administrator', $html);
        $this->assertStringContainsString($superAdmin->email, $html);
        $this->assertStringContainsString('hanya tersedia untuk Super Admin', $html);
        $this->assertStringContainsString(
            'Hak administrator hanya berlaku untuk akun yang terdaftar di daftar akses ini.',
            $html
        );

        $this->assertStringNotContainsString('Tambah Admin Baru', $html);
        $this->assertStringNotContainsString('Setel Kata Sandi Sementara', $html);
        $this->assertStringNotContainsString(route('admin.admins.store'), $html);
        $this->assertStringNotContainsString(route('admin.admins.password'), $html);
        $this->assertStringNotContainsString('name="current_password"', $html);
        $this->assertStringNotContainsString('Hanya akun terverifikasi', $html);
    }
}
