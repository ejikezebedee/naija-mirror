<?php

namespace App\Http\Controllers\Public;

use App\Mail\ReaderCode;
use App\Services\Comments\CommentGuard;
use App\Support\ArticleSlug;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;

final class ReaderController
{
    public function show(Request $request): Response
    {
        $story = $request->query('story');
        $story = is_string($story) && strlen($story) <= ArticleSlug::MAX_LENGTH && preg_match(ArticleSlug::PATTERN, $story) ? $story : null;

        return response()->view('reader', ['story' => $story,
            'checking' => $request->session()->has('reader_challenge') && ! $request->boolean('change'),
        ])->header('Cache-Control', 'private, no-store')->header('X-Robots-Tag', 'noindex, nofollow');
    }

    public function send(Request $request, CommentGuard $guard): RedirectResponse
    {
        if ($request->session()->has('reader_hash')) {
            return redirect()->route('reader');
        }
        $input = $request->validateWithBag('reader', [
            'address' => ['required', 'string', 'max:255', 'email:rfc'],
            'story' => ['nullable', 'string', 'max:80', 'regex:'.ArticleSlug::PATTERN],
        ]);
        $hash = $guard->emailHash($input['address']);
        $story = $input['story'] ?? null;
        $retry = static fn () => redirect()->route('reader', ['story' => $story, 'change' => 1])
            ->withErrors(['address' => 'We could not send a code. Please try again later.'], 'reader');
        if (! app()->environment('testing') && config('mail.default') !== 'smtp') {
            return $retry();
        }
        if (! Cache::add('reader:cooldown:'.$hash, true, 60) ||
            RateLimiter::increment('reader:hour:'.$hash, 3600) > 5) {
            return $retry();
        }

        $id = Str::random(48);
        $code = (string) random_int(10000000, 99999999);
        $key = 'reader:challenge:'.$id;
        $challenge = ['digest' => $this->digest($id, $code), 'hash' => $hash, 'story' => $story];
        if (! Cache::put($key, $challenge, 600)) {
            return $retry();
        }
        try {
            Mail::to($input['address'])->send(new ReaderCode($code));
        } catch (\Throwable) {
            Cache::forget($key);

            return $retry();
        }
        $previous = $request->session()->pull('reader_challenge');
        if (is_string($previous)) {
            Cache::forget('reader:challenge:'.$previous);
        }
        $request->session()->put('reader_challenge', $id);

        return redirect()->route('reader', ['story' => $story]);
    }

    public function verify(Request $request): RedirectResponse
    {
        $id = $request->session()->get('reader_challenge');
        $code = $request->input('code');
        $error = static fn () => redirect()->route('reader')
            ->withErrors(['code' => 'Invalid or expired code. Try again or request a new one.'], 'reader');
        if (! is_string($id) || ! is_string($code) || ! preg_match('/^[0-9]{8}$/D', $code)) {
            return $error();
        }

        $key = 'reader:challenge:'.$id;
        $challenge = Cache::get($key);
        if (! is_array($challenge) || RateLimiter::increment('reader:tries:'.$id, 600) > 5) {
            Cache::forget($key);
            $request->session()->forget('reader_challenge');

            return $error();
        }
        if (! hash_equals($challenge['digest'], $this->digest($id, $code))) {
            return $error();
        }
        // Only one simultaneous submission can claim this code.
        if (! Cache::add('reader:used:'.$id, true, 600)) {
            return $error();
        }
        Cache::forget($key);
        $request->session()->forget('reader_challenge');
        $hash = $challenge['hash'];
        DB::table('reader_profiles')->insertOrIgnore(['email_hash' => $hash, 'created_at' => now()]);
        $name = DB::table('reader_profiles')->where('email_hash', $hash)->value('display_name');
        $request->session()->regenerate(true);
        $request->session()->put(['reader_hash' => $hash, 'reader_name' => $name]);

        $order = $request->session()->pull('reader_order');
        if (is_string($order)) {
            return redirect()->route('membership.order', $order);
        }

        return $challenge['story'] ? redirect()->to(route('article', $challenge['story']).'#comments')
            : redirect()->route('home');
    }

    public function logout(Request $request): RedirectResponse
    {
        $request->session()->forget(['reader_hash', 'reader_name', 'reader_challenge', 'reader_order']);
        $request->session()->regenerate(true);

        return redirect()->route('home');
    }

    private function digest(string $id, string $code): string
    {
        return hash_hmac('sha256', 'reader|'.$id.'|'.$code, (string) config('app.key'));
    }
}
