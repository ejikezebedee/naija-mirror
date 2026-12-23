{{-- The picture chosen on the newsroom's Membership screen; without one, the About picture; without either, nothing. --}}
@if($memberPhoto = \App\Support\Members::photo())<div class="member-photo">{!! \App\Services\Content\Renderers\MediaImageRenderer::picture($memberPhoto, (string) $memberPhoto->alt, '(min-width: 901px) 520px, 100vw', $lazy ?? false) !!}</div>@endif
