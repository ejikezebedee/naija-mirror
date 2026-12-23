<?php

namespace App\Services\NewsEngine;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Speaks with the news engine's door (its engine/control.py). The address and key come from the server's settings only,
 * redirects are never followed, and an answer that is not the expected JSON counts as no answer.
 */
class NewsEngine
{
    public function connected(): bool
    {
        return config('news_engine.url') !== '' && config('news_engine.key') !== '';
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

    /** @param  array<string, mixed>  $change */
    public function settings(array $change): void
    {
        $this->ask('PUT', 'settings', $change);
    }

    public function wish(int $event, string $what): void
    {
        $this->ask('POST', 'wish', ['event' => $event, 'what' => $what]);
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
        if (! $this->connected()) {
            throw new EngineTrouble('The news engine is not connected to this website yet.');
        }
        try {
            $response = Http::withToken((string) config('news_engine.key'))->acceptJson()->asJson()->withoutRedirecting()
                ->connectTimeout(2)->timeout(max(1, (int) config('news_engine.timeout')))
                ->send($method, config('news_engine.url').'/v1/'.$path, $body === null ? [] : ['json' => $body]);
        } catch (ConnectionException) {
            throw new EngineTrouble('The news engine does not answer. It may be switched off or starting.');
        }
        $data = $response->json();
        if (in_array($response->status(), [404, 422], true) && is_array($data) && is_string($data['error'] ?? null)) {
            throw new EngineTrouble('The engine says: '.mb_substr($data['error'], 0, 200).'.', $response->status());
        }
        if ($response->status() !== 200 || ! is_array($data) || array_diff($needs, array_keys($data)) !== []) {
            Log::warning('The news engine gave an unusable answer.', ['path' => $path, 'status' => $response->status()]);
            throw new EngineTrouble('The news engine does not answer as it should. Its address or key may be wrong.');
        }

        return $data;
    }
}
