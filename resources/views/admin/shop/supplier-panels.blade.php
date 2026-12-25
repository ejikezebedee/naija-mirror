{{-- Below the form of a supplier: what milestone 12 added. --}}
@php($percent = fn (int $part, int $all) => round($part * 100 / $all).'%')
<div class="panel"><h2>What they really did</h2><p>Counted from your supplier orders, checks and purchases. Nothing is guessed.</p>
@php($r = $record)
@if($r['sent'] + $r['good'] + $r['bad'] + $r['came'] + $r['damaged'] === 0)<p>Nothing to count yet.</p>@else
<ul class="plain-list">
    @if($r['sent'])<li>{{ $r['sent'] }} {{ $r['sent'] === 1 ? 'order' : 'orders' }} sent, {{ $r['refused'] }} refused, {{ $r['problems'] }} with a problem.</li>@endif
    @if($r['arrived'])<li>{{ $r['arrived'] }} arrived, on average {{ $r['days'] }} days after you sent the order.</li>@endif
    @if($r['promised'])<li>On time: {{ $r['on_time'] }} of {{ $r['promised'] }} with a promised day ({{ $percent($r['on_time'], $r['promised']) }}).</li>@endif
    @if($r['good'] + $r['bad'])<li>Quality checks: {{ $r['good'] }} good and {{ $r['bad'] }} bad pieces ({{ $percent($r['good'], $r['good'] + $r['bad']) }} good).</li>@endif
    @if($r['came'] + $r['damaged'])<li>Purchases for your stock: {{ $r['came'] }} came in good order, {{ $r['damaged'] }} damaged.</li>@endif
</ul>@endif
@if($openPieces)<p>{{ $openPieces }} pieces wait at them now.@if($supplier->week_pieces !== null && $openPieces > $supplier->week_pieces) <strong>That is more than they can make in a week ({{ $supplier->week_pieces }}).</strong>@endif</p>@endif
</div>
@if($supplierOrders->isNotEmpty())<div class="panel"><h2>Supplier orders</h2><ul class="plain-list">@foreach($supplierOrders as $o)<li>@if(\App\Services\Shop\Suppliers\Supply::isOn())<a href="{{ route('admin.shop.supplier-orders.show', $o) }}">{{ $o->number() }}</a>@else{{ $o->number() }}@endif, {{ $o->created_at->format('j M Y') }}: {{ $o::STATUSES[$o->status] }}</li>@endforeach</ul></div>@endif
<form class="panel" method="post" action="{{ route('admin.shop.suppliers.list', $supplier) }}" enctype="multipart/form-data" data-once>@csrf<h2>Read their list</h2>
    <p>A CSV table with the columns “Code”, “They have” and “Cost”. It changes only the products above that have their code. Your own prices and your stock stay as they are.</p>
    <div class="field-pair"><label>Table<input type="file" name="list" required accept=".csv,text/csv"></label><label>Costs are in<select name="currency">@foreach(\App\Support\Money::CURRENCIES as $code => $sign)<option @selected(old('currency') === $code)>{{ $code }}</option>@endforeach</select></label></div><button>Read it</button></form>
<div class="panel table-scroll"><h2>Papers</h2>
    <table><thead><tr><th scope="col">Name</th><th scope="col">What it is</th><th scope="col">Added</th><th scope="col">Good until</th><th scope="col"><span class="sr">Remove</span></th></tr></thead><tbody>
    @forelse($files as $f)<tr><td><a href="{{ route('admin.shop.suppliers.files.show', [$supplier, $f->id]) }}" download>{{ $f->name }}</a></td><td>{{ \App\Models\SupplierFile::KINDS[$f->kind] ?? $f->kind }}</td><td>{{ $f->created_at->format('j M Y') }}</td><td>{{ $f->valid_until?->format('j M Y') }}@if($f->hasRunOut())<br><strong>Ran out</strong>@endif</td><td><form method="post" action="{{ route('admin.shop.suppliers.files.destroy', [$supplier, $f->id]) }}">@csrf @method('DELETE')<button aria-label="Remove {{ $f->name }}">Remove</button></form></td></tr>@empty<tr><td colspan="5">None yet.</td></tr>@endforelse
    </tbody></table>
    <form method="post" action="{{ route('admin.shop.suppliers.files.store', $supplier) }}" enctype="multipart/form-data" data-once>@csrf<div class="field-pair"><label>PDF or picture<input type="file" name="file" required accept="application/pdf,image/jpeg,image/png"></label>
        <label>What it is<select name="kind">@foreach(\App\Models\SupplierFile::KINDS as $key => $name)<option value="{{ $key }}" @selected(old('kind') === $key)>{{ $name }}</option>@endforeach</select></label><label>Good until (optional)<input type="date" name="valid_until" value="{{ old('valid_until') }}"></label></div><button>Add</button></form>
</div>
@can('shop.bank')
<div class="panel"><h2>Bank details</h2><p>Kept encrypted. Only the owner and finance managers can open them, and the audit log says who did. No money moves from this site.</p>
    @if(session('show_bank') === $supplier->id && $supplier->bank)<p class="preserve">{{ $supplier->bank }}</p>@elseif($supplier->bank)<form method="post" action="{{ route('admin.shop.suppliers.bank.show', $supplier) }}">@csrf<button>Show them</button></form>@else<p>None written down.</p>@endif
    <details><summary>{{ $supplier->bank ? 'Replace them' : 'Write them down' }}</summary><form method="post" action="{{ route('admin.shop.suppliers.bank', $supplier) }}">@csrf @method('PUT')<label>Bank details (empty: delete them)<textarea name="bank" rows="4" maxlength="1000" autocomplete="off"></textarea></label><button>Save</button></form></details></div>
@endcan
@can('staff.manage')
<div class="panel"><h2>People there who may sign in</h2><p>They see only the orders you sent to {{ $supplier->name }}, never a buyer’s email address or what a buyer paid. First invite them on <a href="{{ route('admin.staff') }}">Staff and access</a> with the role “{{ \App\Enums\Role::Supplier->label() }}”.</p>
    @if($people->isNotEmpty())<ul class="plain-list">@foreach($people as $p)<li>{{ $p->name }} <form method="post" class="inline" action="{{ route('admin.shop.suppliers.people.destroy', [$supplier, $p->id]) }}">@csrf @method('DELETE')<button aria-label="Remove {{ $p->name }}">Remove</button></form></li>@endforeach</ul>@endif
    @if($free->isNotEmpty())<form method="post" class="inline-form" action="{{ route('admin.shop.suppliers.people.store', $supplier) }}">@csrf<label>Person<select name="user">@foreach($free as $p)<option value="{{ $p->id }}">{{ $p->name }}</option>@endforeach</select></label><button>Add</button></form>@endif
</div>
@endcan
