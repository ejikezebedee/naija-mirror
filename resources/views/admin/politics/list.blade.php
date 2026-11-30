@extends('layouts.admin')
@section('title', $def['plural'].' | Political database')
@push('head')<link rel="stylesheet" href="{{ asset('assets/politics.css') }}">@endpush
@section('content')
<div class="admin-heading">
    <div><div class="kicker"><a href="{{ route('admin.politics.index') }}">Political database</a></div><h1>{{ $def['plural'] }}</h1></div>
    @can('politics.manage')<a class="primary" href="{{ route('admin.politics.entity.create', $type) }}">+ New {{ strtolower($def['label']) }}</a>@endcan
</div>

@if($def['editorial'])
    <form class="filter" method="get">
        <label>Status
            <select name="status">
                <option value="">All statuses</option>
                @foreach($def['model']::STATUSES as $s)<option value="{{ $s }}" @selected($status === $s)>{{ ucfirst($s) }}</option>@endforeach
            </select>
        </label>
        <button>Filter</button>
    </form>
@endif

<div class="panel table-scroll">
    <table>
        <caption class="sr">{{ $def['plural'] }}</caption>
        <thead><tr><th scope="col">{{ $def['title'] === 'title' ? 'Title' : 'Name' }}</th>@if($def['editorial'])<th scope="col">Status</th><th scope="col">Verification</th>@endif<th scope="col">Updated (UTC)</th><th scope="col">Action</th></tr></thead>
        <tbody>
            @forelse($records as $record)
                <tr>
                    <th scope="row">{{ $record->{$def['title']} }}</th>
                    @if($def['editorial'])
                        <td><span class="pill">{{ ucfirst($record->status) }}</span></td>
                        <td>{{ $record->verified_at ? 'Verified '.$record->verified_at->format('Y-m-d') : 'Not verified' }}</td>
                    @endif
                    <td>{{ $record->updated_at->format('Y-m-d H:i') }}</td>
                    <td><a href="{{ route('admin.politics.entity.edit', [$type, $record->id]) }}">Open</a></td>
                </tr>
            @empty
                <tr><td colspan="5">Nothing here yet.</td></tr>
            @endforelse
        </tbody>
    </table>
</div>
{{ $records->links() }}
@endsection
