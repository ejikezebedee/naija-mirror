@extends('layouts.admin')
@section('title', $name)
@section('content')
{{-- After a refused save the boxes keep what was typed; after a refused publishing the draft is saved already. --}}
@php($now = $errors->any() && ! $errors->has('content') && old('do') !== null ? old() : $content)
@php($blocks = array_values(array_filter((array) ($now['blocks'] ?? []), 'is_array')))
@php($isPage = str_starts_with($spot, 'page-'))
<div class="admin-heading"><div><div class="kicker">@can('shop.manage')<a href="{{ route('admin.shop') }}">Shop</a>@else Shop @endcan / <a href="{{ route('admin.shop.content') }}">Texts and pages</a></div><h1>{{ $name }}</h1>
    <p>{{ $live ? 'Buyers see your version of '.$live->published_at->format('j F Y, H:i').' UTC.' : 'Buyers see nothing of this yet.' }} {{ $draft ? 'This is your draft. It is not published.' : '' }}</p></div>
    @if($isPage && $live)<a href="{{ route('shop.page', substr($spot, 5)) }}">See it in the shop</a>@endif</div>
<form class="panel" method="post" action="{{ route('admin.shop.content.save', $spot) }}" enctype="multipart/form-data">@csrf @method('PUT')
    <input type="hidden" name="edits" value="{{ $draft->edits ?? 0 }}">
    {{-- The first button is the one Enter presses. --}}
    <button name="do" value="save" class="sr" tabindex="-1" aria-hidden="true">Save</button>
@if($spot === 'bar')
    <label>Text<input name="text" maxlength="160" value="{{ $now['text'] ?? '' }}"></label>
    <label>Leads to<select name="to"><option value="">Nowhere</option>@foreach($places as $place => $label)<option value="{{ $place }}" @selected(($now['to'] ?? '') === $place)>{{ $label }}</option>@endforeach</select></label>
    <div class="field-pair"><label>From (UTC, optional)<input type="datetime-local" name="from" value="{{ $now['from'] ?? '' }}"></label><label>Until (UTC, optional)<input type="datetime-local" name="until" value="{{ $now['until'] ?? '' }}"></label></div>
@else
    @if($isPage)
    <label>Title<input name="title" required maxlength="120" value="{{ $now['title'] ?? '' }}"></label>
    <label>One short line about it (optional, also shown by Google)<input name="summary" maxlength="200" value="{{ $now['summary'] ?? '' }}"></label>
    <label class="check"><input type="checkbox" name="listed" value="1" @checked($now['listed'] ?? false)> Show a link to this page in the shop</label>
    @endif
    @foreach($blocks as $i => $b)
    @php($kind = $b['kind'] ?? 'text')
    @php($f = "blocks[$i]")
    <fieldset class="block" id="block-{{ $i + 1 }}"><legend>{{ $i + 1 }}. {{ \App\Services\Shop\Contents::KINDS[$kind] ?? '' }}</legend>
        <input type="hidden" name="{{ $f }}[kind]" value="{{ $kind }}">
        @if($kind === 'picture')
            @if(isset($b['media']) && ($picture = \App\Models\Media::query()->find((int) $b['media'])))<input type="hidden" name="{{ $f }}[media]" value="{{ $picture->id }}">@if($picture->isPublic())<img src="{{ $picture->url(480) }}" width="160" alt="The picture now">@else<p class="notice">This picture waits for approval in the media library.</p>@endif @endif
            <label>Picture (JPEG, PNG or WebP)<input type="file" name="{{ $f }}[file]" accept="image/jpeg,image/png,image/webp" data-shrink></label>
            <label>What the picture shows, for people who cannot see it<input name="{{ $f }}[alt]" maxlength="200" value="{{ $b['alt'] ?? '' }}"></label>
            <label>Words under it (optional)<input name="{{ $f }}[text]" maxlength="5000" value="{{ $b['text'] ?? '' }}"></label>
        @else
            <label>{{ $kind === 'question' ? 'Question' : ($kind === 'banner' ? 'Title' : 'Heading (optional)') }}<input name="{{ $f }}[heading]" maxlength="120" value="{{ $b['heading'] ?? '' }}"></label>
            @if(in_array($kind, ['text', 'banner', 'question'], true))<label>{{ $kind === 'question' ? 'Answer' : 'Text' }}<textarea name="{{ $f }}[text]" rows="4" maxlength="5000">{{ $b['text'] ?? '' }}</textarea></label>@endif
            @if($kind === 'banner')<div class="field-pair"><label>Button leads to<select name="{{ $f }}[to]"><option value="">No button</option>@foreach($places as $place => $label)<option value="{{ $place }}" @selected(($b['to'] ?? '') === $place)>{{ $label }}</option>@endforeach</select></label>
                <label>Words on the button (empty: “Have a look”)<input name="{{ $f }}[label]" maxlength="40" value="{{ $b['label'] ?? '' }}"></label></div>@endif
            @if($kind === 'products')<details open><summary>Products (up to {{ \App\Services\Shop\Contents::MOST_PRODUCTS }})</summary><div class="checks">@foreach($products as $p)<label class="check"><input type="checkbox" name="{{ $f }}[products][]" value="{{ $p->id }}" @checked(in_array($p->id, array_map('intval', (array) ($b['products'] ?? [])), true))> {{ $p->name }}{{ $p->published ? '' : ' (hidden now)' }}</label>@endforeach</div></details>@endif
            @if($kind === 'collection')<label>Collection<select name="{{ $f }}[collection]"><option value="">Choose one</option>@foreach($collections as $id => $label)<option value="{{ $id }}" @selected((int) ($b['collection'] ?? 0) === $id)>{{ $label }}</option>@endforeach</select></label>@endif
        @endif
        <details @if(isset($b['from']) || isset($b['until'])) open @endif><summary>Only on certain days</summary><div class="field-pair"><label>From (UTC)<input type="datetime-local" name="{{ $f }}[from]" value="{{ $b['from'] ?? '' }}"></label><label>Until (UTC)<input type="datetime-local" name="{{ $f }}[until]" value="{{ $b['until'] ?? '' }}"></label></div></details>
        <p>@if($i > 0)<button name="do" value="up:{{ $i }}" aria-label="Move block {{ $i + 1 }} up">Up</button> @endif @if($i < count($blocks) - 1)<button name="do" value="down:{{ $i }}" aria-label="Move block {{ $i + 1 }} down">Down</button> @endif<button name="do" value="remove:{{ $i }}" aria-label="Take block {{ $i + 1 }} away">Take away</button></p>
    </fieldset>
    @endforeach
    <p>Add: @foreach(\App\Services\Shop\Contents::KINDS as $kind => $label)<button name="do" value="add:{{ $kind }}">{{ $label }}</button> @endforeach</p>
@endif
    <p><button name="do" value="save">Save the draft</button> <button name="do" value="look">Save and look at it</button> <button name="do" value="publish" class="primary">Save and publish</button></p>
</form>
@if($draft && ($live || $isPage))<form class="panel" method="post" action="{{ route('admin.shop.content.drop', $spot) }}">@csrf @method('DELETE')<p>{{ $live || $versions->isNotEmpty() ? 'Throw this draft away. What buyers see stays.' : 'Throw this draft away. The page was never published, so nothing of it is left.' }}</p><button>Throw the draft away</button></form>@endif
@if($live)<form class="panel" method="post" action="{{ route('admin.shop.content.down', $spot) }}">@csrf<p>Take it out of the shop. It stays below under “Earlier versions”.</p><button>Take it away from buyers</button></form>@endif
@if($versions->isNotEmpty())
<section class="panel table-scroll" aria-labelledby="versions"><h2 id="versions">Earlier versions</h2>
    <table><thead><tr><th scope="col">Published</th><th scope="col">By</th><th scope="col">Begins with</th><th scope="col"><span class="sr">Use it</span></th></tr></thead><tbody>
        @foreach($versions as $v)<tr><td>{{ $v->published_at->format('j M Y, H:i') }} UTC</td><td>{{ $v->user?->name ?? 'Somebody who left' }}</td>
            <td>{{ \Illuminate\Support\Str::limit((string) ($v->content['text'] ?? $v->content['title'] ?? $v->content['blocks'][0]['heading'] ?? $v->content['blocks'][0]['text'] ?? ''), 80) }}</td>
            <td>@if($v->ended_at === null)On show now @else<form method="post" action="{{ route('admin.shop.content.again', [$spot, $v]) }}">@csrf<button>Use this one again</button></form>@endif</td></tr>@endforeach
    </tbody></table>
</section>
@endif
@endsection
