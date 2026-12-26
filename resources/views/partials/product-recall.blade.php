{{-- $recalls = ProductRecall::current() or ::ofOrder() --}}
@foreach($recalls as $recall)<p class="notice recall-notice" role="note"><strong>{{ \App\Models\ProductRecall::KINDS[$recall->kind] }}</strong> {{ $recall->product_name }}. <a href="{{ route('shop.recalls') }}#recall-{{ $recall->id }}">Read what to do</a></p>@endforeach
