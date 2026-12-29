{{-- The rooms: Watch, Listen, Shop, About. A room without anything in it has no link (App\Support\Rooms). Menus are
     native <details>, so they work without JavaScript; site.js only closes them on Escape or a click elsewhere. --}}
@php($videosOpen = \App\Support\Rooms::videosOpen())
@php($shopOpen = \App\Support\Rooms::shopOpen())
@php($roomMenu = $videosOpen || $shopOpen ? \App\Support\Rooms::menu() : null)
<nav class="rooms" aria-label="Rooms">
    <ul>
        <li><a href="{{ route('home') }}" @if(request()->routeIs('home', 'article', 'section', 'politics*', 'football*', 'country', 'movements*')) class="is-here" @endif>News</a></li>
        @if($videosOpen)
            <li>
                <details class="room-menu" name="room-menu">
                    <summary @if(request()->routeIs('videos')) class="is-here" @endif>Watch</summary>
                    <div class="room-panel">
                        <div class="wrap">
                            <div>
                                <p class="room-panel-title">Watch</p>
                                <ul>
                                    <li><a href="{{ route('videos') }}">All videos</a></li>
                                    @foreach($roomMenu['shelves'] as $shelfSlug => $shelfTitle)<li><a href="{{ route('tag', $shelfSlug) }}">{{ $shelfTitle }}</a></li>@endforeach
                                    @if($channel = \App\Support\Rooms::youtubeChannel())<li><a href="{{ $channel }}" rel="noopener" target="_blank">Our YouTube channel</a></li>@endif
                                </ul>
                            </div>
                            @if($podcastOpen)
                                <div>
                                    <p class="room-panel-title">Listen</p>
                                    <ul>
                                        <li><a href="{{ route('podcast') }}">All episodes</a></li>
                                        <li><a href="{{ route('podcast.feed') }}">Podcast feed</a></li>
                                    </ul>
                                </div>
                            @endif
                            @if($roomMenu['video'])
                                <a class="room-feature" href="{{ $roomMenu['video']['url'] }}">
                                    @if($roomMenu['video']['image'])<img src="{{ $roomMenu['video']['image'] }}" width="480" height="270" alt="" loading="lazy" decoding="async">@endif
                                    <span>{{ $roomMenu['video']['title'] }}</span>
                                </a>
                            @endif
                        </div>
                    </div>
                </details>
            </li>
        @endif
        @if($podcastOpen)<li><a class="listen-link" href="{{ route('podcast') }}">Listen</a></li>@endif
        @if($shopOpen)
            <li>
                <details class="room-menu" name="room-menu">
                    <summary @if(request()->routeIs('shop*')) class="is-here" @endif>Shop</summary>
                    <div class="room-panel">
                        <div class="wrap">
                            <div>
                                <p class="room-panel-title">Shop</p>
                                <ul>
                                    <li><a href="{{ route('shop') }}">Everything</a></li>
                                    <li><a href="{{ route('shop.cart') }}">Your cart</a></li>
                                    @foreach($roomMenu['types'] as $typeValue => $typeLabel)<li><a href="{{ route('shop', ['type' => $typeValue]) }}">{{ $typeLabel }}</a></li>@endforeach
                                </ul>
                            </div>
                            @if($roomMenu['product'])
                                <a class="room-feature" href="{{ $roomMenu['product']['url'] }}">
                                    @if($roomMenu['product']['image'])<img src="{{ $roomMenu['product']['image'] }}" width="480" height="270" alt="" loading="lazy" decoding="async">@endif
                                    <span translate="no">{{ $roomMenu['product']['title'] }}</span>
                                </a>
                            @endif
                        </div>
                    </div>
                </details>
            </li>
        @endif
        @if(\App\Support\StoryRoom::open())<li class="room-tales"><a href="{{ route('storytellers') }}" @if(request()->routeIs('storytellers*')) class="is-here" @endif>Storytellers</a></li>@endif
        <li><a href="{{ route('about') }}" @if(request()->routeIs('about')) class="is-here" @endif>About</a></li>
    </ul>
</nav>
@include('partials.youtube-button')
