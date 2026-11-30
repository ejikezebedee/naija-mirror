@extends('layouts.admin')
@section('title', 'Sections and tags')
@section('content')
<div class="admin-heading"><div><div class="kicker">Editorial / Taxonomy</div><h1>Sections and tags</h1><p>Sections organise the site navigation; tags build topic pages and related links. Nothing is deleted, so published URLs keep working.</p></div></div>
<div class="editor-grid">
    <div class="panel table-scroll">
        <h2>Sections</h2>
        <table>
            <thead><tr><th scope="col">Section</th><th scope="col">Address</th><th scope="col">Articles</th><th scope="col">Edit</th></tr></thead>
            <tbody>
            @foreach($categories as $c)
                <tr>
                    <td>{{ $c->parent ? $c->parent->name.' / ' : '' }}{{ $c->name }}</td>
                    <td><a href="{{ $c->url() }}">{{ parse_url($c->url(), PHP_URL_PATH) }}</a></td>
                    <td>{{ $c->articles_count }}</td>
                    <td>
                        <details><summary>Edit</summary>
                            <form method="post" action="{{ route('admin.categories.update', $c) }}" class="subform">
                                @csrf @method('PUT')
                                <label>Name<input name="name" required maxlength="80" value="{{ $c->name }}"></label>
                                <label>Description<textarea name="description" required maxlength="500" rows="2">{{ $c->description }}</textarea></label>
                                @unless($c->isPolitics())
                                    <label>Parent<select name="parent_id"><option value="">Top level</option>@foreach($categories->whereNull('parent_id') as $p)@if($p->id !== $c->id)<option value="{{ $p->id }}" @selected($c->parent_id === $p->id)>{{ $p->name }}</option>@endif @endforeach</select></label>
                                @endunless
                                <label>Order<input type="number" name="position" min="0" max="9999" value="{{ $c->position }}"></label>
                                <button>Save</button>
                            </form>
                        </details>
                    </td>
                </tr>
            @endforeach
            </tbody>
        </table>
    </div>
    <div>
        <form class="panel" method="post" action="{{ route('admin.categories.store') }}">
            @csrf
            <h2>New section</h2>
            <label>Name<input name="name" required maxlength="80"></label>
            <label>Address slug (optional, lowercase letters, numbers, hyphens)<input name="slug" maxlength="100" pattern="[a-z0-9-]*"></label>
            <label>Description<textarea name="description" required maxlength="500" rows="2"></textarea></label>
            <label>Parent<select name="parent_id"><option value="">Top level</option>@foreach($categories->whereNull('parent_id') as $p)<option value="{{ $p->id }}">{{ $p->name }}</option>@endforeach</select></label>
            <label>Order<input type="number" name="position" min="0" max="9999" value="0"></label>
            <button>Create section</button>
        </form>
        <form class="panel" method="post" action="{{ route('admin.tags.store') }}">
            @csrf
            <h2>New tag</h2>
            <label>Name<input name="name" required maxlength="80"></label>
            <label>Description (shown on the topic page)<textarea name="description" maxlength="500" rows="2"></textarea></label>
            <button>Create tag</button>
        </form>
    </div>
</div>
<div class="panel table-scroll">
    <h2>Tags</h2>
    <table>
        <thead><tr><th scope="col">Tag</th><th scope="col">Articles</th><th scope="col">Edit</th></tr></thead>
        <tbody>
        @forelse($tags as $tag)
            <tr><td><a href="{{ $tag->url() }}">{{ $tag->name }}</a></td><td>{{ $tag->articles_count }}</td>
                <td><details><summary>Edit</summary><form method="post" action="{{ route('admin.tags.update', $tag) }}" class="subform">@csrf @method('PUT')<label>Name<input name="name" required maxlength="80" value="{{ $tag->name }}"></label><label>Description<textarea name="description" maxlength="500" rows="2">{{ $tag->description }}</textarea></label><button>Save</button></form></details></td></tr>
        @empty
            <tr><td colspan="3">No tags yet.</td></tr>
        @endforelse
        </tbody>
    </table>
</div>
@endsection
