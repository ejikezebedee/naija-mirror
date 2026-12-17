<?php

namespace App\Services\Newsroom\Fetch;

use GuzzleHttp\Exception\TransferException;
use GuzzleHttp\Handler\CurlHandler;
use GuzzleHttp\Psr7\Uri;
use GuzzleHttp\Psr7\UriResolver;
use Illuminate\Http\Client\HttpClientException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\UriInterface;

/**
 * Fetches an address from the internet for the automated newsroom (ported from the unmerged feature/ai-desk branch).
 * Every address comes from a package sent by a machine that reads untrusted web pages, so every request is treated as
 * a possible server-side request forgery:
 *
 * - https only, port 443 only, no user information, plain ASCII host names (or IP literals);
 * - the host is resolved (injectable resolver, default gethostbynamel) and refused unless EVERY address is public
 *   (not private, loopback, link-local, reserved, shared/CGNAT, documentation, multicast, NAT64 or 6to4), failing
 *   closed when nothing resolves; IP-literal hosts must be public too;
 * - the connection is pinned to the checked address with CURLOPT_RESOLVE, so a second DNS answer cannot swap in a
 *   private address. The curl handler is forced so the pin is always applied (Guzzle sends `stream` requests through
 *   its PHP-stream handler, which ignores curl options), and proxies are switched off (a proxy would resolve the
 *   host itself);
 * - redirects are not followed by the client: at most 3 are followed here, each hop re-checked with the same rules,
 *   including `$requiredHost` (same host or a subdomain of it) when given; one time limit covers the whole call (every
 *   hop and DNS lookup), not each request;
 * - only the media types the caller allows are accepted (default HTML and feed/XML; null = any type, used for the
 *   source reachability check); a PDF is refused with "pdf not supported" unless the caller allows it;
 * - the body is limited to `$maxBytes`: a larger declared length is refused before reading, the transfer is aborted
 *   once more bytes arrive, and no more than `$maxBytes` are read. Content is not decoded by curl (no
 *   Accept-Encoding), so the limit counts the bytes received.
 *
 * - a site that answers 429 Too Many Requests is asked again at most RATE_LIMIT_RETRIES times, after the wait its
 *   Retry-After header asks for (seconds or a date, at most RATE_LIMIT_MAX_WAIT seconds) or else 2 then 4 seconds, and
 *   only while the wait fits in the time left; then the call fails with "HTTP 429" as before. Nothing else changes
 *   between tries (same address, same user agent): this waits for the site, it never works around its protection.
 *
 * Refusals and failures throw FetchException with a short message that is safe to store. Every HTTP client or
 * transfer failure is converted (the original exception is not chained), so no other exception type leaves get().
 */
final class SafeFetcher
{
    public const USER_AGENT = 'TheNaijaMirror-Newsroom/1.0 (+https://thenaijamirror.com)';

    public const TIMEOUT = 20;

    public const MAX_REDIRECTS = 3;

    public const HTML_TYPES = ['text/html', 'application/xhtml+xml'];

    public const FEED_TYPES = ['application/rss+xml', 'application/atom+xml', 'application/xml', 'text/xml'];

    private const REDIRECT_STATUSES = [301, 302, 303, 307, 308];

    /** How many times a 429 Too Many Requests answer is asked again (movements desk fix of 2026-12-13). */
    public const RATE_LIMIT_RETRIES = 2;

    /** The longest wait, in seconds, before asking again after a 429. */
    public const RATE_LIMIT_MAX_WAIT = 8;

    /** An ASCII host name whose last label starts with a letter (so numeric forms such as 2130706433 are refused). */
    public const HOST_NAME = '/^(?=.{1,253}$)(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)*[a-z](?:[a-z0-9-]{0,61}[a-z0-9])?$/';

    /** @var \Closure(string): (list<string>|false) */
    private readonly \Closure $resolver;

    /** @var \Closure(): callable makes the Guzzle handler for one request (default: a new CurlHandler) */
    private readonly \Closure $transport;

    /** @var \Closure(float): void waits the given number of seconds (default: usleep; tests record the waits) */
    private readonly \Closure $sleeper;

    /**
     * @param  (\Closure(string): (list<string>|false))|null  $resolver  returns the host's addresses, or false
     * @param  (\Closure(): callable)|null  $transport  makes the Guzzle handler for each request; only tests replace
     *                                                  the default curl handler (which applies the DNS pin)
     * @param  (\Closure(float): void)|null  $sleeper  waits before a 429 is asked again; only tests replace it
     */
    public function __construct(?\Closure $resolver = null, ?\Closure $transport = null, ?\Closure $sleeper = null)
    {
        $this->resolver = $resolver ?? static fn (string $host): array|false => gethostbynamel($host);
        $this->transport = $transport ?? static fn (): callable => new CurlHandler;
        $this->sleeper = $sleeper ?? static function (float $seconds): void {
            usleep((int) round($seconds * 1_000_000));
        };
    }

    /**
     * @param  list<string>|null  $types  accepted media types (lower case, no parameters); null accepts any type
     * @param  float|null  $timeout  seconds for the whole call, at most TIMEOUT (null = TIMEOUT): every redirect hop and
     *                               DNS lookup counts against it, and each request gets only the time that is left. A
     *                               lookup cannot be interrupted (gethostbynamel), so a slow one is noticed when it
     *                               returns: nothing more is sent and the call fails with "time limit reached".
     */
    public function get(string $url, int $maxBytes = 2_000_000, ?string $requiredHost = null, ?array $types = [...self::HTML_TYPES, ...self::FEED_TYPES], ?float $timeout = null): FetchedResource
    {
        $timeout = $timeout === null ? (float) self::TIMEOUT : max(0.5, min((float) self::TIMEOUT, $timeout));
        $deadline = Carbon::now()->addMilliseconds((int) round($timeout * 1000));
        $requiredHost = $requiredHost === null ? null : strtolower($requiredHost);
        $uri = $this->parse($url);

        $rateLimited = 0;
        for ($redirects = 0; ; $redirects++) {
            $pinnedAddress = $this->check($uri, $requiredHost);
            $left = Carbon::now()->diffInMilliseconds($deadline, false) / 1000;
            if ($left <= 0) {
                throw new FetchException('time limit reached');
            }
            $response = $this->send($uri, $pinnedAddress, $maxBytes, $types, $left);
            $status = $response->getStatusCode();

            if (in_array($status, self::REDIRECT_STATUSES, true)) {
                $response->getBody()->close();
                if ($redirects >= self::MAX_REDIRECTS) {
                    throw new FetchException('too many redirects');
                }
                $location = $response->getHeaderLine('Location');
                if ($location === '') {
                    throw new FetchException('redirect without a location');
                }
                $uri = UriResolver::resolve($uri, $this->parse($location));

                continue;
            }

            if ($status === 429 && $rateLimited < self::RATE_LIMIT_RETRIES) {
                $response->getBody()->close();
                $wait = $this->retryAfter($response->getHeaderLine('Retry-After'), $rateLimited);
                // Ask again only when the wait and a request still fit in the time left.
                if ($wait + 1.0 < Carbon::now()->diffInMilliseconds($deadline, false) / 1000) {
                    $rateLimited++;
                    ($this->sleeper)($wait);
                    $redirects--;

                    continue;
                }

                throw new FetchException('HTTP 429');
            }

            if ($status < 200 || $status >= 300) {
                $response->getBody()->close();

                throw new FetchException('HTTP '.$status);
            }

            $contentType = $this->acceptedType($response, $maxBytes, $types);
            $charset = preg_match('/;\s*charset\s*=\s*"?\s*([a-z0-9_.:-]+)/i', $response->getHeaderLine('Content-Type'), $m) === 1 ? strtolower($m[1]) : null;

            return new FetchedResource((string) $uri, $contentType, $this->read($response, $maxBytes), $charset);
        }
    }

    /**
     * One request that does not follow a redirect: the absolute address a redirect answer (301, 302, 303, 307, 308)
     * points to, or null when the answer is not a redirect. The same address rules as get() apply to $url (https, port
     * 443, public addresses only, pinned connection, `$requiredHost` when given); the caller checks the target before
     * asking for it in turn. Used to open short links (App\Services\Media\VideoLinks) without reading the page they lead
     * to: the body is never returned, and a body over $maxBytes stops the transfer.
     */
    public function redirectTarget(string $url, ?string $requiredHost = null, ?float $timeout = null, int $maxBytes = 65_536): ?string
    {
        $timeout = $timeout === null ? (float) self::TIMEOUT : max(0.5, min((float) self::TIMEOUT, $timeout));
        $requiredHost = $requiredHost === null ? null : strtolower($requiredHost);
        $uri = $this->parse($url);
        $response = $this->send($uri, $this->check($uri, $requiredHost), $maxBytes, null, $timeout);
        $status = $response->getStatusCode();
        $location = $response->getHeaderLine('Location');
        $response->getBody()->close();

        if (! in_array($status, self::REDIRECT_STATUSES, true)) {
            return null;
        }
        if ($location === '') {
            throw new FetchException('redirect without a location');
        }

        return (string) UriResolver::resolve($uri, $this->parse($location));
    }

    /**
     * The seconds to wait before asking again after a 429: the Retry-After header (a number of seconds or an HTTP date),
     * at least 1 and at most RATE_LIMIT_MAX_WAIT; without a usable header 2 seconds, then 4.
     */
    private function retryAfter(string $header, int $attempt): float
    {
        $header = trim($header);
        $seconds = null;
        if (ctype_digit($header)) {
            $seconds = (float) $header;
        } elseif ($header !== '' && ($time = strtotime($header)) !== false) {
            $seconds = (float) ($time - Carbon::now()->getTimestamp());
        }
        $seconds ??= (float) (2 ** ($attempt + 1));

        return max(1.0, min((float) self::RATE_LIMIT_MAX_WAIT, $seconds));
    }

    private function parse(string $url): Uri
    {
        // Backslashes, spaces and control characters are read differently by different URL parsers.
        if ($url === '' || preg_match('/[\x00-\x20\x7f\\\\]/', $url) === 1) {
            throw new FetchException('invalid address');
        }

        try {
            return new Uri($url);
        } catch (\InvalidArgumentException) {
            throw new FetchException('invalid address');
        }
    }

    /**
     * Applies the address rules to one URL (the first or a redirect hop).
     *
     * @return string|null the checked address to pin the connection to (null for an IP-literal host)
     */
    private function check(UriInterface $uri, ?string $requiredHost): ?string
    {
        if ($uri->getScheme() !== 'https') {
            throw new FetchException('only https addresses are fetched');
        }
        if ($uri->getUserInfo() !== '') {
            throw new FetchException('addresses with user information are refused');
        }
        if ($uri->getPort() !== null && $uri->getPort() !== 443) {
            throw new FetchException('only port 443 is allowed');
        }

        $host = strtolower($uri->getHost());
        if ($host === '') {
            throw new FetchException('invalid address');
        }
        if ($requiredHost !== null && $host !== $requiredHost && ! str_ends_with($host, '.'.$requiredHost)) {
            throw new FetchException('address is not on the source host');
        }

        $literal = str_starts_with($host, '[') && str_ends_with($host, ']') ? substr($host, 1, -1) : $host;
        if (filter_var($literal, FILTER_VALIDATE_IP) !== false) {
            if (! self::isPublicAddress($literal)) {
                throw new FetchException('address is not public');
            }

            return null;
        }

        if (preg_match(self::HOST_NAME, $host) !== 1) {
            throw new FetchException('invalid host name');
        }

        $addresses = ($this->resolver)($host);
        if (! is_array($addresses) || $addresses === []) {
            throw new FetchException('host could not be resolved');
        }
        foreach ($addresses as $address) {
            if (! self::isPublicAddress($address)) {
                throw new FetchException('host resolves to a non-public address');
            }
        }

        return $addresses[0];
    }

    public static function isPublicAddress(string $address): bool
    {
        $flags = FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE | FILTER_FLAG_GLOBAL_RANGE;
        if (filter_var($address, FILTER_VALIDATE_IP, $flags) === false) {
            return false;
        }

        $packed = inet_pton($address);
        if ($packed === false) {
            return false;
        }
        if (strlen($packed) === 4) {
            return ord($packed[0]) < 224; // 224.0.0.0/4 multicast and 240.0.0.0/4 reserved
        }

        $hex = bin2hex($packed);

        return ! str_starts_with($hex, 'ff')                       // ff00::/8 multicast
            && ! str_starts_with($hex, '0064ff9b0000000000000000') // 64:ff9b::/96 NAT64
            && ! str_starts_with($hex, '0064ff9b0001')             // 64:ff9b:1::/48 local NAT64
            && ! str_starts_with($hex, '2002');                    // 2002::/16 6to4
    }

    /** @param list<string>|null $types */
    private function send(UriInterface $uri, ?string $pinnedAddress, int $maxBytes, ?array $types, float $timeout): ResponseInterface
    {
        $curl = [];
        if ($pinnedAddress !== null) {
            $pin = str_contains($pinnedAddress, ':') ? '['.$pinnedAddress.']' : $pinnedAddress;
            $curl[CURLOPT_RESOLVE] = [strtolower($uri->getHost()).':443:'.$pin];
        }
        $tooLarge = false;

        try {
            // 'stream' is kept as briefed, but the forced curl handler ignores it: the size limit is enforced by the
            // progress callback (abort) and by read().
            $response = Http::setHandler(($this->transport)())
                ->withOptions([
                    'allow_redirects' => false,
                    'stream' => true,
                    'curl' => $curl,
                    'protocols' => ['https'],
                    'proxy' => ['no' => ['*']],
                    'decode_content' => false,
                    'on_headers' => function (ResponseInterface $response) use ($maxBytes, $types) {
                        $status = $response->getStatusCode();
                        if ($status >= 200 && $status < 300) {
                            $this->acceptedType($response, $maxBytes, $types);
                        }
                    },
                    'progress' => function (int $expected, int $received) use ($maxBytes, &$tooLarge): bool {
                        return $tooLarge = $expected > $maxBytes || $received > $maxBytes;
                    },
                ])
                ->timeout($timeout)
                ->connectTimeout(min(10.0, $timeout))
                ->withUserAgent(self::USER_AGENT)
                ->accept($types === null ? '*/*' : implode(', ', $types))
                ->get((string) $uri)
                ->toPsrResponse();
        } catch (HttpClientException|TransferException $e) {
            // HttpClientException covers Laravel's ConnectionException and RequestException. The latter is what a
            // transfer failure after the headers of a 4xx/5xx response becomes (size abort, mid-body timeout, reset).
            if ($tooLarge) {
                throw self::tooLarge($maxBytes);
            }
            for ($previous = $e; $previous !== null; $previous = $previous->getPrevious()) {
                if ($previous instanceof FetchException) {
                    throw $previous;
                }
            }
            if ($e instanceof RequestException) {
                throw new FetchException('HTTP '.$e->response->status());
            }

            throw new FetchException('connection failed or timed out');
        }

        // An aborted transfer may still come back as a (truncated) response; never return it as complete.
        if ($tooLarge) {
            $response->getBody()->close();

            throw self::tooLarge($maxBytes);
        }

        return $response;
    }

    /**
     * @param  list<string>|null  $types
     * @return string the media type, lower case and without parameters
     */
    private function acceptedType(ResponseInterface $response, int $maxBytes, ?array $types): string
    {
        $type = strtolower(trim(explode(';', $response->getHeaderLine('Content-Type'))[0]));
        if ($type === 'application/pdf' && $types !== null && ! in_array($type, $types, true)) {
            throw new FetchException('pdf not supported');
        }
        if ($types !== null && ! in_array($type, $types, true)) {
            throw new FetchException('unsupported content type');
        }

        $length = $response->getHeaderLine('Content-Length');
        if (ctype_digit($length) && (int) $length > $maxBytes) {
            throw self::tooLarge($maxBytes);
        }

        return $type;
    }

    private function read(ResponseInterface $response, int $maxBytes): string
    {
        $stream = $response->getBody();
        if ($stream->isSeekable()) {
            $stream->rewind();
        }

        $body = '';
        try {
            while (! $stream->eof()) {
                $chunk = $stream->read(65536);
                if ($chunk === '') {
                    break;
                }
                $body .= $chunk;
                if (strlen($body) > $maxBytes) {
                    throw self::tooLarge($maxBytes);
                }
            }
        } catch (FetchException $e) {
            throw $e;
        } catch (\RuntimeException) {
            throw new FetchException('connection failed while reading');
        } finally {
            $stream->close();
        }

        return $body;
    }

    private static function tooLarge(int $maxBytes): FetchException
    {
        return new FetchException('response larger than '.$maxBytes.' bytes');
    }
}
