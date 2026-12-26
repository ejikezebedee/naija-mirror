@extends('layouts.admin')
@section('title', 'Rule: '.$rule->name)
@section('content')
<div class="admin-heading"><div><div class="kicker"><a href="{{ route('admin.shop') }}">Shop</a> / <a href="{{ route('admin.shop.rules') }}">Rules</a></div><h1>{{ $rule->name }}</h1><p>{{ $rule->event->label() }}. {{ $rule->does() }}</p></div></div>
@unless(\App\Support\ShopSwitch::Rules->isOn())<div class="notice">Rules are switched off on the Shop page, so this one does nothing.</div>@endunless
<div class="panel"><p>{{ $rule->is_on ? 'On since '.$rule->on_since?->format('j F Y, H:i').' UTC. The site looks every five minutes.' : 'Off.' }}</p>
<form method="post" action="{{ route('admin.shop.rules.turn', $rule) }}">@csrf @method('PUT')<input type="hidden" name="on" value="{{ $rule->is_on ? 0 : 1 }}"><button @class(['primary' => ! $rule->is_on])>{{ $rule->is_on ? 'Turn off' : 'Turn on' }}</button> <a class="button" href="{{ route('admin.shop.rules.show', [$rule, 'trial' => 1]) }}">Try it out</a></form></div>
@if($trial !== null)
<section class="panel" aria-labelledby="trial"><h2 id="trial">Trial</h2>
    <p>{{ $rule->event->lasts() ? 'This is so now' : 'This happened in the last '.\App\Services\Shop\Rules\Rules::TRIAL_DAYS.' days' }}, and the rule would do its steps for each line. Nothing was sent or changed.</p>
    <ul class="plain-list">@forelse(array_slice($trial, 0, 50) as $one)<li><a href="{{ $one->url }}">{{ $one->title }}</a>@if($one->body)<p class="preserve muted">{{ $one->body }}</p>@endif</li>@empty<li>Nothing.</li>@endforelse</ul>
    @if(count($trial) > 50)<p>And {{ count($trial) - 50 }} more.</p>@endif
</section>
@endif
<div class="panel table-scroll"><h2>History</h2><table><thead><tr><th scope="col">When</th><th scope="col">What</th><th scope="col">How it went</th></tr></thead><tbody>
@forelse($runs as $run)<tr><td>{{ $run->created_at->format('j M Y, H:i') }}</td><td><a href="{{ $run->url }}">{{ $run->title }}</a></td>
<td>{{ \App\Models\ShopRuleRun::STATES[$run->state] ?? $run->state }}@if($run->attempts > 1) ({{ $run->attempts }} tries)@endif @if($run->problem)<br><span class="muted">{{ $run->problem }}</span>@endif
@if($run->state === \App\Models\ShopRuleRun::GAVE_UP)<form method="post" action="{{ route('admin.shop.rules.again', $run) }}">@csrf<button aria-label="Try again: {{ $run->title }}">Try again</button></form>@endif</td></tr>
@empty<tr><td colspan="3">Nothing yet.</td></tr>@endforelse
</tbody></table>{{ $runs->links() }}</div>
<form class="panel" method="post" action="{{ route('admin.shop.rules.update', $rule) }}">@csrf @method('PUT')<h2>Change it</h2>
@include('admin.shop.rule-fields')
<button class="primary">Save</button><p class="muted">When you choose another event, the rule goes off until you turn it on again.</p></form>
<form class="panel" method="post" action="{{ route('admin.shop.rules.destroy', $rule) }}">@csrf @method('DELETE')<p>Deletes the rule and its history.</p><button>Delete this rule</button></form>
@endsection
