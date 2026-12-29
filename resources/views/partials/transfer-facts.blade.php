{{-- On a football story: how far the transfer is, and the facts of the deal that its sources gave; nothing that was not
     sent. Expects $article and $locked (a story kept for members keeps its facts too). --}}
@php($status = $article->transfer_status)
@php($sign = $article->transferSign())
@php($sealed = $sign === \App\Support\TransferMirror::SEALED)
@php($report = $sign !== null && ! in_array($sign, \App\Support\TransferMirror::FINISHED, true))
@php($facts = $locked ? [] : $article->shownDeal())
@if($sealed || $report || $status !== null || $facts !== [])
@include('partials.transfer-css')
<aside class="tm-deal{{ $sealed ? ' is-sealed' : '' }}" aria-label="The transfer" data-listen-part>
    @if($sealed)
        <p class="tm-stamp" translate="no">@include('partials.transfer-shape', ['status' => 'deal-sealed'])DEAL SEALED!</p>
        <p>{{ \App\Support\TransferMirror::STATUSES['deal-sealed'][1] }}</p>
    @else
        @if($sign !== null)<p class="tm-deal-status">@include('partials.transfer-sign', ['status' => $sign])</p>@endif
        @if($report)<p><strong>This is a report, not a confirmed deal.</strong> {{ $status !== null && $status !== \App\Support\TransferMirror::REPORT ? \App\Support\TransferMirror::STATUSES[$status][1] : '' }}</p>
        @elseif($status !== null)<p>{{ \App\Support\TransferMirror::STATUSES[$status][1] }}</p>@endif
    @endif
    @if($facts !== [])
        <dl>
            @foreach($facts as $fact => $value)
                <div><dt>{{ \App\Support\TransferMirror::DEAL[$fact][0] }}</dt><dd @if(in_array($fact, ['player', 'from', 'to'], true)) translate="no" @endif>{{ $value }}</dd></div>
            @endforeach
        </dl>
    @endif
</aside>
@endif
