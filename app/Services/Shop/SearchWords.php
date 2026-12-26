<?php

namespace App\Services\Shop;

use App\Models\Setting;
use App\Services\Analytics\VisitorId;
use App\Support\ShopSwitch;
use App\Support\Tables;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * The words around the search of the shop (ShopFinder): other words for the same thing, the site's own and the owner's, and
 * how often something was asked. A count is kept per day and words, without anything about who asked. Only the office reads
 * what visitors typed.
 */
final class SearchWords
{
    public const KEY = 'shop.search_words';

    /** Days a count is kept. */
    public const KEPT = 90;

    public const FIRST = 'shop.search_first';

    public const MOST_FIRST = 6;

    /** Different words counted on one day; more than that is a program and not people. */
    private const MOST_A_DAY = 1000;

    /** Different words counted for one address on one day. */
    public const MOST_A_PERSON = 30;

    /** Other words people use for the kinds and colours the shop sells, in the languages of most readers. Written like ShopFinder::plain(). */
    private const SAME = [
        'shirt' => ['tee', 'tees', 'top', 'tops', 'clothes', 'clothing', 'hemd', 'hemden', 'oberteil', 'kleidung', 'chemise', 'chemises', 'maillot', 'vetement', 'vetements', 'camisa', 'camisas', 'camiseta', 'camisetas', 'ropa', 'roupa', 'roupas', 'jersey'],
        'song' => ['music', 'track', 'tracks', 'audio', 'musik', 'lied', 'lieder', 'musique', 'chanson', 'chansons', 'musica', 'cancion', 'canciones', 'cancao', 'cancoes'],
        'digital' => ['download', 'downloads', 'file', 'files', 'datei', 'dateien', 'fichier', 'fichiers', 'archivo', 'archivos', 'arquivo', 'ebook', 'pdf'],
        'cap' => ['hat', 'hats', 'muetze', 'mutze', 'kappe', 'casquette', 'gorra', 'bone'],
        'green' => ['gruen', 'grun', 'vert', 'verte', 'verde'],
        'black' => ['schwarz', 'noir', 'noire', 'negro', 'negra', 'preto', 'preta'],
        'white' => ['weiss', 'weis', 'blanc', 'blanche', 'blanco', 'blanca', 'branco', 'branca'],
        'red' => ['rot', 'rouge', 'rojo', 'roja', 'vermelho', 'vermelha'],
        'blue' => ['blau', 'bleu', 'bleue', 'azul'],
        'yellow' => ['gelb', 'jaune', 'amarillo', 'amarilla', 'amarelo', 'amarela'],
        'grey' => ['gray', 'grau', 'gris', 'cinza'],
        'gray' => ['grey'],
        'brown' => ['braun', 'marron', 'marrom'],
        'cotton' => ['baumwolle', 'coton', 'algodon', 'algodao'],
    ];

    /** @var array<string, list<string>>|null */
    private static ?array $sorted = null;

    /** @return list<array{word: string, means: string}> the owner's own */
    public static function own(): array
    {
        return array_values((array) Setting::get(self::KEY, []));
    }

    /** @return list<string> words that mean the same, without accents; the owner's own say wins over the site's */
    public static function meaning(string $plain): array
    {
        foreach (self::own() as $one) {
            if (self::plain($one['word']) === $plain) {
                return array_values(array_filter(array_map(self::plain(...), preg_split('/[^\pL\pN\pM]+/u', $one['means']) ?: [])));
            }
        }
        if (self::$sorted === null) {
            self::$sorted = [];
            foreach (self::SAME as $means => $words) {
                foreach ($words as $word) {
                    self::$sorted[$word] = [$means];
                }
            }
        }

        return self::$sorted[$plain] ?? [];
    }

    /** Small letters and numbers only, without accents: "Èkó" and "eko" are the same word. */
    public static function plain(string $word): string
    {
        return substr((string) preg_replace('/[^a-z0-9]+/', '', strtolower(Str::ascii($word))), 0, 60);
    }

    /**
     * Counts what somebody asked, once a day for one address, whatever session or browser it comes from and however it is
     * written. The address itself is not kept: only a code of the day (VisitorId), in the cache. Nothing that could be a
     * person's own address or number is counted.
     */
    public static function count(Request $request, string $asked, ShopFinder $finder): void
    {
        $words = trim(mb_substr(trim((string) preg_replace('/[^\pL\pN\pM]+/u', ' ', Str::lower(mb_scrub($asked)))), 0, 100));
        if (! self::counts() || $words === '' || str_contains($asked, '@') || preg_match('/(\d ?){6,}/', $words)) {
            return;
        }
        $day = now()->toDateString();
        $who = 'shop:searched:'.$day.':'.VisitorId::forAddress($request, $day);
        // Over the limit nothing more is written. The second look below is for requests at the same moment.
        if ((int) Cache::get($who, 0) >= self::MOST_A_PERSON || ! Cache::add($who.':'.sha1(self::plain($words) ?: $words), true, 86400)) {
            return;
        }
        Cache::add($who, 0, 86400);
        if ((int) Cache::increment($who) > self::MOST_A_PERSON) {
            return;
        }
        $today = DB::table('shop_searches')->where('day', $day);
        if ((clone $today)->where('words', $words)->doesntExist() && (clone $today)->count() >= self::MOST_A_DAY) {
            return;
        }
        $row = ['found' => $finder->found->count(), 'exact' => $finder->found->isNotEmpty() && ! $finder->isGuess()];
        DB::table('shop_searches')->upsert([['day' => $day, 'words' => $words, 'times' => 1] + $row], ['day', 'words'], ['times' => DB::raw('shop_searches.times + 1')] + $row);
    }

    public static function counts(): bool
    {
        return ShopSwitch::Suggest->isOn() && Tables::ready('shop_searches');
    }

    /** @return list<string> searches the owner wants under the empty search field. Never taken from what visitors typed. */
    public static function first(): array
    {
        return array_values((array) Setting::get(self::FIRST, []));
    }

    /** @return Collection<int, object{words: string, times: int, found: int, exact: int}&\stdClass> with the last known result, most often first */
    public static function sums(int $days): Collection
    {
        return DB::table('shop_searches')->where('day', '>', now()->subDays($days)->toDateString())->orderBy('day')->get(['words', 'times', 'found', 'exact'])->groupBy('words')
            ->map(fn (Collection $rows, string|int $words) => (object) ['words' => (string) $words, 'times' => (int) $rows->sum('times'), 'found' => (int) $rows->last()->found, 'exact' => (int) $rows->last()->exact])
            ->sortBy([['times', 'desc'], ['words', 'asc']])->values();
    }

    public static function prune(): void
    {
        if (Tables::ready('shop_searches')) {
            DB::table('shop_searches')->where('day', '<', now()->subDays(self::KEPT)->toDateString())->delete();
        }
    }
}
