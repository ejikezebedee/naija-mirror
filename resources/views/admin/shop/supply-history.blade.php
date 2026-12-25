<div class="panel table-scroll"><h2>History</h2><table><thead><tr><th scope="col">When (UTC)</th><th scope="col">What</th><th scope="col">Who</th></tr></thead><tbody>
@foreach($events as $e)<tr><td>{{ $e->created_at->format('j M Y, H:i') }}</td><td>{{ $e->label() }}{{ $e->note ? ': '.$e->note : '' }}</td><td>{{ $e->user?->name }}</td></tr>@endforeach
</tbody></table></div>
