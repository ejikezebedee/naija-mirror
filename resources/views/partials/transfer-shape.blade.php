{{-- The shape of a transfer status, so that it is never told by colour alone. Expects $status. The word always stands beside it. --}}
<svg class="tm-shape" viewBox="0 0 20 20" width="20" height="20" aria-hidden="true" focusable="false">
@switch($status)
@case('report')<path fill="none" stroke="currentColor" stroke-width="2.4" stroke-linejoin="round" d="M2.5 3.5h15v10h-7.6l-4 3.6v-3.6H2.5z"/>@break
@case('interest')<circle cx="10" cy="10" r="7" fill="none" stroke="currentColor" stroke-width="2.6"/>@break
@case('negotiations')<path fill="currentColor" d="M8.4 2a8 8 0 0 0 0 16zM11.6 2a8 8 0 0 1 0 16z"/>@break
@case('agreement')<circle cx="10" cy="10" r="8.2" fill="currentColor"/>@break
@case('medical')<path fill="currentColor" d="M7.2 2h5.6v5.2H18v5.6h-5.2V18H7.2v-5.2H2V7.2h5.2z"/>@break
@case('deal-sealed')<path fill="currentColor" d="M10 .4 12 2.6 14.8 1.7 15.4 4.6 18.3 5.2 17.4 8 19.6 10 17.4 12 18.3 14.8 15.4 15.4 14.8 18.3 12 17.4 10 19.6 8 17.4 5.2 18.3 4.6 15.4 1.7 14.8 2.6 12 .4 10 2.6 8 1.7 5.2 4.6 4.6 5.2 1.7 8 2.6z"/><path class="tm-tick" d="m6 10.2 2.8 2.8 5.4-5.6" fill="none" stroke="#19e36f" stroke-width="2.4"/>@break
@case('deal-collapsed')<path stroke="currentColor" stroke-width="4" d="m3.6 3.6 12.8 12.8M16.4 3.6 3.6 16.4"/>@break
@endswitch
</svg>
