@extends('layouts.admin')
@section('title', 'Editorial calendar')
@section('content')
<div class="admin-heading">
    <div><div class="kicker">Editorial / Planning</div><h1>{{ $month->format('F Y') }}</h1><p>Planned, scheduled and published work by publication time (UTC). Embargo dates and assignment deadlines are marked.</p></div>
    <nav class="actions" aria-label="Month"><a href="{{ route('admin.calendar', ['month' => $previous]) }}">← Previous</a> · <a href="{{ route('admin.calendar') }}">This month</a> · <a href="{{ route('admin.calendar', ['month' => $next]) }}">Next →</a></nav>
</div>
<div class="table-scroll panel">
<table class="calendar">
    <caption class="sr">Editorial calendar for {{ $month->format('F Y') }}</caption>
    <thead><tr>@foreach(['Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun'] as $d)<th scope="col">{{ $d }}</th>@endforeach</tr></thead>
    <tbody>
    @foreach($weeks as $days)
        <tr>
            @foreach($days as $day)
                <td class="{{ $day->month !== $month->month ? 'outside' : '' }} {{ $day->isToday() ? 'today' : '' }}">
                    <span class="day-number">{{ $day->day }}</span>
                    @foreach($byDay[$day->toDateString()] ?? [] as $a)
                        <a class="cal-item status-{{ $a->status->value }}" href="{{ route('admin.edit', $a) }}">
                            {{ $a->publish_at?->format('H:i') }} {{ \Illuminate\Support\Str::limit($a->title, 48) }}
                            <span class="sr">({{ $a->status->label() }})</span>
                            @if($a->embargo_until)<span class="pill pill-embargo">Embargo {{ $a->embargo_until->format('d M H:i') }}</span>@endif
                        </a>
                    @endforeach
                    @foreach($deadlinesByDay[$day->toDateString()] ?? [] as $job)
                        <a class="cal-item cal-deadline" href="{{ route('admin.assignments', ['show' => 'all', 'open' => $job->id]) }}#assignment-{{ $job->id }}">
                            <span class="pill">Due {{ $job->due_at->format('H:i') }}</span> {{ \Illuminate\Support\Str::limit($job->title, 40) }}@if($job->assignee) · {{ $job->assignee->name }}@endif
                        </a>
                    @endforeach
                </td>
            @endforeach
        </tr>
    @endforeach
    </tbody>
</table>
</div>
<p class="muted">Key: draft, in review, scheduled and published items are shown with their status in text for screen readers; colours are an aid only.</p>
@endsection
