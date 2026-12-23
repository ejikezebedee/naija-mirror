{{-- Link-preview tags (Open Graph, X cards) for every public page: what Facebook, WhatsApp, X, LinkedIn, Telegram,
     Slack and others show when a link to this site is shared. og:url always equals the canonical address.
     Pages set @section title / description / canonical / ogtype as before; a story passes $shareImage
     (App\Support\ShareImage: its photo, else its headline card). Without one the branded card is used.
     Sections arrive already escaped. --}}
@php($metaTitle = $__env->yieldContent('title', config('app.name')))
@php($metaDescription = $__env->yieldContent('description', config('site.description')))
@php($twitterHandle = preg_match('/^@?([A-Za-z0-9_]{1,15})$/', trim((string) config('site.twitter_handle')), $handleMatch) === 1 ? $handleMatch[1] : '')
<meta property="og:site_name" content="{{ config('app.name') }}">
<meta property="og:locale" content="en_NG">
<meta property="og:title" content="{!! $metaTitle !!}">
<meta property="og:description" content="{!! $metaDescription !!}">
<meta property="og:url" content="@yield('canonical', url()->current())">
<meta property="og:type" content="@yield('ogtype', 'website')">
<meta name="twitter:card" content="summary_large_image">
@if($twitterHandle !== '')
<meta name="twitter:site" content="{{ '@'.$twitterHandle }}">
@endif
<meta name="twitter:title" content="{!! $metaTitle !!}">
<meta name="twitter:description" content="{!! $metaDescription !!}">
@hasSection('ogimage')
@yield('ogimage')
@else
@php($shareImage = isset($shareImage) && $shareImage instanceof \App\Support\ShareImage ? $shareImage : \App\Support\ShareImage::default())
<meta property="og:image" content="{{ $shareImage->url }}">
@if($shareImage->isSecure())
<meta property="og:image:secure_url" content="{{ $shareImage->url }}">
@endif
@if($shareImage->type)
<meta property="og:image:type" content="{{ $shareImage->type }}">
@endif
@if($shareImage->width && $shareImage->height)
<meta property="og:image:width" content="{{ $shareImage->width }}">
<meta property="og:image:height" content="{{ $shareImage->height }}">
@endif
<meta property="og:image:alt" content="{{ $shareImage->alt }}">
<meta name="twitter:image" content="{{ $shareImage->url }}">
<meta name="twitter:image:alt" content="{{ $shareImage->alt }}">
@endif
@yield('social')
