@extends('layouts.admin')
@section('title', ($record ? 'Edit ' : 'New ').strtolower($def['label']).' | Political database')
@push('head')<link rel="stylesheet" href="{{ asset('assets/politics.css') }}">@endpush
@section('content')
@php($canManage = auth()->user()->canAccess('politics.manage'))
<div class="admin-heading">
    <div>
        <div class="kicker"><a href="{{ route('admin.politics.entity.index', $type) }}">{{ $def['plural'] }}</a></div>
        <h1>{{ $record ? $record->{$def['title']} : 'New '.strtolower($def['label']) }}</h1>
    </div>
    @if($record && $def['editorial'] && $record->isLive())<a href="{{ $record->url() }}">View public page</a>@endif
</div>

<div class="editor-grid">
    <div>
        @if($canManage)
            <form class="panel" method="post" action="{{ $record ? route('admin.politics.entity.update', [$type, $record->id]) : route('admin.politics.entity.store', $type) }}">
                @csrf
                @if($record)@method('PUT')@endif
                <h2>Details</h2>
                @unless($record)<p class="muted">New records start as drafts. Add an official source after saving.</p>@endunless
                <div class="pol-form-grid">
                    @foreach($def['fields'] as $field)@include('admin.politics.partials.field', ['field' => $field, 'record' => $record])@endforeach
                </div>
                @if($record && $def['editorial'] && $record->verified_at)<p class="muted">Saving a change clears the verification: the record must be verified again.</p>@endif
                <button class="primary">Save</button>
            </form>
        @else
            <section class="panel" aria-labelledby="pol-readonly"><h2 id="pol-readonly">Details (read only)</h2>
                <dl>@foreach($def['fields'] as $field)<dt>{{ $field['label'] }}</dt><dd class="preserve">{{ $record->{$field['name']} ?: '—' }}</dd>@endforeach</dl>
            </section>
        @endif

        @if($record && $type === 'legislation')
            <section class="panel" aria-labelledby="pol-events">
                <h2 id="pol-events">Stage timeline</h2>
                <div class="table-scroll"><table>
                    <caption class="sr">Recorded stages</caption>
                    <thead><tr><th scope="col">Date</th><th scope="col">Stage</th><th scope="col">Source</th></tr></thead>
                    <tbody>
                        @forelse($events as $event)
                            <tr><th scope="row">{{ $event->occurred_on->format('Y-m-d') }}</th><td>{{ $event->stageLabel() }}</td><td>{{ $event->source_name }}</td></tr>
                        @empty
                            <tr><td colspan="3">No stages recorded.</td></tr>
                        @endforelse
                    </tbody>
                </table></div>
                @if($canManage)
                    <form method="post" action="{{ route('admin.politics.events.store', $record->id) }}">
                        @csrf
                        <h3>Add a stage</h3>
                        <div class="pol-form-grid">
                            <label>Stage<select name="stage">@foreach(\App\Models\Legislation::STAGES as $key => $label)<option value="{{ $key }}" @selected(old('stage') === $key)>{{ $label }}</option>@endforeach</select></label>
                            <label>Date<input type="date" name="occurred_on" value="{{ old('occurred_on') }}" required></label>
                            <label>Source name<input name="source_name" value="{{ old('source_name') }}" maxlength="200" required></label>
                            <label>Source link<input type="url" name="source_url" value="{{ old('source_url') }}" maxlength="2048"></label>
                            <label class="pol-wide">What happened<textarea name="description" rows="3" maxlength="2000">{{ old('description') }}</textarea></label>
                        </div>
                        <button class="primary">Add stage</button>
                        <p class="muted">Adding a stage clears verification.</p>
                    </form>
                @endif
            </section>
        @endif

        @if($record && in_array($type, \App\Http\Controllers\Admin\Politics\Entities::ACCOUNTABILITY, true))
            <section class="panel" aria-labelledby="acc-updates">
                <h2 id="acc-updates">Updates</h2>
                <p class="muted">Dated developments with their source: site visits, fund releases, official statements, completion. Readers see them as a timeline.</p>
                <div class="table-scroll"><table>
                    <caption class="sr">Updates</caption>
                    <thead><tr><th scope="col">Date</th><th scope="col">What happened</th><th scope="col">Source</th><th scope="col">Added by</th>@if($canManage)<th scope="col"><span class="sr">Remove</span></th>@endif</tr></thead>
                    <tbody>
                        @forelse($updates as $update)
                            <tr><th scope="row">{{ $update->happened_on->format('Y-m-d') }}</th><td><strong>{{ $update->title }}</strong>@if($update->note)<br><span class="preserve">{{ $update->note }}</span>@endif</td>
                                <td>@if($update->source_url)<a href="{{ $update->source_url }}" rel="noopener" target="_blank">source</a>@else — @endif</td><td>{{ $update->author?->name ?? '—' }}</td>
                                @if($canManage)<td><form method="post" action="{{ route('admin.politics.entity.updates.destroy', [$type, $record->id, $update->id]) }}">@csrf @method('delete')<button>Remove</button></form></td>@endif</tr>
                        @empty
                            <tr><td colspan="5">No updates yet.</td></tr>
                        @endforelse
                    </tbody>
                </table></div>
                @if($canManage)
                    <form method="post" action="{{ route('admin.politics.entity.updates.store', [$type, $record->id]) }}">
                        @csrf
                        <h3>Add an update</h3>
                        <div class="pol-form-grid">
                            <label>Date<input type="date" name="happened_on" value="{{ old('happened_on') }}" max="{{ now()->toDateString() }}" required></label>
                            <label>What happened (one line)<input name="title" value="{{ old('title') }}" maxlength="250" required placeholder="e.g. Reporters found work stopped at the site"></label>
                            <label>Source link<input type="url" name="source_url" value="{{ old('source_url') }}" maxlength="2048"></label>
                            <label class="pol-wide">Details<textarea name="note" rows="3" maxlength="3000">{{ old('note') }}</textarea></label>
                        </div>
                        <button class="primary">Add update</button>
                        <p class="muted">Adding an update clears verification.</p>
                    </form>
                @endif
            </section>
        @endif

        @if($record && $type === 'elections')
            <section class="panel" aria-labelledby="pol-results">
                <h2 id="pol-results">Results</h2>
                <p class="muted">A row is public only when the election is published and the row itself is verified.</p>
                <div class="table-scroll"><table>
                    <caption class="sr">Recorded results</caption>
                    <thead><tr><th scope="col">Constituency</th><th scope="col">Candidate</th><th scope="col">Votes</th><th scope="col">Status</th><th scope="col">Verification</th><th scope="col">Action</th></tr></thead>
                    <tbody>
                        @forelse($results as $row)
                            <tr>
                                <td>{{ $row->constituency }}</td>
                                <th scope="row">{{ $row->candidate_name }}</th>
                                <td>{{ $row->votes !== null ? number_format($row->votes) : '—' }}</td>
                                <td>{{ $row->statusLabel() }}</td>
                                <td>{{ $row->verified_at ? 'Verified' : 'Not verified' }}</td>
                                <td>
                                    <a href="{{ route('admin.politics.results.edit', $row) }}">Open</a>
                                    @can('politics.verify')@unless($row->verified_at)
                                        <form class="pol-inline" method="post" action="{{ route('admin.politics.results.verify', $row) }}">@csrf<button>Verify</button></form>
                                    @endunless @endcan
                                </td>
                            </tr>
                        @empty
                            <tr><td colspan="6">No results recorded.</td></tr>
                        @endforelse
                    </tbody>
                </table></div>
                @if($canManage)
                    <form method="post" action="{{ route('admin.politics.results.store', $record->id) }}">
                        @csrf
                        <h3>Add a result</h3>
                        @include('admin.politics.partials.result-fields', ['result' => null])
                        <button class="primary">Add result</button>
                    </form>
                @endif
            </section>
        @endif
    </div>

    @if($record)
        <div>
            @if($def['editorial'])
                <section class="panel" aria-labelledby="pol-workflow">
                    <h2 id="pol-workflow">Status</h2>
                    <p><span class="pill">{{ ucfirst($record->status) }}</span>
                        {{ $record->verified_at ? 'Verified '.$record->verified_at->format('Y-m-d H:i').' UTC' : 'Not verified' }}</p>
                    @if($record->status === 'published' && ! $record->verified_at)<p class="error">Hidden from readers until it is verified again.</p>@endif
                    <div class="pol-actions">
                        @can('politics.verify')
                            <form method="post" action="{{ route('admin.politics.entity.verify', [$type, $record->id]) }}">@csrf<button>Mark as verified</button></form>
                        @endcan
                        @can('politics.manage')
                            @if($record->status === 'published')
                                <form method="post" action="{{ route('admin.politics.entity.unpublish', [$type, $record->id]) }}">@csrf<button>Unpublish</button></form>
                            @else
                                <form method="post" action="{{ route('admin.politics.entity.publish', [$type, $record->id]) }}">@csrf<button class="primary">Publish</button></form>
                            @endif
                        @endcan
                    </div>
                    <p class="muted">Publishing needs a verification and at least one official source.</p>
                </section>
            @endif

            <section class="panel" aria-labelledby="pol-sources">
                <h2 id="pol-sources">Sources</h2>
                <ul>
                    @if(filled($record->official_url ?? null))<li>Official URL: {{ $record->official_url }}</li>@endif
                    @foreach($record->sources as $source)<li>{{ $source->source_name }}, retrieved {{ $source->retrieved_on->format('Y-m-d') }}@if($source->url) ({{ $source->url }})@endif</li>@endforeach
                </ul>
                @if($canManage)
                    <form method="post" action="{{ route('admin.politics.entity.sources.store', [$type, $record->id]) }}">
                        @csrf
                        <h3>Add a source</h3>
                        <label>Source name<input name="source_name" value="{{ old('source_name') }}" maxlength="200" required></label>
                        <label>Link<input type="url" name="url" value="{{ old('url') }}" maxlength="2048"></label>
                        <label>Document title<input name="document_title" value="{{ old('document_title') }}" maxlength="300"></label>
                        <label>Retrieved on<input type="date" name="retrieved_on" value="{{ old('retrieved_on') }}" required></label>
                        <label>Note<textarea name="note" rows="2" maxlength="2000">{{ old('note') }}</textarea></label>
                        <button class="primary">Add source</button>
                    </form>
                @endif
            </section>

            <section class="panel" aria-labelledby="pol-articles">
                <h2 id="pol-articles">Linked articles</h2>
                <ul>
                    @forelse($record->articles as $article)
                        <li>{{ $article->title }} <span class="muted">({{ is_object($article->status) ? $article->status->value : $article->status }})</span>
                            @if($canManage)<form class="pol-inline" method="post" action="{{ route('admin.politics.entity.articles.detach', [$type, $record->id, $article->id]) }}">@csrf @method('DELETE')<button>Unlink</button></form>@endif</li>
                    @empty
                        <li class="muted">None linked.</li>
                    @endforelse
                </ul>
                @if($canManage)
                    <form method="post" action="{{ route('admin.politics.entity.articles.attach', [$type, $record->id]) }}">
                        @csrf
                        <label>Article ID<input type="number" name="article_id" min="1" required></label>
                        <button>Link article</button>
                    </form>
                @endif
            </section>
        </div>
    @endif
</div>
@endsection
