{{-- A person's portrait, or the first letter of the name. Expects $person. --}}
<span class="tale-face" aria-hidden="true">@if($person->portrait?->isPublic())<img src="{{ $person->portrait->url(320) }}" width="116" height="116" alt="" loading="lazy" decoding="async">@else{{ mb_strtoupper(mb_substr($person->name, 0, 1)) }}@endif</span>
