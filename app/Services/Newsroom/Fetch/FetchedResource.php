<?php

namespace App\Services\Newsroom\Fetch;

/** A fetched document: the final URL after redirects, the media type (lower case, no parameters) and the body. */
final readonly class FetchedResource
{
    public function __construct(
        public string $url,
        public string $contentType,
        public string $body,
    ) {}
}
