{{-- How far a transfer is: a shape, a colour and always the word (App\Support\TransferMirror::SIGNS). Expects $status, from Article::transferSign(); nothing is printed for null. --}}
@if(isset(\App\Support\TransferMirror::SIGNS[$status ?? '']))
@include('partials.transfer-css')
<span class="tm-sign tm-sign-{{ $status }}">@include('partials.transfer-shape') {{ \App\Support\TransferMirror::SIGNS[$status][0] }}</span>
@endif
