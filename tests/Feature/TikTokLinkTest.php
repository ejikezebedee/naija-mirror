<?php

namespace Tests\Feature;

use App\Support\TikTok;
use App\Support\VideoLink;
use App\Support\YouTube;
use Tests\TestCase;

/** Reading TikTok links (App\Support\TikTok) and the platform-neutral VideoLink. No network, no database. */
class TikTokLinkTest extends TestCase
{
    private const ID = '7301234567890123456';

    public function test_genuine_tiktok_video_links_are_reduced_to_the_id(): void
    {
        $id = self::ID;
        foreach ([
            "https://www.tiktok.com/@naijamirror/video/$id", "https://www.tiktok.com/@naija.mirror_ng/video/$id?is_from_webapp=1&sender_device=pc",
            "http://tiktok.com/@naijamirror/video/$id", "https://m.tiktok.com/@naijamirror/video/$id", "www.tiktok.com/@naijamirror/video/$id/",
            "https://m.tiktok.com/v/$id.html", "https://www.tiktok.com/embed/v2/$id", "https://www.tiktok.com/embed/$id",
            "https://www.tiktok.com/player/v1/$id", "https://WWW.TIKTOK.COM/@naijamirror/video/$id#comments",
        ] as $url) {
            $this->assertSame($id, TikTok::id($url), $url);
        }
        $this->assertSame(['id' => $id, 'user' => 'naijamirror'], TikTok::parse("https://www.tiktok.com/@naijamirror/video/$id"));
    }

    public function test_lookalike_hosts_and_non_video_links_are_refused(): void
    {
        $id = self::ID;
        foreach ([
            "https://www.tiktok.com.evil.example/@naijamirror/video/$id", "https://tiktok.com.evil.com/@a/video/$id", "https://evil.example/www.tiktok.com/@a/video/$id",
            "https://nottiktok.com/@a/video/$id", "https://www.tiktok.co/@a/video/$id", "https://www.tiktok.com:8443/@a/video/$id",
            "https://user:pass@www.tiktok.com/@a/video/$id", "ftp://www.tiktok.com/@a/video/$id", "javascript:alert('https://www.tiktok.com/@a/video/$id')",
            // Not digits, too short, or something other than a video.
            'https://www.tiktok.com/@a/video/abc123def456', 'https://www.tiktok.com/@a/video/12345', "https://www.tiktok.com/@a/video/{$id}x",
            "https://www.tiktok.com/@a/photo/$id", 'https://www.tiktok.com/@naijamirror', "https://www.tiktok.com/@a/video/$id/extra",
            "https://www.tiktok.com/@bad<name>/video/$id", "https://www.tiktok.com/@a/video/$id\"><script>", 'https://vm.tiktok.com/ZMabc123/', '',
        ] as $url) {
            $this->assertNull(TikTok::id($url), $url);
            $this->assertNull(VideoLink::fromUrl($url), $url);
        }
    }

    public function test_short_links_are_recognised_but_carry_no_id(): void
    {
        foreach (['https://vm.tiktok.com/ZMabc123/', 'vt.tiktok.com/ZSxyz789', 'https://www.tiktok.com/t/ZTRabc12/'] as $url) {
            $this->assertTrue(TikTok::isShortLink($url), $url);
            $this->assertNull(TikTok::id($url), $url);
        }
        foreach (['https://vm.tiktok.com.evil.example/ZMabc123/', 'https://vm.tiktok.com/ZMabc123/extra', 'https://evil.example/t/ZTRabc12', 'https://vm.tiktok.com/'] as $url) {
            $this->assertFalse(TikTok::isShortLink($url), $url);
        }
    }

    public function test_canonical_player_and_creation_time(): void
    {
        $id = self::ID;
        $this->assertSame("https://www.tiktok.com/@naijamirror/video/$id", TikTok::canonical($id, 'naijamirror'));
        $this->assertSame("https://www.tiktok.com/embed/v2/$id", TikTok::canonical($id));
        $this->assertSame("https://www.tiktok.com/player/v1/$id", TikTok::playerUrl($id));
        $this->assertSame(((int) $id) >> 32, TikTok::createdAt($id)?->getTimestamp());
        $this->assertNull(TikTok::createdAt('1000000000'));
        $this->assertNull(TikTok::createdAt('99999999999999999999'));
    }

    public function test_video_link_tells_platform_id_and_canonical_address(): void
    {
        $tiktok = VideoLink::fromUrl('https://m.tiktok.com/@naijamirror/video/'.self::ID.'?lang=en');
        $this->assertNotNull($tiktok);
        $this->assertTrue($tiktok->isTikTok());
        $this->assertSame([VideoLink::TIKTOK, self::ID, 'https://www.tiktok.com/@naijamirror/video/'.self::ID], [$tiktok->platform, $tiktok->id, $tiktok->url]);
        $this->assertSame('TikTok', $tiktok->platformName());
        $this->assertSame('https://www.tiktok.com/player/v1/'.self::ID, $tiktok->embedUrl());

        $youtube = VideoLink::fromUrl('https://youtu.be/dQw4w9WgXcQ?si=x');
        $this->assertNotNull($youtube);
        $this->assertSame([VideoLink::YOUTUBE, 'dQw4w9WgXcQ', YouTube::canonical('dQw4w9WgXcQ')], [$youtube->platform, $youtube->id, $youtube->url]);
        $this->assertNull($youtube->createdAt());
        // The YouTube placeholder is exactly the one existing stories already render.
        $this->assertSame((string) YouTube::placeholder('dQw4w9WgXcQ', 'T'), (string) $youtube->placeholder('T'));
    }

    public function test_tiktok_placeholder_is_click_to_load_and_escaped(): void
    {
        $html = (string) TikTok::placeholder(self::ID, 'Budget <b>debate</b> "live"', null, 'https://www.tiktok.com/@naijamirror/video/'.self::ID);
        $this->assertStringContainsString('data-tiktok="'.self::ID.'"', $html);
        $this->assertStringContainsString('video-embed--vertical', $html);
        $this->assertStringContainsString('href="https://www.tiktok.com/@naijamirror/video/'.self::ID.'"', $html);
        $this->assertStringNotContainsString('<b>', $html);
        $this->assertStringNotContainsString('<iframe', $html);
        $this->assertStringNotContainsString('player/v1', $html);
        // A link for another video is never used as the "Watch on TikTok" address.
        $other = (string) TikTok::placeholder(self::ID, 'T', null, 'https://www.tiktok.com/@x/video/7301234567890999999');
        $this->assertStringContainsString('href="https://www.tiktok.com/embed/v2/'.self::ID.'"', $other);
    }
}
