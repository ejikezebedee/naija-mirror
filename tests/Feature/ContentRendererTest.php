<?php

namespace Tests\Feature;

use App\Models\Media;
use App\Services\Content\ContentRenderer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class ContentRendererTest extends TestCase
{
    use RefreshDatabase;

    private function render(string $markdown): string
    {
        return app(ContentRenderer::class)->render($markdown);
    }

    public function test_raw_html_and_script_are_escaped(): void
    {
        $html = $this->render("<script>alert(1)</script>\n\n<img src=x onerror=alert(1)>\n\nText <b onclick=x>bold</b>");
        $this->assertStringNotContainsString('<script', $html);
        $this->assertStringNotContainsString('<img src=x', $html);
        $this->assertStringNotContainsString('<b onclick', $html);
        $this->assertStringContainsString('&lt;b onclick=x&gt;', $html);
        $this->assertStringContainsString('&lt;script&gt;', $html);
    }

    public function test_unsafe_link_schemes_are_removed(): void
    {
        $html = $this->render('[click](javascript:alert(1)) [data](data:text/html;base64,PHNjcmlwdD4=) [ok](https://example.org/a)');
        $this->assertStringNotContainsString('javascript:', $html);
        $this->assertStringNotContainsString('data:text', $html);
        $this->assertStringContainsString('href="https://example.org/a"', $html);
        $this->assertStringContainsString('rel="noopener noreferrer"', $html);
    }

    public function test_headings_are_clamped_below_h1(): void
    {
        $html = $this->render("# Big\n\n###### Tiny");
        $this->assertStringContainsString('<h2>Big</h2>', $html);
        $this->assertStringContainsString('<h4>Tiny</h4>', $html);
        $this->assertStringNotContainsString('<h1', $html);
    }

    public function test_only_approved_library_images_render(): void
    {
        $user = $this->staff();
        $approved = Media::create([
            'uuid' => (string) Str::uuid(), 'status' => 'approved', 'original_name' => 'a.jpg', 'mime' => 'image/jpeg', 'size' => 1,
            'width' => 1600, 'height' => 900, 'sha256' => str_repeat('a', 64), 'alt' => 'Alt "quoted"', 'credit' => 'Staff', 'license' => 'Own',
            'scan_status' => 'clean', 'uploaded_by' => $user->id,
            'variants' => [['format' => 'jpeg', 'width' => 1200, 'height' => 675, 'path' => 'media/x/1200.jpg'], ['format' => 'webp', 'width' => 1200, 'height' => 675, 'path' => 'media/x/1200.webp']],
        ]);
        $staged = Media::create([
            'uuid' => (string) Str::uuid(), 'status' => 'staging', 'original_name' => 'b.jpg', 'mime' => 'image/jpeg', 'size' => 1,
            'width' => 800, 'height' => 600, 'sha256' => str_repeat('b', 64), 'scan_status' => 'pending', 'uploaded_by' => $user->id,
            'variants' => [['format' => 'jpeg', 'width' => 800, 'height' => 600, 'path' => 'media-staging/y/800.jpg']],
        ]);

        $html = $this->render("![Lead](media:{$approved->id} \"A caption\")\n\n![x](media:{$staged->id})\n\n![remote](https://evil.example/p.png)");
        $this->assertStringContainsString('<figure class="body-figure">', $html);
        $this->assertStringContainsString('A caption', $html);
        $this->assertStringContainsString('Staff', $html);
        $this->assertStringContainsString('type="image/webp"', $html);
        $this->assertStringNotContainsString('media-staging', $html);
        $this->assertStringNotContainsString('evil.example', $html);
    }

    public function test_plain_text_extraction(): void
    {
        $text = app(ContentRenderer::class)->plainText("## Head\n\nSome **bold** [link](https://x.y) ![i](media:1)");
        $this->assertSame("Head\n\nSome bold link", $text);
    }
}
