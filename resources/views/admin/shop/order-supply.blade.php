{{-- On an order's page: who makes or sends it. --}}
@if(\App\Services\Shop\Suppliers\Supply::isOn() && $order->needs_delivery && $order->isPaid() && Gate::any(['shop.purchases', 'shop.supply_approve', 'shop.production']))
@php($jobs = \App\Models\ProductionJob::query()->where('order_id', $order->id)->where('status', '!=', 'cancelled')->get())
@php($supplied = Gate::any(['shop.purchases', 'shop.supply_approve']) ? \App\Models\SupplierOrder::query()->with('supplier')->where('order_id', $order->id)->whereNotIn('status', \App\Models\SupplierOrder::ENDED)->get() : collect())
<div class="panel">
    <h2>Suppliers and production</h2>
    @if($jobs->isEmpty() && $supplied->isEmpty())<p>Nothing was ordered from a supplier or given to production for this order.</p>@endif
    <ul class="plain-list">@foreach($supplied as $s)<li><a href="{{ route('admin.shop.supplier-orders.show', $s) }}">{{ $s->number() }}, {{ $s->supplier->name }}</a>: {{ $s::STATUSES[$s->status] }}{{ $s->tracking ? '. Tracking: '.$s->tracking : '' }}</li>@endforeach
    @foreach($jobs as $j)<li>@can('shop.production')<a href="{{ route('admin.shop.production.show', $j) }}">{{ $j->number() }}</a>@else{{ $j->number() }}@endcan, {{ $j->quantity }} × {{ $j->label() }}: {{ $j->statusLabel() }}</li>@endforeach</ul>
    <p><a href="{{ route('admin.shop.order.supply', $order) }}">Choose suppliers and make production jobs</a></p>
</div>
@endif
