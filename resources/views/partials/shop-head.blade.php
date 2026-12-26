{{-- The shop's own style and script, on the pages of the shop only. --}}
@push('head')
<link rel="stylesheet" href="{{ asset('assets/shop.css') }}?v={{ $assetVersion }}">
<script src="{{ asset('assets/shop.js') }}?v={{ $assetVersion }}" defer></script>
@endpush
