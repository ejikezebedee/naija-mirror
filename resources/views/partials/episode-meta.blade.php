{{-- "Season 2 · Episode 5" when the newsroom numbered the episode; otherwise "Podcast". --}}
@php($parts = array_filter([$episode->season_number ? 'Season '.$episode->season_number : null, $episode->episode_number ? 'Episode '.$episode->episode_number : null]))
<p class="kicker episode-number">{{ $parts !== [] ? implode(' · ', $parts) : 'Podcast' }}</p>
