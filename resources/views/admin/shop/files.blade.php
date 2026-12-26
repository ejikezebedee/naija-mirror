@extends('layouts.admin')
@section('title', 'File and versions: '.$product->name)
@section('content')
@php($chunk = (int) config('media.audio_chunk_kb') * 1024)
<div class="admin-heading"><div><div class="kicker"><a href="{{ route('admin.shop') }}">Shop</a> / <a href="{{ route('admin.shop.edit', $product) }}">{{ $product->name }}</a></div><h1>File and versions</h1><p>Only people who paid can download it. A refund closes it by itself.</p></div></div>
@unless(\App\Services\Shop\Files\FileRights::isOn())<div class="notice">“{{ \App\Support\ShopSwitch::Files->label() }}” is switched off on the Shop page. Your limits do not count, and buyers do not see the preview or the licence.</div>@endunless
<div class="panel table-scroll">
    <h2>Versions</h2>
    <table><thead><tr><th scope="col">Version</th><th scope="col">File</th><th scope="col">Added</th><th scope="col">Downloads</th><th scope="col"><span class="sr">What you can do</span></th></tr></thead><tbody>
        @forelse($versions as $v)<tr>
            <td>{{ $v->name() }}@if($v->note)<br><span class="muted preserve">{{ $v->note }}</span>@endif</td><td>{{ $v->file_name }}<br><span class="muted">{{ $v->kind() }}</span></td><td>{{ $v->created_at?->format('j M Y') }}</td><td>{{ $counts[$v->id] ?? 0 }}</td>
            <td>@if($v->file_path === $product->file_path)<strong>On sale now</strong>@else
                <form method="post" action="{{ route('admin.shop.files.use', [$product, $v]) }}">@csrf @method('PUT')<button aria-label="Sell version {{ $v->name() }} again">Sell this one again</button></form>
                <form method="post" action="{{ route('admin.shop.files.destroy', [$product, $v]) }}">@csrf @method('DELETE')<button aria-label="Delete version {{ $v->name() }} for good">Delete for good</button></form>@endif</td>
        </tr>@empty<tr><td colspan="5">No file yet.</td></tr>@endforelse
    </tbody></table>
</div>
<form class="panel" method="post" action="{{ route('admin.shop.files.add', $product) }}" data-once>@csrf
    <h2>Add a new version</h2>
    <p class="muted">It is sold from now on. People who bought an earlier one get it too, unless you chose otherwise when they bought.</p>
    <div data-file-upload data-url="{{ route('admin.shop.file') }}" data-chunk-bytes="{{ $chunk }}" data-max-bytes="{{ \App\Services\Shop\ProductFiles::maxBytes() }}">
        <label>New file<input type="file" accept="{{ collect(\App\Services\Shop\ProductFiles::TYPES)->map(fn ($t) => '.'.$t)->join(',') }}"></label>
        <input type="hidden" name="file_token" value="{{ old('file_token') }}"><progress max="100" value="0" hidden></progress>
        <p data-status role="status" class="muted">{{ old('file_token') ? 'Your file is uploaded.' : 'Up to '.intdiv(\App\Services\Shop\ProductFiles::maxBytes(), 1048576).' MB.' }}</p>@error('file_token')<span class="error">{{ $message }}</span>@enderror
    </div>
    <label>Your name for it (optional), like 2.0<input name="label" maxlength="40" value="{{ old('label') }}"></label>
    <label>What is new (optional; buyers read it)<textarea name="note" rows="3" maxlength="1000">{{ old('note') }}</textarea></label>
    <label class="check"><input type="checkbox" name="tell" value="1" @checked(old('tell'))> Email the buyers who asked to hear of new versions ({{ $asked }} now)</label>
    <button class="primary">Add this version</button>
</form>
<form class="panel" method="post" action="{{ route('admin.shop.files.update', $product) }}" data-once>@csrf @method('PUT')
    <h2>Rules for new buyers</h2>
    <p class="muted">Everything is optional. Buyers read it on the product’s page before they pay. A change never takes anything from people who bought before.</p>
    <div class="field-pair"><label>How often they can download it (empty = no limit)<input type="number" name="most" min="1" max="1000" value="{{ old('most', $rule->most) }}">@error('most')<span class="error">{{ $message }}</span>@enderror</label>
    <label>For how many days after paying (empty = no limit)<input type="number" name="days" min="1" max="3650" value="{{ old('days', $rule->days) }}">@error('days')<span class="error">{{ $message }}</span>@enderror</label></div>
    <input type="hidden" name="updates" value="0"><label class="check"><input type="checkbox" name="updates" value="1" @checked(old('updates', $rule->updates))> Buyers get later versions too</label>
    <label>What buyers may do with it, in your own words (a licence)<textarea name="licence" rows="5" maxlength="5000">{{ old('licence', $rule->licence) }}</textarea></label>
    <div data-file-upload data-url="{{ route('admin.shop.file') }}" data-chunk-bytes="{{ $chunk }}" data-max-bytes="{{ \App\Services\Shop\ProductFiles::MAX_PREVIEW_BYTES }}">
        <label>Preview everyone can open (PDF, JPG or PNG, up to 10 MB)<input type="file" accept=".pdf,.jpg,.png"></label>
        <input type="hidden" name="preview_token" value="{{ old('preview_token') }}"><progress max="100" value="0" hidden></progress>
        <p data-status role="status" class="muted">{{ old('preview_token') ? 'Your preview is uploaded.' : ($rule->preview_name ? 'Now: '.$rule->preview_name : 'For example the first pages of a book. For songs, use the sample on the product’s page.') }}</p>@error('preview_token')<span class="error">{{ $message }}</span>@enderror
    </div>
    @if($rule->preview_path)<label class="check"><input type="checkbox" name="remove_preview" value="1"> Take the preview away</label>@endif
    <button class="primary">Save the rules</button>
</form>
@endsection
