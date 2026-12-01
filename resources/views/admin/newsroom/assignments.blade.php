@extends('layouts.admin')
@section('title', 'Assignments')
@section('content')
@php($types = \App\Models\Assignment::TYPES)
@php($statuses = \App\Models\Assignment::STATUSES)
@php($priorities = \App\Models\Assignment::PRIORITIES)
<div class="admin-heading">
    <div><div class="kicker">Newsroom / Assignments</div><h1>Assignments</h1>
        <p>Who is working on what, and by when. Deadlines are UTC.@if($counts['overdue']) <strong class="trend-down">{{ $counts['overdue'] }} overdue.</strong>@endif</p></div>
</div>

<nav class="filter panel" aria-label="Show">
    @foreach(['mine' => 'Mine ('.$counts['mine'].')', 'all' => 'All open', 'overdue' => 'Overdue', 'done' => 'Done and cancelled'] as $key => $label)
        <a href="{{ route('admin.assignments', array_filter(['show' => $key, 'desk' => $deskFilter])) }}" @if($show === $key) aria-current="page" class="pill" @endif>{{ $label }}</a>
    @endforeach
    @if($desks->isNotEmpty())
        <form method="get" class="filter">
            <input type="hidden" name="show" value="{{ $show }}">
            <label>Desk<select name="desk"><option value="">All desks</option>@foreach($desks as $d)<option value="{{ $d->id }}" @selected((int) $deskFilter === $d->id)>{{ $d->name }}</option>@endforeach</select></label>
            <button>Show</button>
        </form>
    @endif
</nav>

@if($canCreate)
<details class="panel" @if($errors->any() && old('_form') === 'new') open @endif>
    <summary><strong>New assignment</strong></summary>
    <form method="post" action="{{ route('admin.assignments.store') }}" class="assignment-form">
        @csrf
        <input type="hidden" name="_form" value="new">
        @include('admin.newsroom.partials.assignment-fields', ['a' => null])
        <button class="primary">Create and notify</button>
    </form>
</details>
@endif

@if($assignments->isEmpty())
    <div class="panel"><p>{{ $show === 'mine' ? 'Nothing is assigned to you right now.' : 'No assignments here.' }}</p></div>
@else
<div class="table-scroll panel">
<table>
    <thead><tr><th scope="col">Assignment</th><th scope="col">Type</th><th scope="col">Who</th><th scope="col">Desk</th><th scope="col">Deadline</th><th scope="col">Status</th></tr></thead>
    <tbody>
    @foreach($assignments as $a)
        <tr id="assignment-{{ $a->id }}">
            <td>
                <details @if((int) $openId === $a->id) open @endif>
                    <summary><strong>{{ $a->title }}</strong>@if(in_array($a->priority, ['high', 'urgent'], true)) <span class="pill">{{ $priorities[$a->priority] }}</span>@endif</summary>
                    @if($a->brief)<p class="preserve">{{ $a->brief }}</p>@endif
                    @if($a->article)<p>Story: <a href="{{ route('admin.edit', $a->article) }}">{{ $a->article->title }}</a></p>@endif
                    @if($a->outcome)<p class="muted">Outcome: <span class="preserve">{{ $a->outcome }}</span></p>@endif
                    <p class="muted">Given by {{ $a->assigner?->name ?? '—' }} on {{ $a->created_at->format('j M Y') }}@if($a->completed_at) · closed {{ $a->completed_at->format('j M Y') }}@endif</p>

                    @php($mine = (int) $a->assignee_id === (int) auth()->id())
                    @php($manages = $managedDesks->contains('id', $a->desk_id) || auth()->user()->canAccess('newsroom.manage'))
                    @if($mine || $manages)
                    <form method="post" action="{{ route('admin.assignments.status', $a) }}" class="filter">
                        @csrf
                        <label>Status<select name="status">
                            @foreach($statuses as $value => $label)
                                @if($manages || ! in_array($value, ['cancelled', 'open'], true) || $a->status === $value)<option value="{{ $value }}" @selected($a->status === $value)>{{ $label }}</option>@endif
                            @endforeach
                        </select></label>
                        <label>Linked story ID<input type="number" name="article_id" min="1" value="{{ $a->article_id }}" inputmode="numeric"></label>
                        <label>Outcome / notes<textarea name="outcome" rows="2" maxlength="2000">{{ $a->outcome }}</textarea></label>
                        <button>Update</button>
                    </form>
                    @endif
                    @if($manages)
                    <details><summary class="muted">Edit assignment</summary>
                        <form method="post" action="{{ route('admin.assignments.update', $a) }}" class="assignment-form">
                            @csrf @method('put')
                            @include('admin.newsroom.partials.assignment-fields', ['a' => $a])
                            <button>Save changes</button>
                        </form>
                    </details>
                    @endif
                </details>
            </td>
            <td>{{ $types[$a->type] ?? $a->type }}</td>
            <td>{{ $a->assignee?->name ?? 'Unassigned' }}</td>
            <td>{{ $a->desk?->name ?? '—' }}</td>
            <td>@if($a->due_at)<span class="{{ $a->isOverdue() ? 'trend-down' : '' }}">{{ $a->due_at->format('D j M, H:i') }}</span>@if($a->isOverdue()) <span class="pill">Overdue</span>@endif @else — @endif</td>
            <td>{{ $statuses[$a->status] ?? $a->status }}</td>
        </tr>
    @endforeach
    </tbody>
</table>
</div>
{{ $assignments->links() }}
@endif
@endsection
