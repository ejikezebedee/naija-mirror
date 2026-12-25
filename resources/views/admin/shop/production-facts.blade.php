{{-- What a printer needs to know. $file(side, type) gives the addresses; $files: whether this person gets the printer's files. --}}
@php($how = \App\Models\ProductionJob::METHODS)
<dl class="supply-facts">
    <div><dt>Pieces</dt><dd>{{ $job->quantity }}</dd></div>
    <div><dt>Size</dt><dd>{{ $job->option === '' ? 'One size' : $job->option }}</dd></div>
    @foreach(['Colour' => $job->colour, 'Our code' => $job->sku, 'How' => $job->method === null ? null : $how[$job->method] ?? $job->method, 'Print it on' => $job->blank, 'Printed where' => $job->positions, 'Neck label' => $job->neck_label, 'Packing' => $job->packaging, 'Ready by' => $job->due_on?->format('j F Y'), 'Note' => $job->note] as $name => $value)@if($value !== null && $value !== '')<div><dt>{{ $name }}</dt><dd class="preserve">{{ $value }}</dd></div>@endif @endforeach
</dl>
@if($job->artwork)
@if($job->obstacle())<p class="notice">{{ $job->obstacle() }}</p>@endif
<div class="order-designs">@foreach($job->printed() as $side => $where)<figure><img src="{{ $file($side, 'picture') }}" alt="The design: {{ $where }}"><figcaption>{{ $where }}@if($files && $job->obstacle() === null)<br><span class="no-print">@foreach(array_keys(\App\Models\OrderArtwork::TYPES) as $type)<a href="{{ $file($side, $type) }}" download>{{ strtoupper($type) }}<span class="sr"> of {{ $where }}</span></a> @endforeach</span>@endif</figcaption></figure>@endforeach</div>
<p class="muted">The customer approved this design. Print it exactly like this, at this size. The PNG has no background.</p>
@endif
