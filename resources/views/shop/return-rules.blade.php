{{-- Only what the owner wrote. Nothing is promised that is not on the rules page of the office. --}}
@php($said = array_filter([
    $rules['days'] ? 'You can send something back within '.$rules['days'].' '.($rules['days'] === 1 ? 'day' : 'days').' after it arrived.' : null,
    $rules['days'] ? 'If something is wrong with it, these days do not count. Tell us whenever you notice it.' : null,
    ['buyer' => 'If you changed your mind, you pay for sending it back.', 'shop' => 'If you changed your mind, we pay for sending it back.'][$rules['pays']] ?? null,
    ['buyer' => 'If something is wrong with it, you pay for sending it back.', 'shop' => 'If something is wrong with it, we pay for sending it back.'][$rules['pays_fault']] ?? null,
]))
@if($said)<ul class="return-rules">@foreach($said as $line)<li>{{ $line }}</li>@endforeach</ul>@endif
