<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<meta name="robots" content="noindex,nofollow">
<meta name="csrf-token" content="{{ csrf_token() }}">
<title>@yield('title', 'Newsroom') | {{ config('app.name') }}</title>
@include('partials.brand-head')
<link rel="stylesheet" href="{{ asset('assets/site.css') }}?v={{ $assetVersion }}">
<script src="{{ asset('assets/theme-init.js') }}?v={{ $assetVersion }}"></script>
<script src="{{ asset('assets/theme.js') }}?v={{ $assetVersion }}" defer></script>
<script src="{{ asset('assets/admin.js') }}?v={{ $assetVersion }}" defer></script>
@stack('head')
</head>
<body class="admin-body">
<a class="skip" href="#main">Skip to content</a>
<div class="admin-shell">
    <aside class="admin-sidebar">
        <a class="admin-logo" href="{{ route('admin.dashboard') }}"><img src="{{ asset('brand/logo-dark-480.webp') }}" width="480" height="138" alt="{{ config('app.name') }} newsroom"></a>
        <small>EDITORIAL CONTROL CENTRE</small>
        @php($u = auth()->user())
        <nav aria-label="Newsroom navigation">
            @can('newsroom.access')
            <span class="nav-group">Publishing</span>
            <a href="{{ route('admin.dashboard') }}" @if(request()->routeIs('admin.dashboard')) aria-current="page" @endif>Overview</a>
            @endcan
            @can('executive.view')<a href="{{ route('admin.executive') }}" @if(request()->routeIs('admin.executive')) aria-current="page" @endif>Executive dashboard</a>@endcan
            @if($u->canAccess('articles.library') || $u->canAccess('articles.create'))
                <a href="{{ route('admin.articles') }}" @if(request()->routeIs('admin.articles', 'admin.edit', 'admin.revisions')) aria-current="page" @endif>Articles &amp; workflow</a>
            @endif
            @can('articles.create')<a href="{{ route('admin.create') }}" @if(request()->routeIs('admin.create') && request('kind') !== 'podcast') aria-current="page" @endif>Write article</a>@endcan
            @can('articles.create')<a href="{{ route('admin.post-video') }}" @if(request()->routeIs('admin.post-video')) aria-current="page" @endif>Post a video</a>@endcan
            @can('articles.create')<a href="{{ route('admin.create', ['kind' => 'podcast']) }}" @if(request()->routeIs('admin.create') && request('kind') === 'podcast') aria-current="page" @endif>New podcast episode</a>@endcan
            @if($u->canAccess('newsroom.access'))<a href="{{ route('admin.calendar') }}" @if(request()->routeIs('admin.calendar')) aria-current="page" @endif>Editorial calendar</a>@endif
            @can('newsroom.access')<a href="{{ route('admin.assignments') }}" @if(request()->routeIs('admin.assignments*')) aria-current="page" @endif>Assignments @php($myOpen = \App\Models\Assignment::query()->active()->where('assignee_id', $u->id)->count())@if($myOpen)<span class="pill">{{ $myOpen }}</span>@endif</a>@endcan
            @can('newsroom.manage')
                @php($breakingOn = \App\Models\BreakingAlert::query()->active()->count())
                <a href="{{ route('admin.frontpage') }}" @if(request()->routeIs('admin.frontpage')) aria-current="page" @endif>Front page</a>
                <a href="{{ route('admin.breaking') }}" @if(request()->routeIs('admin.breaking')) aria-current="page" @endif>Breaking news @if($breakingOn)<span class="pill">on</span>@endif</a>
            @endcan
            @can('newsroom.access')<a href="{{ route('admin.investigations') }}" @if(request()->routeIs('admin.investigations*')) aria-current="page" @endif>Investigations</a>@endcan
            @if($u->canAccess('media.upload'))<a href="{{ route('admin.videos') }}" @if(request()->routeIs('admin.videos*')) aria-current="page" @endif>Videos</a>@endif
            @if($u->canAccess('datasets.manage'))<a href="{{ route('admin.datasets') }}" @if(request()->routeIs('admin.datasets*')) aria-current="page" @endif>Datasets &amp; charts</a>@endif
            @if($u->canAccessAnywhere('newsroom.manage'))<a href="{{ route('admin.desks') }}" @if(request()->routeIs('admin.desks*')) aria-current="page" @endif>Desks</a>@endif
            @if($u->canAccess('politics.manage') || $u->canAccess('politics.verify'))<a href="{{ route('admin.politics.entity.index', 'projects') }}" @if(request()->is('admin/politics/projects*', 'admin/politics/promises*', 'admin/politics/budgets*')) aria-current="page" @endif>Accountability trackers</a>@endif
            @can('community.reports')
                @php($newReports = \App\Models\CommunityReport::query()->where('status', 'new')->count())
                <a href="{{ route('admin.community-reports') }}" @if(request()->routeIs('admin.community-reports*')) aria-current="page" @endif>Community reports @if($newReports)<span class="pill">{{ $newReports }} new</span>@endif</a>
            @endcan
            @can('media.upload')<a href="{{ route('admin.media') }}" @if(request()->routeIs('admin.media*')) aria-current="page" @endif>Media library</a>@endcan
            @can('taxonomy.manage')<a href="{{ route('admin.taxonomy') }}" @if(request()->routeIs('admin.taxonomy')) aria-current="page" @endif>Sections &amp; tags</a>@endcan
            @if(Route::has('admin.politics.index') && ($u->canAccess('politics.manage') || $u->canAccess('politics.verify')))
                <a href="{{ route('admin.politics.index') }}" @if(request()->routeIs('admin.politics.*')) aria-current="page" @endif>Political database</a>
            @endif
            @if($u->canAccess('analytics.view') || $u->canAccess('seo.manage') || $u->canAccess('audience.manage') || $u->canAccess('comments.moderate') || $u->canAccess('ads.manage') || $u->canAccess('ads.invoices') || $u->canAccess('ads.sponsored') || $u->canAccess('ads.revenue') || $u->canAccess('enquiries.manage'))
                <span class="nav-group">Audience &amp; search</span>
            @endif
            @can('analytics.view')<a href="{{ route('admin.analytics') }}" @if(request()->routeIs('admin.analytics')) aria-current="page" @endif>Audience analytics</a>@endcan
            @can('newsroom.ai_manage')<a href="{{ route('admin.newsroom-desk.index') }}" @if(request()->routeIs('admin.newsroom-desk.*')) aria-current="page" @endif>Automated newsroom</a>@endcan
            @can('newsroom.ai_manage')<a href="{{ route('admin.news-engine.index') }}" @if(request()->routeIs('admin.news-engine.*')) aria-current="page" @endif>News engine</a>@if((new \App\Services\NewsEngine\NewsEngine('football'))->known())<a href="{{ route('admin.football-engine.index') }}" @if(request()->routeIs('admin.football-engine.*')) aria-current="page" @endif>Football engine</a>@endif @endcan
            @can('seo.manage')
                <a href="{{ route('admin.seo') }}" @if(request()->routeIs('admin.seo')) aria-current="page" @endif>SEO audit</a>
                <a href="{{ route('admin.seo.reports') }}" @if(request()->routeIs('admin.seo.reports')) aria-current="page" @endif>SEO reports</a>
                <a href="{{ route('admin.redirects') }}" @if(request()->routeIs('admin.redirects')) aria-current="page" @endif>Redirects</a>
            @endcan
            @can('audience.manage')<a href="{{ route('admin.newsletter') }}" @if(request()->routeIs('admin.newsletter', 'admin.newsletter.export')) aria-current="page" @endif>Newsletter subscribers</a>@endcan
            @can('newsletter.send')<a href="{{ route('admin.newsletter.campaigns') }}" @if(request()->routeIs('admin.newsletter.campaign*', 'admin.newsletter.preview')) aria-current="page" @endif>Newsletter issues</a>@endcan
            @can('comments.moderate')<a href="{{ route('admin.comments') }}" @if(request()->routeIs('admin.comments')) aria-current="page" @endif>Reader comments</a>@endcan
            @can('membership.manage')<a href="{{ route('admin.membership') }}" @if(request()->routeIs('admin.membership*')) aria-current="page" @endif>Membership</a>@endcan
            @can('shop.manage')<a href="{{ route('admin.shop') }}" @if(request()->routeIs('admin.shop*')) aria-current="page" @endif>Shop</a>@elsecan('shop.orders')<a href="{{ route('admin.shop.orders') }}" @if(request()->routeIs('admin.shop*')) aria-current="page" @endif>Shop orders</a>@elsecan('shop.marketing')<a href="{{ route('admin.shop.reviews') }}" @if(request()->routeIs('admin.shop*')) aria-current="page" @endif>Shop reviews</a>@endcan
            @can('shop.supplier')<a href="{{ route('admin.supply') }}" @if(request()->routeIs('admin.supply*')) aria-current="page" @endif>Orders for you</a>@endcan
            @can('ads.manage')<a href="{{ route('admin.ads') }}" @if(request()->routeIs('admin.ads*') && ! request()->routeIs('admin.ads.invoice*', 'admin.ads.sponsored*', 'admin.ads.revenue')) aria-current="page" @endif>Advertising</a>@endcan
            @can('ads.invoices')<a href="{{ route('admin.ads.invoices') }}" @if(request()->routeIs('admin.ads.invoice*')) aria-current="page" @endif>Invoices</a>@endcan
            @can('ads.manage')<a href="{{ route('admin.placements') }}" @if(request()->routeIs('admin.placements')) aria-current="page" @endif>House ads</a>@endcan
            @can('ads.sponsored')
                @php($openSponsored = \App\Models\SponsoredRequest::query()->where('status', 'submitted')->count())
                <a href="{{ route('admin.ads.sponsored') }}" @if(request()->routeIs('admin.ads.sponsored*')) aria-current="page" @endif>Sponsored requests @if($openSponsored)<span class="pill">{{ $openSponsored }}</span>@endif</a>
            @endcan
            @can('ads.revenue')<a href="{{ route('admin.ads.revenue') }}" @if(request()->routeIs('admin.ads.revenue')) aria-current="page" @endif>Ad revenue</a>@endcan
            @can('complaints.manage')
                @php($openComplaints = \App\Models\Complaint::query()->whereIn('status', ['received', 'investigating'])->count() + \App\Models\Complaint::query()->where('appeal_status', 'pending')->count())
                <a href="{{ route('admin.complaints') }}" @if(request()->routeIs('admin.complaints*')) aria-current="page" @endif>Complaints @if($openComplaints)<span class="pill">{{ $openComplaints }}</span>@endif</a>
            @endcan
            @can('legal.register')<a href="{{ route('admin.legal') }}" @if(request()->routeIs('admin.legal', 'admin.retention')) aria-current="page" @endif>Legal register</a>@endcan
            @can('enquiries.manage')
                @php($openEnquiries = \App\Models\Enquiry::query()->where('status', 'new')->count())
                <a href="{{ route('admin.enquiries') }}" @if(request()->routeIs('admin.enquiries*')) aria-current="page" @endif>Reader enquiries @if($openEnquiries)<span class="pill">{{ $openEnquiries }} new</span>@endif</a>
            @endcan
            @can('storytellers.manage')
                @php($waitingStories = \App\Support\Tables::ready('storyteller_stories') ? \App\Models\StorytellerStory::query()->where('status', 'waiting')->count() : 0)
                <a href="{{ route('admin.storytellers') }}" @if(request()->routeIs('admin.storytellers*')) aria-current="page" @endif>Storytellers @if($waitingStories)<span class="pill">{{ $waitingStories }} waiting</span>@endif</a>
            @endcan
            @if($u->canAccess('staff.manage') || $u->canAccess('settings.manage') || $u->canAccess('audit.view') || $u->canAccess('integrations.manage'))
                <span class="nav-group">Administration</span>
            @endif
            @can('staff.manage')<a href="{{ route('admin.staff') }}" @if(request()->routeIs('admin.staff')) aria-current="page" @endif>Staff &amp; access</a>@endcan
            @can('settings.manage')<a href="{{ route('admin.settings') }}" @if(request()->routeIs('admin.settings')) aria-current="page" @endif>Publisher settings</a>@endcan
            @can('integrations.manage')<a href="{{ route('admin.integrations') }}" @if(request()->routeIs('admin.integrations')) aria-current="page" @endif>Integrations</a>@endcan
            @can('health.view')<a href="{{ route('admin.health') }}" @if(request()->routeIs('admin.health')) aria-current="page" @endif>How the site runs</a>@endcan
            @can('audit.view')<a href="{{ route('admin.audit') }}" @if(request()->routeIs('admin.audit')) aria-current="page" @endif>Audit log</a>@endcan
            <a href="{{ route('home') }}">View public website ↗</a>
        </nav>
        <form method="post" action="{{ route('logout') }}">@csrf<button>Sign out</button></form>
    </aside>
    <main id="main" class="admin-main">
        <div class="admin-top">
            <span><a href="{{ route('admin.account') }}">{{ $u->name }}</a> · {{ $u->role->label() }}
                @php($unread = $u->unreadNotifications()->count())
                · <a href="{{ route('admin.notifications') }}" class="bell" aria-label="Notifications{{ $unread ? ': '.$unread.' new' : '' }}">Notifications @if($unread)<span class="pill">{{ $unread }}</span>@endif</a></span>
            @cannot('shop.supplier')<form method="post" action="{{ route('admin.search') }}" class="admin-find" role="search" aria-label="Office">@csrf<label class="sr-only" for="admin-find">Search the office</label><input id="admin-find" type="search" name="q" maxlength="200" placeholder="Search" value="{{ request()->routeIs('admin.search') && is_string(request('q')) ? request('q') : '' }}"><button>Search</button></form>@endcannot
            <button type="button" data-theme-toggle aria-live="polite">Theme: system</button>
        </div>
        @can('newsroom.ai_manage')
            @foreach(app(\App\Services\Newsroom\NewsroomDesk::class)->all() as $newsroomDesk)
                @continue(($newsroomPause = $newsroomDesk->pausedReason()) === null)
                <div role="alert" class="error"><strong>The {{ $newsroomDesk->name() }} paused itself: {{ $newsroomPause }}</strong> <a href="{{ route('admin.newsroom-desk.index') }}">Open the automated newsroom</a></div>
            @endforeach
        @endcan
        @if(session('message'))<div role="status" class="notice">{{ session('message') }}</div>@endif
        @if($errors->any())
            <div role="alert" class="error">
                <strong>Please correct the following:</strong>
                <ul>@foreach($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul>
            </div>
        @endif
        @yield('content')
    </main>
</div>
</body>
</html>
