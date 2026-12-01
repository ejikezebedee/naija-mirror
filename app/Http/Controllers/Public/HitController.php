<?php

namespace App\Http\Controllers\Public;

use App\Services\Analytics\Tracker;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * Receives the reader analytics beacon from this site's own pages (see Tracker for what is kept).
 * Always answers 204 so a reader's page never waits on, or learns anything from, analytics.
 */
class HitController
{
    public function __invoke(Request $request, Tracker $tracker): Response
    {
        if ($this->fromThisSite($request)) {
            $data = json_decode((string) $request->getContent(), true);
            if (is_array($data) && strlen((string) $request->getContent()) <= 4096) {
                $tracker->recordQuietly($request, $data);
            }
        }

        return response()->noContent()->header('Cache-Control', 'no-store');
    }

    /** Browsers mark where a request comes from; only this site's own pages are counted. */
    private function fromThisSite(Request $request): bool
    {
        $fetchSite = $request->headers->get('Sec-Fetch-Site');
        if ($fetchSite !== null) {
            return $fetchSite === 'same-origin';
        }
        $origin = $request->headers->get('Origin');

        return $origin !== null && strtolower((string) parse_url($origin, PHP_URL_HOST)) === strtolower($request->getHost());
    }
}
