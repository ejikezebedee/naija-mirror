@extends('layouts.admin')
@section('title', 'Recalls')
@section('content')
<div class="admin-heading"><div><div class="kicker">Shop</div><h1>Recalls and safety warnings</h1><p>When a product can hurt somebody: stop selling it, tell everybody, and tell each buyer. You must also report it to the authorities yourself. In the European Union that is the Safety Business Gateway of the Commission. The site does not report anything.</p></div></div>
@include('admin.shop.legal-links')
@unless(\App\Support\ShopSwitch::Recalls->isOn())<div class="notice">The public page is switched off on the page “Switches”, so nobody can read a recall.</div>@endunless
<div class="panel table-scroll"><table>
    <thead><tr><th scope="col">Product</th><th scope="col">What</th><th scope="col">How it stands</th><th scope="col">Buyers told</th></tr></thead><tbody>
    @forelse($recalls as $r)<tr><td><a href="{{ route('admin.shop.recalls.show', $r) }}">{{ $r->product_name }}</a></td><td>{{ \App\Models\ProductRecall::KINDS[$r->kind] }}</td><td>{{ ['draft' => 'Not public yet', 'published' => 'Public since '.$r->published_at?->format('j M Y'), 'ended' => 'Ended'][$r->status] }}</td><td>{{ $r->told }}</td></tr>
    @empty<tr><td colspan="4">None so far.</td></tr>@endforelse
    </tbody></table></div>
<form class="panel" method="post" action="{{ route('admin.shop.recalls.store') }}">@csrf <h2>Start a new one</h2>
    <label>Product<select name="product_id" required><option value="">Choose</option>@foreach($products as $id => $name)<option value="{{ $id }}" @selected((string) old('product_id') === (string) $id)>{{ $name }}</option>@endforeach</select></label>
    <label>What it is<select name="kind" required><option value="recall">A recall: buyers stop using it and get something for it</option><option value="warning" @selected(old('kind') === 'warning')>A safety warning: buyers keep it, but must know something</option></select></label>
    <button class="primary">Start</button><p class="muted">Nobody outside sees it until you publish it.</p>
</form>
@endsection
