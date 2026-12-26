{{ mb_strtoupper(\App\Models\ProductRecall::KINDS[$recall->kind]) }}

{!! $recall->product_name !!}
@if($recall->sizes)
Size: {!! implode(', ', $recall->sizes) !!}
@endif
How to recognise it: {!! $recall->identifier !!}

You bought it from {!! config('app.name') !!} with order {{ $order->number() }}.{{ $recall->kind === 'recall' ? ' Stop using it immediately.' : '' }}

The danger:
{!! $recall->hazard !!}

What to do now:
{!! $recall->todo !!}
@if($recall->remedies)

{{ count($recall->remedies) > 1 ? 'You can choose:' : 'What you get:' }}
@foreach($recall->remedies as $remedy)
- {!! \App\Models\ProductRecall::REMEDIES[$remedy] !!}
@endforeach
This costs you nothing.
@endif

@if($recall->phone)
Call us free of charge: {!! $recall->phone !!}
@endif
Write to us: {{ route('contact') }}
Read it with a picture: {{ route('shop.recalls') }}

If you gave it to somebody else, please tell them.
@if($recall->hazard_de)

----------

{{ $recall->kind === 'recall' ? 'PRODUKTSICHERHEITSRÜCKRUF' : 'SICHERHEITSWARNUNG' }}

{!! $recall->product_name !!}
@if($recall->sizes)
Größe: {!! implode(', ', $recall->sizes) !!}
@endif
So erkennen Sie das Produkt: {!! $recall->identifier !!}

Sie haben es bei {!! config('app.name') !!} mit der Bestellung {{ $order->number() }} gekauft.{{ $recall->kind === 'recall' ? ' Benutzen Sie es ab sofort nicht mehr.' : '' }}

Die Gefahr:
{!! $recall->hazard_de !!}

Was Sie jetzt tun müssen:
{!! $recall->todo_de ?? $recall->todo !!}
@if($recall->remedies)

{{ count($recall->remedies) > 1 ? 'Sie können wählen:' : 'Das bekommen Sie:' }}
@foreach($recall->remedies as $remedy)
- {{ ['repair' => 'Wir reparieren es', 'replace' => 'Sie bekommen ein neues, sicheres Produkt', 'refund' => 'Sie bekommen Ihr Geld zurück'][$remedy] }}
@endforeach
Das kostet Sie nichts.
@endif

@if($recall->phone)
Kostenlos anrufen: {!! $recall->phone !!}
@endif
Schreiben Sie uns: {{ route('contact') }}

Wenn Sie das Produkt weitergegeben haben, sagen Sie es bitte der anderen Person.
@endif
