{{-- What a buyer reads about money that goes back to them. Our reason stays in the office. --}}
@if(\App\Services\Shop\Payments\Attempts::ready())
@foreach($order->refunds()->whereIn('state', [\App\Models\ShopRefund::DONE, ...\App\Models\ShopRefund::ON_ITS_WAY])->get() as $r)<p>{{ $r->state === \App\Models\ShopRefund::DONE ? 'We gave you '.$r->amount().' back on '.$r->done_at->format('j F Y').'.' : $r->amount().' is on its way back to you.' }}</p>@endforeach
@endif
