<?php

namespace App\Http\Controllers\Admin;

use App\Services\Seo\SeoAuditor;
use App\Services\Seo\SitemapService;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;

class SeoController
{
    public function audit(SeoAuditor $auditor, SitemapService $sitemaps): View
    {
        Gate::authorize('seo.manage');

        return view('admin.seo', $auditor->run() + ['shards' => $sitemaps->index()]);
    }
}
