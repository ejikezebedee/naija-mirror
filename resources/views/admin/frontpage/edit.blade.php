@extends('layouts.admin')
@section('title', 'Front page')
@section('content')
<div class="admin-heading">
    <div><div class="kicker">Newsroom / Front page</div><h1>Front page</h1>
        <p>Choose the lead story, the top stories, the "Nigeria &amp; South East" row and the order of the sections. Anything you leave empty is filled automatically by the rules under "How empty places are filled".
            @if($lastChange) Last changed {{ $lastChange->updated_at?->diffForHumans() }}@if($lastChange->editor) by {{ $lastChange->editor->name }}@endif.@endif</p></div>
    <a href="{{ route('home') }}" target="_blank" rel="noopener">View the front page ↗</a>
</div>

<form method="post" action="{{ route('admin.frontpage.update') }}">
    @csrf @method('put')
    <div class="editor-grid">
        <section class="panel" aria-labelledby="stories-title">
            <h2 id="stories-title">Lead and top stories</h2>
            <p class="muted">Pick one lead. Number up to {{ \App\Services\HomePage::TOP_MAX }} top stories (1 = first): three stand beside the lead, a fourth and fifth in a row of their own; drag rows to reorder. Number up to {{ \App\Services\HomePage::HOME_DESK_SIZE }} stories for the "Nigeria &amp; South East" row under the lead in the same way. Leave a box empty to leave a story out.</p>
            @php($hours = \App\Services\HomePage::choiceHours())
            <p class="muted" data-choice-expiry>Your choices hold for {{ $hours }} hours from when you save this screen (or from the story's publication, if later), then the automatic rules take over, so each morning's new stories reach the top. Saving again renews them.</p>
            @if($leadStory && $leadUntil)
                <p class="{{ $leadUntil->isFuture() ? 'notice' : 'notice notice-strong' }}" data-lead-until>
                    @if($leadUntil->isFuture())
                        <strong>Lead until {{ \App\Services\HomePage::displayTime($leadUntil) }}, then automatic:</strong> "{{ $leadStory->title }}".
                    @else
                        <strong>Lead choice expired {{ \App\Services\HomePage::displayTime($leadUntil) }}; the lead is automatic now.</strong> "{{ $leadStory->title }}" is still chosen below: save to make it lead again for {{ $hours }} hours, or pick Automatic.
                    @endif
                </p>
            @endif
            @if($pinsUntil)
                <p class="muted" data-pins-until>Pinned top stories and "Nigeria &amp; South East" picks: {{ $pinsUntil->isFuture() ? 'pinned until '.\App\Services\HomePage::displayTime($pinsUntil).', then automatic' : 'expired '.\App\Services\HomePage::displayTime($pinsUntil).'; those places are automatic now. Save to renew them' }}.</p>
            @endif
            <details class="placement-rules"><summary>How empty places are filled</summary>
                <ol>
                    <li>Lead: a story marked "Lead story on the homepage" and saved in the last {{ \App\Services\HomePage::choiceHours() }} hours; otherwise an active breaking-news alert connected to a public report; otherwise the newest Nigeria or South-East story of the last {{ \App\Services\HomePage::HOME_DESK_LEAD_HOURS }} hours; otherwise the newest story. In these last two, a story of the last {{ \App\Services\HomePage::HOME_DESK_LEAD_HOURS }} hours with its own photo goes first, so the lead readers see first on a phone has a picture; the story it passes over moves down the page.</li>
                    <li>Nigeria &amp; South East: the newest stories filed in Igbo News or Nigeria, or with the Nigeria, South-East or another Igbo News topic.</li>
                    <li>The three stories beside the lead: the newest, but no two from the same section and not the lead's section. After them, the newest stories from every desk, international included.</li>
                </ol>
            </details>
            @if($recent->isEmpty())
                <p>No published stories yet.</p>
            @else
            <div class="table-scroll"><table data-sortable="top">
                <thead><tr><th scope="col">Lead</th><th scope="col">Top</th><th scope="col">Nigeria row</th><th scope="col">Story</th><th scope="col">Published</th></tr></thead>
                <tbody>
                <tr><td><input type="radio" name="lead_id" value="" id="lead-auto" @checked($lead === null)></td><td></td><td></td><td colspan="2"><label for="lead-auto" class="check">Automatic (see "How empty places are filled")</label></td></tr>
                @php($ordered = $recent->sortBy(fn ($a) => ($i = array_search($a->id, $top, true)) === false ? 100 : $i))
                @foreach($ordered as $story)
                    @php($pos = array_search($story->id, $top, true))
                    <tr draggable="true" data-sort-row>
                        <td><input type="radio" name="lead_id" value="{{ $story->id }}" id="lead-{{ $story->id }}" @checked($lead === $story->id) aria-label="Lead: {{ $story->title }}"></td>
                        <td><input class="pos" type="number" name="top[{{ $story->id }}]" min="0" max="99" value="{{ $pos === false ? '' : $pos + 1 }}" aria-label="Top story position for {{ $story->title }}" data-sort-position></td>
                        @php($deskPos = array_search($story->id, $desk, true))
                        <td><input class="pos" type="number" name="desk[{{ $story->id }}]" min="0" max="99" value="{{ $deskPos === false ? '' : $deskPos + 1 }}" aria-label="Nigeria and South East position for {{ $story->title }}"></td>
                        <td><label for="lead-{{ $story->id }}">{{ $story->title }}</label> <span class="muted">{{ $story->category?->name }}</span></td>
                        <td class="muted">{{ $story->publish_at?->format('j M, H:i') }}</td>
                    </tr>
                @endforeach
                </tbody>
            </table></div>
            @endif
        </section>

        <section class="panel" aria-labelledby="sections-title">
            <h2 id="sections-title">Section blocks</h2>
            <p class="muted">Order of the section boxes below the top stories (1 = first). The running headlines take the newest story of each section shown here. Untick to hide a section from the front page. A section without stories is left out automatically.</p>
            <input type="hidden" name="sections_present" value="1">
            <div class="table-scroll"><table data-sortable="sections">
                <thead><tr><th scope="col">Order</th><th scope="col">Show</th><th scope="col">Section</th></tr></thead>
                <tbody>
                @foreach($sections as $i => $section)
                    <tr draggable="true" data-sort-row>
                        <td><input class="pos" type="number" name="section_order[{{ $section->slug }}]" min="0" max="999" value="{{ $i + 1 }}" aria-label="Position of {{ $section->name }}" data-sort-position data-sort-always></td>
                        <td><input type="checkbox" name="show[]" value="{{ $section->slug }}" @checked(! in_array($section->slug, $hidden, true)) aria-label="Show {{ $section->name }}"></td>
                        <td>{{ $section->name }}</td>
                    </tr>
                @endforeach
                </tbody>
            </table></div>
        </section>
    </div>
    <p><button class="primary">Save front page</button> <span class="muted">Changes appear for readers at once.</span></p>
</form>

<section class="panel" aria-labelledby="now-title">
    <h2 id="now-title">What readers see now</h2>
    <ol class="plain-list">
        @if($preview['lead'])<li><strong>Lead:</strong> {{ $preview['lead']->title }}</li>@endif
        @foreach($preview['homeDesk'] as $story)<li>Nigeria &amp; South East {{ $loop->iteration }}: {{ $story->title }}</li>@endforeach
        @foreach($preview['briefing'] as $story)<li>Latest news {{ $loop->iteration }}: {{ $story->title }}</li>@endforeach
        @foreach($preview['sections'] as $block)<li>Section: {{ $block['category']->name }} ({{ $block['articles']->count() }})</li>@endforeach
    </ol>
</section>
@endsection
