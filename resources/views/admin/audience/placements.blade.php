@extends('layouts.admin')
@section('title', 'Ad placements')
@section('content')
<div class="admin-heading"><div><div class="kicker">Audience / Advertising</div><h1>Ad placements</h1><p>First-party placements only: an approved image, a sponsor name and a link, labelled “Advertisement”. No third-party ad code or tracking is loaded. Ad networks need separate owner approval and a consent review.</p></div></div>
@foreach($placements as $key => $p)
    <form class="panel" method="post" action="{{ route('admin.placements.update', $key) }}">
        @csrf @method('PUT')
        <h2>{{ $p->label }}</h2>
        <input type="hidden" name="enabled" value="0">
        <label class="check"><input type="checkbox" name="enabled" value="1" @checked($p->enabled)> Enabled</label>
        <label>Image<select name="media_id"><option value="">None</option>@foreach($media as $m)<option value="{{ $m->id }}" @selected($p->media_id === $m->id)>#{{ $m->id }} · {{ \Illuminate\Support\Str::limit($m->alt, 60) }}</option>@endforeach</select></label>
        <label>Sponsor (shown to readers)<input name="sponsor" maxlength="160" value="{{ $p->sponsor }}"></label>
        <label>Destination (https)<input type="url" name="link_url" maxlength="2048" value="{{ $p->link_url }}"></label>
        <button>Save placement</button>
    </form>
@endforeach
@endsection
