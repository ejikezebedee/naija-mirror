@extends('layouts.public')
@section('title', 'Legislation | Political database | '.config('app.name'))
@section('description', 'Bills and laws with their stage in the process and an official source for each.')
@section('canonical', route('politics.data.legislation'))
@section('robots', \App\Support\Robots::for($bills->total() > 0))
@push('head')<link rel="stylesheet" href="{{ asset('assets/politics.css') }}">@endpush
@section('content')
<article class="pol-page">
    <nav class="crumb" aria-label="Breadcrumb"><a href="{{ route('politics.data') }}">Political database</a> &rsaquo; <span>Legislation</span></nav>
    <header class="section-hero">
        <p class="kicker">Reference</p>
        <h1>Legislation</h1>
    </header>

    @if($filterErrors->any())
        <div role="alert" class="error"><ul>@foreach($filterErrors->all() as $message)<li>{{ $message }}</li>@endforeach</ul><p>The filter was ignored, so all legislation is shown.</p></div>
    @endif

    <form class="filter pol-filter" method="get" action="{{ route('politics.data.legislation') }}">
        <label>Country
            <select name="country">
                <option value="">All countries</option>
                @foreach($countries as $country)<option value="{{ $country->slug }}" @selected(($filters['country'] ?? null) === $country->slug)>{{ $country->name }}</option>@endforeach
            </select>
        </label>
        <label>Stage
            <select name="stage">
                <option value="">All stages</option>
                @foreach(\App\Models\Legislation::STAGES as $key => $label)<option value="{{ $key }}" @selected(($filters['stage'] ?? null) === $key)>{{ $label }}</option>@endforeach
            </select>
        </label>
        <button>Filter</button>
    </form>

    <div class="table-scroll">
        <table class="pol-table">
            <caption>Verified legislation{{ $bills->total() ? ', '.number_format($bills->total()).' found' : '' }}</caption>
            <thead><tr><th scope="col">Title</th><th scope="col">Country</th><th scope="col">Bill number</th><th scope="col">Current stage</th></tr></thead>
            <tbody>
                @forelse($bills as $bill)
                    <tr>
                        <th scope="row"><a href="{{ $bill->url() }}">{{ $bill->title }}</a></th>
                        <td>{{ $bill->country->name }}</td>
                        <td>{{ $bill->bill_number ?: 'Not stated' }}</td>
                        <td>{{ $bill->stageLabel() }}</td>
                    </tr>
                @empty
                    <tr><td colspan="4">No legislation matches.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
    {{ $bills->links() }}
</article>
@endsection
