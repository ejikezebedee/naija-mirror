<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\Media;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class MediaTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        Storage::fake('public');
        config(['media.allow_unscanned' => true, 'media.clamav.enabled' => false]);
    }

    /** A real JPEG with an EXIF/APP1 block containing a marker string, built with GD. */
    private function jpegWithMetadata(int $w = 1000, int $h = 700): UploadedFile
    {
        $img = imagecreatetruecolor($w, $h);
        imagefill($img, 0, 0, imagecolorallocate($img, 30, 90, 60));
        ob_start();
        imagejpeg($img, null, 90);
        $jpeg = ob_get_clean();
        $payload = "Exif\0\0".'GPS-SECRET-LOCATION-MARKER';
        $app1 = "\xFF\xE1".pack('n', strlen($payload) + 2).$payload;
        $bytes = substr($jpeg, 0, 2).$app1.substr($jpeg, 2);
        $path = tempnam(sys_get_temp_dir(), 'nm').'.jpg';
        file_put_contents($path, $bytes);

        return new UploadedFile($path, 'photo.jpg', 'image/jpeg', null, true);
    }

    public function test_upload_goes_to_private_staging_with_metadata_stripped_derivatives(): void
    {
        $author = $this->staff(Role::Author);
        $this->signIn($author)->post('/admin/media', ['file' => $this->jpegWithMetadata(), 'alt' => 'Green field'])->assertRedirect();

        $media = Media::firstOrFail();
        $this->assertSame('staging', $media->status);
        $this->assertSame('unavailable', $media->scan_status);
        Storage::disk('local')->assertExists('media-staging/'.$media->uuid.'/original.jpg');
        $this->assertSame([], Storage::disk('public')->allFiles());

        $formats = collect($media->variants)->pluck('format')->unique()->values()->all();
        $this->assertContains('jpeg', $formats);
        $this->assertContains('webp', $formats);
        $this->assertFalse(collect($media->variants)->contains(fn ($v) => $v['width'] > 1000), 'Never upscaled');

        foreach ($media->variants as $variant) {
            $this->assertStringNotContainsString('GPS-SECRET-LOCATION-MARKER', Storage::disk('local')->get($variant['path']));
        }
        $this->assertStringContainsString('GPS-SECRET-LOCATION-MARKER', Storage::disk('local')->get('media-staging/'.$media->uuid.'/original.jpg'));
    }

    public function test_spoofed_file_is_rejected(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'nm').'.jpg';
        file_put_contents($path, "<?php echo 'pwned'; ?>");
        $file = new UploadedFile($path, 'evil.jpg', 'image/jpeg', null, true);

        $this->signIn($this->staff(Role::Author))->post('/admin/media', ['file' => $file])->assertSessionHasErrors('file');
        $this->assertDatabaseCount('media', 0);
    }

    public function test_approval_requires_metadata_and_role_then_publishes_derivatives_only(): void
    {
        $author = $this->staff(Role::Author);
        $editor = $this->staff(Role::Editor);
        $this->signIn($author)->post('/admin/media', ['file' => $this->jpegWithMetadata()]);
        $media = Media::firstOrFail();

        $this->post('/admin/media/'.$media->id.'/approve')->assertForbidden();
        $this->signIn($editor)->post('/admin/media/'.$media->id.'/approve')->assertSessionHasErrors('media');

        $this->put('/admin/media/'.$media->id, ['alt' => 'A green field', 'credit' => 'Staff photographer', 'license' => 'Staff photo'])->assertRedirect();
        $this->post('/admin/media/'.$media->id.'/approve')->assertSessionHasNoErrors();

        $media->refresh();
        $this->assertTrue($media->isPublic());
        $public = Storage::disk('public')->allFiles();
        $this->assertNotEmpty($public);
        $this->assertFalse(collect($public)->contains(fn ($f) => str_contains($f, 'original')));
    }

    public function test_unscanned_media_cannot_be_approved_when_policy_forbids(): void
    {
        config(['media.allow_unscanned' => false]);
        $editor = $this->staff(Role::Editor);
        $this->signIn($editor)->post('/admin/media', ['file' => $this->jpegWithMetadata(), 'alt' => 'A', 'credit' => 'B', 'license' => 'C']);
        $this->post('/admin/media/'.Media::first()->id.'/approve')->assertSessionHasErrors('media');
    }

    public function test_staging_preview_is_staff_only(): void
    {
        $author = $this->staff(Role::Author);
        $this->signIn($author)->post('/admin/media', ['file' => $this->jpegWithMetadata()]);
        $media = Media::first();
        $this->get('/admin/media/'.$media->id.'/staging-preview')->assertOk()->assertHeader('Cache-Control', 'no-store, private');
        $this->post('/logout');
        $this->get('/admin/media/'.$media->id.'/staging-preview')->assertRedirect('/login');
    }
}
