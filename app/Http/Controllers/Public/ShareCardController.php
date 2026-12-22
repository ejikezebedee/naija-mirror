<?php

namespace App\Http\Controllers\Public;

use App\Models\Article;
use App\Support\ShareCard;
use App\Support\ShareImage;
use App\Support\ShortLink;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\File;
use Throwable;

/**
 * GET /share-cards/<story code>-<fingerprint>.jpg: the link-preview card of a story without a photo (ShareCard).
 *
 * Only stories that are public and open to search engines answer; a draft, scheduled, embargoed, archived or noindexed
 * story and an unknown code all get the same 404. Each story has exactly one picture: any other fingerprint (an earlier
 * headline, a made-up one) forwards to the picture the story shares now, and draws nothing. So visitors can never make
 * more pictures than there are stories, and a platform that still holds an old address gets the current picture.
 *
 * The drawn file is kept in storage/framework/cache, which is private, is not backed up and starts empty with every
 * release; a story's earlier file is removed when a new one is drawn. The file is only ever sent after the checks
 * above, so a withdrawn story's card stops at once (copies held by browsers and proxies end within the hour).
 */
class ShareCardController
{
    public function __invoke(string $code, string $version): Response|RedirectResponse
    {
        $id = ShortLink::id($code);
        $article = $id === null ? null : Article::query()->indexable()->with(['category', 'leadMedia', 'corrections'])->find($id);
        abort_if($article === null, 404);

        $shared = ShareImage::forArticle($article)->url;
        if ($shared !== ShareCard::url($article) || $version !== ShareCard::version($article)) {
            return redirect()->to($shared, 302)->withHeaders(['Cache-Control' => 'public, max-age=300', 'X-Robots-Tag' => 'noindex']);
        }

        try {
            return $this->picture($this->bytes($article, $code, $version), 3600);
        } catch (Throwable $e) {
            report($e);

            // The site's branded card has the same size and type, so the page's tags stay true. Tried again soon.
            return $this->picture(File::get(public_path(ShareImage::DEFAULT_PATH)), 300);
        }
    }

    private function bytes(Article $article, string $code, string $version): string
    {
        $folder = self::folder();
        $file = $folder.'/'.$code.'-'.$version.'.jpg';
        if (is_file($file)) {
            return File::get($file);
        }
        $bytes = ShareCard::jpeg(ShareCard::headline($article), ShareCard::label($article));
        try {
            File::ensureDirectoryExists($folder);
            File::replace($file, $bytes); // written beside it and renamed, so nobody reads half a picture
            // Never the current picture: another first request may have written it at the same time.
            File::delete(array_filter(File::glob($folder.'/'.$code.'-*.jpg'), fn (string $kept) => basename($kept) !== basename($file)));
        } catch (Throwable $e) {
            report($e); // not kept, but still sent
        }

        return $bytes;
    }

    public static function folder(): string
    {
        return storage_path('framework/cache/share-cards');
    }

    private function picture(string $bytes, int $seconds): Response
    {
        return response($bytes, 200, [
            'Content-Type' => 'image/jpeg',
            'Cache-Control' => 'public, max-age='.$seconds,
            // A picture of a headline is not a photo of the news: it stays out of image search.
            'X-Robots-Tag' => 'noindex',
        ]);
    }
}
