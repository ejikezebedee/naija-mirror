@extends('layouts.admin')
@section('title', 'Desks')
@section('content')
<div class="admin-heading">
    <div><div class="kicker">Newsroom / Desks</div><h1>Desks</h1>
        <p>A desk covers one or more sections and has its people. Section editors and multimedia producers review and publish only in the sections of their desks, and assign work on those desks.</p></div>
</div>

@if($canEdit)
<details class="panel" @if($desks->isEmpty()) open @endif>
    <summary><strong>New desk</strong></summary>
    <form method="post" action="{{ route('admin.desks.store') }}">
        @csrf
        @include('admin.newsroom.partials.desk-fields', ['desk' => null])
        <button class="primary">Create desk</button>
    </form>
</details>
@endif

@forelse($desks as $desk)
    <section class="panel" aria-labelledby="desk-{{ $desk->id }}">
        <div class="admin-heading">
            <div>
                <h2 id="desk-{{ $desk->id }}">{{ $desk->name }}</h2>
                @if($desk->description)<p>{{ $desk->description }}</p>@endif
                <p class="muted">Sections: {{ $desk->categories->pluck('name')->join(', ') ?: 'none yet' }} ·
                    People: {{ $desk->members->map(fn ($m) => $m->name.($m->pivot->is_lead ? ' (lead)' : ''))->join(', ') ?: 'none yet' }} ·
                    <a href="{{ route('admin.assignments', ['show' => 'all', 'desk' => $desk->id]) }}">{{ $desk->open_assignments }} open {{ $desk->open_assignments === 1 ? 'assignment' : 'assignments' }}</a></p>
            </div>
        </div>
        @if($canEdit)
        <details><summary class="muted">Edit desk</summary>
            <form method="post" action="{{ route('admin.desks.update', $desk) }}">
                @csrf @method('put')
                @include('admin.newsroom.partials.desk-fields', ['desk' => $desk])
                <button>Save desk</button>
            </form>
            <form method="post" action="{{ route('admin.desks.destroy', $desk) }}">
                @csrf @method('delete')
                <button>Remove this desk</button> <span class="muted">Its assignments are kept, without a desk.</span>
            </form>
        </details>
        @endif
    </section>
@empty
    <div class="panel"><p>No desks yet. Create one above, for example "Politics desk" covering Politics and Elections.</p></div>
@endforelse
@endsection
