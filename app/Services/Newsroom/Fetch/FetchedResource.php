<?php

namespace App\Services\Newsroom\Fetch;

/**
 * A fetched document: the final URL after redirects, the media type (lower case, no parameters), the body and the
 * charset the Content-Type declared (lower case, null when none).
 */
final readonly class FetchedResource
{
    public function __construct(
        public string $url,
        public string $contentType,
        public string $body,
        public ?string $charset = null,
    ) {}
}
