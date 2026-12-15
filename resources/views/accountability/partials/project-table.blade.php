{{--
    The public project tracker table (audit brief 2026-12-13, item 12). Required: $projects (live PublicProject records
    with latestUpdate and figure loaded), $caption. One row per project; the project name is the row header, so a
    screen reader announces it with every cell. Amounts appear only with the document that states them.
--}}
@php($A = \App\Support\Accountability::class)
<p class="muted acc-scroll-hint">The table scrolls sideways to show every column.</p>
<div class="table-scroll" role="region" aria-label="{{ $caption }}" tabindex="0"><table class="acc-table">
    <caption>{{ $caption }}</caption>
    <thead><tr>
        <th scope="col">Project</th>
        <th scope="col">Responsible office</th>
        <th scope="col">Promise</th>
        <th scope="col">Amount</th>
        <th scope="col">Status</th>
        <th scope="col">Latest documented update</th>
        <th scope="col">Source</th>
    </tr></thead>
    <tbody>
    @foreach($projects as $p)
        <tr>
            <th scope="row"><a href="{{ $p->url() }}">{{ $p->title }}</a><br><span class="muted">{{ $A::SECTORS[$p->sector] ?? $p->sector }} · {{ $A::STATES[$p->state] ?? $p->state }}@if($p->lga), {{ $p->lga }}@endif</span></th>
            <td>{{ $p->agency ?: 'Not recorded' }}@if($official = $p->liveFigure())<br><span class="muted">{{ $official->name }}</span>@endif</td>
            <td>@if($p->promise_text){{ \Illuminate\Support\Str::limit($p->promise_text, 140) }}@else<span class="muted">No documented promise recorded</span>@endif
                @if($p->announced_on)<br><span class="muted">Announced {{ $p->announced_on->format('j M Y') }}</span>@endif</td>
            <td>@if(! $p->amountsVerified())<span class="muted">Not verified</span>
                @elseif($p->budget_ngn === null && $p->released_ngn === null && $p->spent_ngn === null)<span class="muted">No figure in the document</span>
                @else
                    @if($p->budget_ngn !== null)<div>Budget {{ $A::naira($p->budget_ngn) }}</div>@endif
                    @if($p->released_ngn !== null)<div class="muted">Released {{ $A::naira($p->released_ngn) }}</div>@endif
                    @if($p->spent_ngn !== null)<div class="muted">Spent {{ $A::naira($p->spent_ngn) }}@if($pct = $A::percent($p->spent_ngn, $p->budget_ngn)) ({{ $pct }}%)@endif</div>@endif
                @endif</td>
            <td><span class="acc-status acc-{{ $p->project_status }}">{{ $p->statusLabel() }}</span>@if($p->isOverdue())<br><span class="acc-late">Past promised date</span>@endif</td>
            <td>@if($p->latestUpdate)<time datetime="{{ $p->latestUpdate->happened_on->toDateString() }}">{{ $p->latestUpdate->happened_on->format('j M Y') }}</time><br>{{ \Illuminate\Support\Str::limit($p->latestUpdate->title, 90) }}
                @else<span class="muted">None yet</span>@endif</td>
            <td>@if(\App\Services\Newsroom\StaffPageText::mayLink($p->official_url))<a href="{{ $p->official_url }}" rel="noopener noreferrer external">Official record<span class="sr"> for {{ $p->title }}</span></a>@else<a href="{{ $p->url() }}#pol-provenance-title">Sources<span class="sr"> for {{ $p->title }}</span></a>@endif</td>
        </tr>
    @endforeach
    </tbody>
</table></div>
