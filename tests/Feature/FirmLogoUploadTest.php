<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class FirmLogoUploadTest extends TestCase
{
    use RefreshDatabase;

    public function test_firm_admin_can_upload_logo_that_replaces_invoice_logo(): void
    {
        Storage::fake('public');
        [$firm, $admin] = $this->createFirmAndAdmin();

        $this->actingAsUser($admin)->put('/admin/firm', [
            'logo' => UploadedFile::fake()->image('logo.png'),
        ])->assertRedirect()->assertSessionHas('success');

        $firm->refresh();
        $this->assertNotNull($firm->logo_path);
        $this->assertStringStartsWith("firm-logos/{$firm->id}/", $firm->logo_path);
        Storage::disk('public')->assertExists($firm->logo_path);

        $first = $firm->logo_path;

        $this->actingAsUser($admin)->put('/admin/firm', [
            'logo' => UploadedFile::fake()->image('logo2.png'),
        ])->assertRedirect();

        $firm->refresh();
        $this->assertNotSame($first, $firm->logo_path);
        Storage::disk('public')->assertMissing($first);
        Storage::disk('public')->assertExists($firm->logo_path);
    }

    public function test_firm_admin_can_remove_logo(): void
    {
        Storage::fake('public');
        [$firm, $admin] = $this->createFirmAndAdmin();

        $this->actingAsUser($admin)->put('/admin/firm', [
            'logo' => UploadedFile::fake()->image('logo.png'),
        ])->assertRedirect();
        $path = $firm->fresh()->logo_path;

        $this->actingAsUser($admin)->put('/admin/firm', ['remove_logo' => 1])->assertRedirect();

        $this->assertNull($firm->fresh()->logo_path);
        Storage::disk('public')->assertMissing($path);
    }

    public function test_non_image_upload_is_rejected(): void
    {
        Storage::fake('public');
        [$firm, $admin] = $this->createFirmAndAdmin();

        $this->actingAsUser($admin)->put('/admin/firm', [
            'logo' => UploadedFile::fake()->create('notes.txt', 10, 'text/plain'),
        ])->assertSessionHasErrors('logo');

        $this->assertNull($firm->fresh()->logo_path);
    }

    public function test_lawyer_cannot_upload_firm_logo(): void
    {
        Storage::fake('public');
        [$firm, $lawyer] = $this->createFirmAndUser();

        $this->actingAsUser($lawyer)->put('/admin/firm', [
            'logo' => UploadedFile::fake()->image('logo.png'),
        ])->assertForbidden();

        $this->assertNull($firm->fresh()->logo_path);
    }
}
