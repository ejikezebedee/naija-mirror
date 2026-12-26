@extends('layouts.admin')
@section('title', 'Regular work')
@section('content')
<div class="admin-heading"><div><div class="kicker"><a href="{{ route('admin.shop') }}">Shop</a> / <a href="{{ route('admin.shop.rules') }}">Rules</a></div><h1>Regular work</h1><p>What the site does for the shop by itself, and when it last ended well. Make a rule “Regular work of the shop stands still” to hear of it.</p></div></div>
<div class="panel table-scroll"><table><thead><tr><th scope="col">Work</th><th scope="col">Last good end</th><th scope="col">Now</th><th scope="col"><span class="sr">Start</span></th></tr></thead><tbody>
@foreach($tasks as $task)<tr><td>{{ $task['label'] }}</td><td>{{ $task['good']?->format('j M Y, H:i') ?? ($task['last'] ? 'Never' : 'Not run yet') }}</td>
<td>@if($task['still'])<strong class="trend-down">Stands still</strong>@elseif($task['last'] || $task['good'])Works @else Waits for its first time @endif @if($task['failed'])<br><strong class="trend-down">It did not finish the last time</strong>@endif</td>
<td>@if($task['by_hand'])<form method="post" action="{{ route('admin.shop.work.start') }}">@csrf<input type="hidden" name="task" value="{{ $task['command'] }}"><button aria-label="Start now: {{ $task['label'] }}">Start now</button></form>@endif</td></tr>@endforeach
</tbody></table></div>
<p class="muted">Times are UTC. When all of them stand still, the timer of the server does not run: tell whoever looks after the server.</p>
@endsection
