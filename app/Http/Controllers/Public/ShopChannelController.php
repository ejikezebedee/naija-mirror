<?php

namespace App\Http\Controllers\Public;

use App\Models\ShopChannel;
use App\Services\ContentCache;
use App\Services\Shop\Channels\ChannelKind;
use App\Services\Shop\Channels\Channels;
use Illuminate\Http\Response;

/** The file of a channel, for whoever the owner gave the address. */
final class ShopChannelController
{
    public function __invoke(string $channel, string $token, ContentCache $cache): Response
    {
        $kind = ChannelKind::tryFrom($channel);
        abort_unless($kind !== null && Channels::isOn(), 404);
        $one = ShopChannel::query()->with('changes')->where('key', $kind->value)->where('is_on', true)->first();
        abort_unless($one !== null && hash_equals($one->token, $token), 404);
        if ($one->read_at === null || $one->read_at->lt(now()->subMinutes(5))) {
            ShopChannel::query()->whereKey($one->id)->toBase()->update(['read_at' => now()]);
        }

        return self::file($kind, $cache->remember('shop-channel:'.$one->id.':'.$one->currency, fn () => Channels::lines($one), 300, 600), $kind === ChannelKind::List);
    }

    /**
     * @param  list<array<string, string>>  $lines
     * @param  bool  $person  for a person and not for a program
     */
    public static function file(ChannelKind $kind, array $lines, bool $person): Response
    {
        $file = $kind->isXml() ? response()->view('shop.feed', ['lines' => $lines]) : response(Channels::csv($kind, $lines, $person));
        $file->headers->add(['Content-Type' => $kind->isXml() ? 'application/xml; charset=UTF-8' : 'text/csv; charset=UTF-8', 'Cache-Control' => 'private, max-age=300', 'X-Robots-Tag' => 'noindex, nofollow']);

        return $file;
    }
}
