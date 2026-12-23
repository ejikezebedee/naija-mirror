<?php

namespace App\Http\Controllers\Public;

use App\Services\Analytics\GeoIp;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class LanguageController
{
    /** No location or user data in the shared HTML cache. */
    public function detect(Request $request, GeoIp $geo): JsonResponse
    {
        $country = $geo->country($request->ip());

        return $this->reply(['language' => self::choose($country, $request->getLanguages())]);
    }

    /**
     * A reader whose phone or browser is set to English always gets the English original, whatever the country (owner,
     * 2026-12-22). Everyone else gets a language of the country, their own when it is one of them.
     *
     * @param  string[]  $preferred  the browser's languages, first choice first
     */
    public static function choose(?string $country, array $preferred): string
    {
        if (strtolower((string) preg_split('/[-_]/', (string) reset($preferred))[0]) === 'en') {
            return 'en';
        }
        $choices = config('languages.countries')[$country ?? ''] ?? config('languages.available');
        if (count($choices) === 1) {
            return $choices[0];
        }
        foreach ($preferred as $locale) {
            $code = strtolower((string) preg_split('/[-_]/', $locale)[0]);
            $code = ['nb' => 'no', 'nn' => 'no', 'fil' => 'tl', 'iw' => 'he', 'nso' => 'ns'][$code] ?? $code;
            if (in_array($code, $choices, true)) {
                return $code;
            }
        }

        return $choices[0];
    }

    public function translate(Request $request): JsonResponse
    {
        $data = $request->json()->all();
        $lang = $data['lang'] ?? null;
        $texts = $data['texts'] ?? null;
        if (! $request->isJson() || strlen($request->getContent()) > 48000 ||
            ! in_array($lang, config('languages.available'), true) || $lang === 'en' ||
            ! is_array($texts) || ! array_is_list($texts) || ! count($texts) || count($texts) > 48) {
            return $this->reply([], 422);
        }
        $length = 0;
        foreach ($texts as $line) {
            if (! is_string($line) || trim($line) === '' || mb_strlen($line) > 500) {
                return $this->reply([], 422);
            }
            $length += mb_strlen($line);
        }
        if ($length > 12000) {
            return $this->reply([], 422);
        }

        // A local, network-isolated process. Inference runs outside PHP workers.
        $socket = @stream_socket_client('unix://'.storage_path('app/mirror-language/engine.sock'), $errno, $errstr, 0.3);
        if (! $socket) {
            return $this->reply([], 503);
        }
        try {
            stream_set_timeout($socket, 1);
            $payload = json_encode(['lang' => $lang, 'texts' => $texts], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)."\n";
            if (@fwrite($socket, $payload) !== strlen($payload)) {
                return $this->reply([], 503);
            }
            $result = json_decode((string) @fgets($socket, 262144), true);
            if (! is_array($result) || count($result) !== count($texts)) {
                return $this->reply([], 503);
            }

            return $this->reply(['translations' => $result]);
        } finally {
            fclose($socket);
        }
    }

    private function reply(array $data, int $status = 200): JsonResponse
    {
        return response()->json($data, $status, [
            'Cache-Control' => 'private, no-store',
            'X-Robots-Tag' => 'noindex, nofollow',
        ]);
    }
}
