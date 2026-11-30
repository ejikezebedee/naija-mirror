@extends('layouts.admin')
@section('title', 'Reader enquiries')
@section('content')
<div class="admin-heading"><div><div class="kicker">Audience / Enquiries</div><h1>Reader enquiries</h1><p>Messages from the public contact form. Nothing is emailed: messages stay here. Closed enquiries are deleted 12 months after closing, spam after 30 days.</p></div></div>
<nav class="filter" aria-label="Enquiry status">
    @foreach(['open' => 'Open', 'new' => 'New', 'in_progress' => 'In progress', 'closed' => 'Closed', 'spam' => 'Spam'] as $key => $label)
        <a href="{{ route('admin.enquiries', array_filter(['status' => $key, 'category' => $category])) }}" @if($status === $key) aria-current="page" @endif>{{ $label }}</a>
    @endforeach
</nav>
<nav class="filter" aria-label="Enquiry category">
    <a href="{{ route('admin.enquiries', ['status' => $status]) }}" @if(! $category) aria-current="page" @endif>All subjects</a>
    @foreach(\App\Models\Enquiry::CATEGORIES as $key => $label)
        <a href="{{ route('admin.enquiries', ['status' => $status, 'category' => $key]) }}" @if($category === $key) aria-current="page" @endif>{{ $label }}@if($openCounts[$key] ?? 0) ({{ $openCounts[$key] }} open)@endif</a>
    @endforeach
</nav>
<div class="panel table-scroll">
    <table>
        <thead><tr><th scope="col">Received (UTC)</th><th scope="col">Reference</th><th scope="col">Subject area</th><th scope="col">Subject</th><th scope="col">Status</th><th scope="col">Handled by</th></tr></thead>
        <tbody>
        @forelse($enquiries as $enquiry)
            <tr>
                <td>{{ $enquiry->created_at->format('Y-m-d H:i') }}</td>
                <td><a href="{{ route('admin.enquiries.show', $enquiry) }}">{{ $enquiry->reference }}</a></td>
                <td>{{ $enquiry->categoryLabel() }}</td>
                <td>{{ \Illuminate\Support\Str::limit($enquiry->subject, 90) }}</td>
                <td>{{ $enquiry->statusLabel() }}</td>
                <td>{{ $enquiry->handler?->name ?? '—' }}</td>
            </tr>
        @empty
            <tr><td colspan="6">No enquiries in this view.</td></tr>
        @endforelse
        </tbody>
    </table>
</div>
{{ $enquiries->links() }}
@endsection
