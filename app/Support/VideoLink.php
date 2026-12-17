<?php

namespace App\Support;

use Illuminate\Support\HtmlString;

/**
 * A story's featured video: which platform it is on, its id there and the one address stored for it
 * (articles.video_url). Built only from a genuine YouTube or TikTok address (App\Support\YouTube, App\Support\TikTok);
 * anything else gives null. No network is used here: TikTok short links are opened by App\Services\Media\VideoLinks.
 */
final readonly class VideoLink
{
    public const YOUTUBE = 'youtube';

    public const TIKTOK = 'tiktok';

    private function __construct(
        public string $platform,
        public string $id,
        public string $url,
    ) {}

    public static function fromUrl(?string $url): ?self
    {
        if (($id = YouTube::id($url)) !== null) {
            return new self(self::YOUTUBE, $id, YouTube::canonical($id));
        }
        if (($tiktok = TikTok::parse($url)) !== null) {
            return new self(self::TIKTOK, $tiktok['id'], TikTok::canonical($tiktok['id'], $tiktok['user']));
        }

        return null;
    }

    public function isYouTube(): bool
    {
        return $this->platform === self::YOUTUBE;
    }

    public function isTikTok(): bool
    {
        return $this->platform === self::TIKTOK;
    }

    public function platformName(): string
    {
        return $this->isYouTube() ? 'YouTube' : 'TikTok';
    }

    /** The player address that site.js loads after the reader presses Play. */
    public function embedUrl(): string
    {
        return $this->isYouTube() ? 'https://www.youtube-nocookie.com/embed/'.$this->id : TikTok::playerUrl($this->id);
    }

    /** When the platform says the video was made, when that is known from the link itself (TikTok ids carry it). */
    public function createdAt(): ?\DateTimeImmutable
    {
        return $this->isTikTok() ? TikTok::createdAt($this->id) : null;
    }

    /** Click-to-load placeholder; $poster is optional trusted HTML (the story's lead <picture>). */
    public function placeholder(string $title, ?string $poster = null): HtmlString
    {
        return $this->isYouTube()
            ? YouTube::placeholder($this->id, $title, $poster)
            : TikTok::placeholder($this->id, $title, $poster, $this->url);
    }
}
