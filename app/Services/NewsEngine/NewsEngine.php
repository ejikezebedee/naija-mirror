<?php

namespace App\Services\NewsEngine;

use App\Support\TransferMirror;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Speaks with the news engine's door (its engine/control.py). The address and key come from the server's settings only,
 * redirects are never followed, and an answer that is not the expected JSON counts as no answer.
 *
 * There can be two of them: the live newsroom's engine and one for football. Each has its own store, door, key and event
 * numbers, so event 12 of one is never event 12 of the other.
 */
class NewsEngine
{
    public const NEWS = 'news';

    public const FOOTBALL = 'football';

    /** `title` is the name of its page, `who` its name where the whole automated newsroom is meant. */
    private const WORDS = [
        self::NEWS => ['title' => 'News engine', 'who' => 'live newsroom', 'sources' => 'News sources', 'back' => 'Back to the engine',
            'about' => 'It reads the news sources, chooses stories, writes them and checks them. You decide here what it does.'],
        self::FOOTBALL => ['title' => 'Football engine', 'who' => 'football engine', 'sources' => 'Football sources', 'back' => 'Back to the Football engine',
            'about' => 'It reads the football sources, chooses football stories for Transfer Mirror, writes them and checks them. You decide here what it does.'],
    ];

    public function __construct(public readonly string $id = self::NEWS)
    {
        if (! isset(self::WORDS[$id])) {
            throw new \InvalidArgumentException('Unknown engine "'.$id.'".');
        }
    }

    /**
     * The engine that hands in its packages with the key of this name; null for any other key, and for a name that fits both.
     * The live newsroom names its submitting key, football the beginning of all its keys.
     */
    public static function ofToken(?string $name): ?self
    {
        $found = self::fitting((string) $name);

        return count($found) === 1 ? $found[0] : null;
    }

    /** A name that fits both engines is a mistake on the server: nobody can tell who speaks, so the key may do nothing. */
    public static function unclear(string $token): bool
    {
        return count(self::fitting($token)) > 1;
    }

    /** @return list<self> */
    private static function fitting(string $token): array
    {
        $prefix = (new self(self::FOOTBALL))->setting('token_prefix');

        return $token === '' ? [] : array_values(array_filter([new self, new self(self::FOOTBALL)], fn (self $engine) => $engine->id === self::NEWS
            ? $engine->setting('token') === $token : $prefix !== '' && str_starts_with($token, $prefix)));
    }

    /**
     * Whether the site can tell the two engines' keys apart. From then on each works in its own field (inField) and has a pause
     * and numbers of the day of its own (NewsroomDesk); before, everything is one newsroom.
     */
    public static function apart(): bool
    {
        return (new self(self::FOOTBALL))->setting('token_prefix') !== '';
    }

    /** For whom a key works: football's keys for football, every other key for the live newsroom. */
    public static function behind(string $token): self
    {
        return new self(self::ofToken($token)?->id === self::FOOTBALL ? self::FOOTBALL : self::NEWS);
    }

    /** Whose stories stand in this section. */
    public static function ofSection(string $section): self
    {
        return new self(self::apart() && $section === TransferMirror::SECTION ? self::FOOTBALL : self::NEWS);
    }

    /** Whether the key of this name may touch a story of this section. */
    public static function inField(string $token, string $section): bool
    {
        return self::behind($token)->id === self::ofSection($section)->id;
    }

    /** Whether the key of this name may hand in a graphic. Graphics are for football stories: once football has keys of its own, only those. */
    public static function draws(string $token): bool
    {
        return self::ofToken($token)?->id === (self::apart() ? self::FOOTBALL : self::NEWS);
    }

    /** Whether the site shows this engine at all. The live newsroom's always (its page says when it is not connected). */
    public function known(): bool
    {
        return $this->id === self::NEWS || $this->setting('url') !== '' || $this->setting('key') !== '';
    }

    public function connected(): bool
    {
        return $this->setting('url') !== '' && $this->setting('key') !== '';
    }

    /** The other engine, when the site has one. */
    public function other(): ?self
    {
        $other = new self($this->id === self::NEWS ? self::FOOTBALL : self::NEWS);

        return $other->known() ? $other : null;
    }

    /**
     * The names of football's settings that the server lacks although it has another of them: a half set up engine.
     *
     * @return list<string>
     */
    public static function missing(): array
    {
        $football = new self(self::FOOTBALL);
        $missing = array_filter(['url', 'key', 'token_prefix'], fn (string $name) => $football->setting($name) === '');

        return count($missing) === 3 ? [] : array_values(array_map(fn (string $name) => 'NEWS_ENGINE_FOOTBALL_'.strtoupper($name), $missing));
    }

    /** Which engine a key of this name was probably meant for, when only its capital letters are wrong; null when none is. */
    public static function nearly(string $token): ?string
    {
        [$name, $prefix] = [(new self)->setting('token'), (new self(self::FOOTBALL))->setting('token_prefix')];
        [$small, $football] = [mb_strtolower($token), mb_strtolower($prefix)];

        return match (true) {
            $prefix !== '' && ! str_starts_with($token, $prefix) && str_starts_with($small, $football) => '"'.$token.'" begins like NEWS_ENGINE_FOOTBALL_TOKEN_PREFIX ("'.$prefix.'") only when capital letters do not count, and they do: it is no key of the football engine.',
            $name !== '' && $token !== $name && $small === mb_strtolower($name) => '"'.$token.'" differs from NEWS_ENGINE_TOKEN_NAME ("'.$name.'") only in capital letters, and they count: a yes on the News engine page does not serve this key.',
            default => null,
        };
    }

    /** Whether football is written elsewhere: the live newsroom's engine, once football has one of its own. */
    public function withoutFootball(): bool
    {
        return $this->id === self::NEWS && $this->other() !== null;
    }

    public function word(string $what): string
    {
        return self::WORDS[$this->id][$what];
    }

    /** The address of one of its pages in the office. */
    public function to(string $page, mixed $with = []): string
    {
        return route('admin.'.$this->id.'-engine.'.$page, $with);
    }

    private function setting(string $name): string
    {
        return (string) config('news_engine.'.($this->id === self::FOOTBALL ? 'football.' : '').$name);
    }

    /** @return array<string, mixed> */
    public function state(): array
    {
        return $this->ask('GET', 'state', needs: ['last_turn', 'settings', 'problems', 'sources', 'ai', 'desks', 'waiting', 'chosen', 'next', 'wait']);
    }

    /** @return list<array<string, mixed>> */
    public function sources(): array
    {
        return array_values($this->ask('GET', 'sources', needs: ['sources'])['sources']);
    }

    /** @return array<string, mixed> */
    public function story(int $event): array
    {
        return $this->ask('GET', 'story/'.$event, needs: ['title', 'state', 'why', 'reports', 'problems', 'removed']);
    }

    /**
     * @param  array<string, mixed>  $change
     * @return array<string, mixed>  what the engine answers; it names its settings as they are now
     */
    public function settings(array $change): array
    {
        return $this->ask('PUT', 'settings', $change);
    }

    /** @param  string|null  $text  the engine's mark of the text that was read; only for "send" */
    public function wish(int $event, string $what, ?string $text = null): void
    {
        $this->ask('POST', 'wish', ['event' => $event, 'what' => $what] + ($text === null ? [] : ['text' => $text]));
    }

    /**
     * @param  array<string, mixed>|null  $body
     * @param  list<string>  $needs
     * @return array<string, mixed>
     *
     * @throws EngineTrouble
     */
    private function ask(string $method, string $path, ?array $body = null, array $needs = []): array
    {
        $name = mb_strtolower($this->word('title'));
        if (! $this->connected()) {
            throw new EngineTrouble('The '.$name.' is not connected to this website yet.');
        }
        try {
            $response = Http::withToken($this->setting('key'))->acceptJson()->asJson()->withoutRedirecting()
                ->connectTimeout(2)->timeout(max(1, (int) config('news_engine.timeout')))
                ->send($method, $this->setting('url').'/v1/'.$path, $body === null ? [] : ['json' => $body]);
        } catch (ConnectionException) {
            throw new EngineTrouble('The '.$name.' does not answer. It may be switched off or starting.', unsure: $method !== 'GET');
        }
        $data = $response->json();
        if (in_array($response->status(), [404, 422], true) && is_array($data) && is_string($data['error'] ?? null)) {
            throw new EngineTrouble('The engine says: '.mb_substr($data['error'], 0, 200).'.', $response->status());
        }
        if ($response->status() !== 200 || ! is_array($data) || array_diff($needs, array_keys($data)) !== []) {
            Log::warning('The '.$name.' gave an unusable answer.', ['path' => $path, 'status' => $response->status()]);
            throw new EngineTrouble('The '.$name.' does not answer as it should. Its address or key may be wrong.', unsure: $method !== 'GET');
        }

        return $data;
    }
}
