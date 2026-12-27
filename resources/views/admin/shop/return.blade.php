@extends('layouts.admin')
@section('title', 'Return '.$return->number)
@section('content')
@php([$who, $money, $care, $refunds, $stock] = [Gate::check('shop.customers'), Gate::check('shop.money'), Gate::check('shop.care'), Gate::check('shop.refund'), Gate::check('shop.stock')])
@php([$asked, $sorts, $pays] = [in_array($return->status, ['asked', 'objected'], true), $return->items->map(fn ($i) => \App\Services\Shop\Returns\ReturnRules::sort($i->line)), ['buyer' => 'The buyer pays for sending it back.', 'shop' => 'You pay for sending it back.'][$return->pays] ?? null])
<div class="admin-heading"><div><div class="kicker"><a href="{{ route('admin.shop.returns') }}">Returns</a></div><h1>{{ $return->title() }}</h1><p>{{ \App\Models\ShopReturn::STATUSES[$return->status] ?? $return->status }}. Asked {{ $return->created_at->format('j F Y, H:i') }}. <a href="{{ route('admin.shop.order', $order) }}">Order {{ $order->number() }}</a></p></div></div>
@if($return->status === 'objected')<div class="notice">You refused this. The buyer asks you to look again. Your next answer is the last one on this page.</div>@endif
@if($return->refundFailed())<div class="notice">The refund did not go, or somebody said no to it. No money went back. Decide again below.</div>@endif
@if($return->kind === 'withdrawal' && $return->confirmed_at === null && $return->withdrew_at?->lt(now()->subMinutes(10)))<div class="notice">{{ $return->isByShop() ? 'The email that tells the buyer about it' : 'The email that confirms this withdrawal' }} did not leave. The site tries again every hour. If it stays like this, tell the buyer yourself.</div>@endif
@if($return->hasStopped() && $work = \App\Services\Shop\Suppliers\Supply::toStop($order))<div class="notice">{{ $order->isOff() ? 'Somebody still works on this:' : 'Fewer pieces of this order are needed now. Tell those who work on it:' }} @foreach($work as [$what, $page])<a href="{{ $page }}">{{ $what }}</a>{{ $loop->last ? '.' : ', ' }}@endforeach @if($order->isOff())Stop it there.@endif</div>@endif
@if($from)<div class="notice">These are replacement pieces for return <a href="{{ route('admin.shop.returns.show', $from) }}">{{ $from->number }}</a>. The buyer paid for them with order <a href="{{ route('admin.shop.order', $from->order_id) }}">{{ $from->order->number() }}</a>, so money goes back from there.</div>@endif
<div class="panel table-scroll">
    <h2>{{ $return->isByShop() ? 'What is not sent' : 'What the buyer wants to give back' }}</h2>
    <table><thead><tr><th scope="col">What</th><th scope="col">Kind</th>@if($return->wish === 'size')<th scope="col">Wants instead</th>@endif @if($return->inspected_at)<th scope="col">What you found</th>@endif</tr></thead><tbody>
    @foreach($return->items as $item)<tr><td>{{ $item->label() }}</td><td>{{ ['own' => 'Made to the buyer’s own design', 'file' => 'A file', 'usual' => 'Ordinary product'][$sorts[$loop->index]] }}</td>@if($return->wish === 'size')<td>{{ $item->wish_option ?? 'nothing chosen' }}</td>@endif
        @if($return->inspected_at)<td>@if($item->condition){{ \App\Models\ShopReturn::CONDITIONS[$item->condition] ?? '' }}. {{ (int) $item->back }} back for sale, {{ (int) $item->bad }} damaged, {{ (int) $item->missing }} missing.@endif {{ $item->stopped ? $item->stopped.' not with the buyer and not sent any more.' : '' }}</td>@endif</tr>@endforeach
    </tbody></table>
    <p><strong>{{ $return->reasonLabel() }}.</strong> Would like: {{ mb_strtolower(\App\Models\ShopReturn::WISHES[$return->wish] ?? $return->wish) }}.</p>
    @if($return->withdrew_at?->gt($return->created_at->copy()->addMinute()))<p>They asked for something else first and withdrew on {{ $return->withdrew_at->format('j F Y, H:i') }}.</p>@endif
    @unless($return->isByShop())<p>{{ match(true) { $return->isFault() => 'The buyer says something is wrong with it. Your number of days does not count here.', $return->days === null => 'You have not written for how many days people can send things back, so nobody can say whether this is in time.', $return->in_time === null => 'Nobody wrote down when it arrived, so look yourself whether it is within your '.$return->days.' days.', $return->in_time => 'It is within your '.$return->days.' days.', default => 'It came after your '.$return->days.' days. You decide.' } }}</p>@endunless
    @if($sorts->contains('file') && $return->order->download_wish)<p>The buyer agreed on {{ $return->order->download_wish_at?->format('j F Y, H:i') }} UTC to get the download at once: <q lang="{{ \App\Support\DownloadWish::language($return->order->download_wish) }}">{{ $return->order->download_wish }}</q></p>@endif
    @if($sorts->contains('own') && ! $return->isFault() && $rules['own'] === null)<p class="muted">You have written nothing about products with a buyer’s own design on the page “Rules for returns”.</p>@endif
</div>
@if($who)
@if($return->words || $return->objection || $return->photos->isNotEmpty())
<div class="panel"><h2>What the buyer wrote</h2>
    @if($return->words)<p class="preserve">{{ $return->words }}</p>@endif
    @if($return->objection)<h3>When asking again on {{ $return->objected_at?->format('j F Y') }}</h3><p class="preserve">{{ $return->objection }}</p>@endif
    @if($return->photos->isNotEmpty())<div class="order-designs">@foreach($return->photos as $photo)<a href="{{ route('admin.shop.returns.photo', [$return, $photo->uuid]) }}"><img src="{{ route('admin.shop.returns.photo', [$return, $photo->uuid]) }}" alt="Photo {{ $loop->iteration }} of the buyer" loading="lazy"></a>@endforeach</div>@endif
</div>@endif
@elseif($return->words || $return->photos->isNotEmpty())<p class="muted">The buyer wrote something. Your role does not show it.</p>@endif
@if(\App\Services\Shop\Care\Tickets::ready() && Gate::check('shop.care') && Gate::check('shop.customers'))<p><a href="{{ route('admin.shop.tickets.new', [$order, 'return' => $return->id]) }}">Write to the buyer about this</a></p>@endif
@if($return->answer && $who)<div class="panel"><h2>What the buyer reads from you</h2><p class="preserve">{{ $return->answer }}</p></div>@endif
@if($asked && $care)
<form class="panel" method="post" action="{{ route('admin.shop.returns.step', [$return, 'approve']) }}" data-once>@csrf
    <h2>Accept it</h2>
    <fieldset><legend>Does the buyer have to send it back?</legend>
        <label class="check"><input type="radio" name="send_back" value="1" required @checked(old('send_back') === '1')> Yes, what the buyer has must come back, to the address on your page “Rules for returns”{{ $rules['address'] === null ? ', which is still empty' : '' }}</label>
        <label class="check"><input type="radio" name="send_back" value="0" @checked(old('send_back') === '0')> No, nothing has to come back</label>
    </fieldset>
    <p>Pieces the buyer does not have are not sent any more, whatever you choose.</p>
    <p class="muted">{{ $pays ?? 'You have not written who pays for sending it back. The email then says nothing about it.' }}</p>
    <label>Words for the buyer (optional)<textarea name="answer" rows="3" maxlength="2000">{{ old('answer') }}</textarea></label>
    <button class="primary">Accept and tell the buyer</button>
</form>
@endif
@if($care && in_array($return->status, ['asked', 'objected', 'received', 'inspected'], true))
<details class="panel" @if($errors->has('refusal')) open @endif><summary>Refuse it</summary>
<form method="post" action="{{ route('admin.shop.returns.step', [$return, 'refuse']) }}" data-once>@csrf
    <label>Why<select name="refusal" required><option value="">Choose</option>@foreach($refusals as $key => $label)<option value="{{ $key }}" @selected(old('refusal') === $key)>{{ $label }}</option>@endforeach</select></label>
    <label>What the buyer reads<textarea name="answer" rows="4" maxlength="2000" required>{{ old('answer') }}</textarea></label>
    @if($return->received_at)<p>The pieces are with you. Write what happens with them.</p>@endif
    <p class="muted">Many countries give buyers rights that a shop cannot take away. If you are not sure, ask your lawyer first.{{ $return->objected_at === null ? ' The buyer can ask you once to look again.' : '' }}</p>
    <button>Refuse and tell the buyer</button>
</form></details>
@endif
@if($return->status === 'approved' && $return->send_back)
<div class="panel"><h2>On its way back</h2>
    <p>{{ $return->sent_at ? 'The buyer sent it on '.$return->sent_at->format('j F Y').'.' : 'The buyer has not said yet that it was sent.' }} @if($who){{ $return->carrier_name }} {{ $return->tracking }}@endif</p>
    @if($who && $rules['address'])<p><a href="{{ route('admin.shop.returns.label', $return) }}">Print the label</a></p>@endif
    @if($care || Gate::check('shop.send'))<form method="post" action="{{ route('admin.shop.returns.step', [$return, 'received']) }}" data-once>@csrf<button class="primary">It arrived. Tell the buyer</button></form>@endif
</div>
@endif
@if($return->status === 'received')
@if($stock)
<form class="panel" method="post" action="{{ route('admin.shop.returns.step', [$return, 'inspect']) }}" data-once>@csrf
    <h2>Look at it</h2>
    <p>Pieces “back for sale” go into the stock now. Damaged ones are counted as damaged and never sold. You can do this once.</p>
    @foreach($return->items as $item)
    @php([$own, $many] = [$sorts[$loop->index] === 'own', $item->comesBack()])
    @continue($many === 0)
    <fieldset><legend>{{ $item->label($many) }}</legend>
        <div class="price-boxes">
        @unless($own)<label>Back for sale<input name="lines[{{ $item->id }}][back]" type="number" min="0" max="{{ $many }}" value="{{ old('lines.'.$item->id.'.back', 0) }}"></label>@endunless
        <label>Damaged<input name="lines[{{ $item->id }}][bad]" type="number" min="0" max="{{ $many }}" value="{{ old('lines.'.$item->id.'.bad', 0) }}"></label>
        <label>Missing<input name="lines[{{ $item->id }}][missing]" type="number" min="0" max="{{ $many }}" value="{{ old('lines.'.$item->id.'.missing', 0) }}"></label>
        </div>
        <label>How it looks<select name="lines[{{ $item->id }}][condition]" required><option value="">Choose</option>@foreach(\App\Models\ShopReturn::CONDITIONS as $key => $label)<option value="{{ $key }}" @selected(old('lines.'.$item->id.'.condition') === $key)>{{ $label }}</option>@endforeach</select></label>
        @if($own)<p class="muted">It has the buyer’s own design on it, so nobody else can buy it. It never goes back for sale.</p>@endif
    </fieldset>
    @endforeach
    <button class="primary">Write it down</button>
</form>
@else<p class="muted">Somebody who may change the stock looks at the pieces next.</p>@endif
@endif
@if($return->canBeSettled() && $refunds && $worth && $worth->left === 0 && $worth->order->amount_minor > 0)
<div class="panel"><h2>Give money back</h2><p>{{ $worth->order->isPaid() ? 'A refund of this order was asked for before. Finish it, or say no to it, on the page of the order. After that you can go on here.' : 'All the money of this order went back already. Close this below.' }} <a href="{{ route('admin.shop.order', $worth->order) }}#refunds">Order {{ $worth->order->number() }}</a></p></div>
@elseif($return->canBeSettled() && $refunds && $worth)
@php($label = fn (int $minor) => \App\Support\Money::label($minor, $worth->order->currency))
<form class="panel" method="post" action="{{ route('admin.shop.returns.step', [$return, 'money']) }}" data-once>@csrf
    <h2>Give money back</h2>
    <dl class="price-list" data-suggested="{{ $worth->suggested(false) }}">
        <div><dt>The pieces</dt><dd>{{ $label($worth->value) }}</dd></div>
        @if($worth->off)<div><dt>Their part of the discount and points</dt><dd>−{{ $label($worth->off) }}</dd></div>@endif
        @if($worth->earlier)<div><dt>Given back for these pieces before</dt><dd>−{{ $label($worth->earlier) }}</dd></div>@endif
        @if($worth->given > $worth->earlier)<div><dt>Given back or asked for before</dt><dd>{{ $label($worth->given) }}</dd></div>@endif
        <div><dt>Most that can still go back</dt><dd>{{ $label($worth->left) }}</dd></div>
        <div><dt><strong>For these pieces</strong></dt><dd><strong>{{ $label($worth->suggested(false)) }}</strong></dd></div>
    </dl>
    @if($worth->extras)<fieldset><legend>Nothing of this order is left with the buyer. What about the delivery and gift wrapping, {{ $label($worth->extras) }}?</legend>
        <label class="check"><input type="radio" name="extras" value="back" required @checked(old('extras') === 'back')> It goes back too: {{ $label($worth->suggested(true)) }} in all</label>
        <label class="check"><input type="radio" name="extras" value="keep" @checked(old('extras') === 'keep')> It does not go back</label>
        <p class="muted">In many countries a buyer who withdraws gets the usual delivery price back too. Ask your lawyer what counts for you.</p></fieldset>@endif
    <label>Another amount, in {{ \App\Support\Money::WORLD[$worth->order->currency] ?? $worth->order->currency }} (empty = as calculated)<input name="amount" inputmode="decimal" maxlength="20" autocomplete="off" value="{{ old('amount') }}"></label>
    <label>Words for the buyer (needed when it is less)<textarea name="answer" rows="2" maxlength="2000">{{ old('answer') }}</textarea></label>
    @if(\App\Services\Shop\Payments\Refunds::on())<p>This writes the refund down on the order. Money moves only when somebody presses the button there.</p><button class="primary">Write it down</button>
    @else<p class="notice">First give the money back in your Paystack account. This page moves no money: it only writes down that you did.</p><button class="primary">I gave it back in Paystack. Tell the buyer</button>@endif
</form>
@endif
@if($return->canBeSettled() && $refunds)
<details class="panel" @if($return->wish !== 'money' || $errors->has('sizes')) open @endif><summary>Send new pieces</summary>
<form method="post" action="{{ route('admin.shop.returns.step', [$return, 'replace']) }}" data-once>@csrf
    <p>This makes a free order with the same address. The pieces are taken from the stock now, and you send it like any other order.</p>
    @foreach($return->items as $item)@if($item->line->product?->options)<label>{{ $item->label() }}: send in<select name="sizes[{{ $item->id }}]">@foreach($item->line->product->options as $size => $left)<option value="{{ $size }}" @selected((string) $size === (string) old('sizes.'.$item->id, $item->wish_option ?? $item->line->option))>{{ $size }}{{ $left === null ? '' : ' ('.$left.' in stock)' }}</option>@endforeach</select></label>@else<p>{{ $item->label() }}</p>@endif @endforeach
    <button @class(['primary' => $return->wish !== 'money'])>Make the free order</button>
</form></details>
@endif
@if($care && (in_array($return->status, ['approved', 'received', 'inspected'], true) || ($return->status === 'done' && $return->refundFailed())))
<details class="panel" @if($errors->has('answer') && ! $return->canBeSettled()) open @endif><summary>Close it without money or new pieces</summary>
<form method="post" action="{{ route('admin.shop.returns.step', [$return, 'close']) }}" data-once>@csrf
    <label>What the buyer reads<textarea name="answer" rows="3" maxlength="2000" required></textarea></label><button>Close and tell the buyer</button>
</form></details>
@endif
@if($return->refund || $return->newOrder)
<div class="panel"><h2>How it ended</h2>
    @if($return->refund)<p>Refund{{ $money ? ' of '.$return->money() : '' }}: {{ mb_strtolower($return->refund->stateLabel()) }}. <a href="{{ route('admin.shop.order', $return->money_order_id) }}#refunds">Open it</a></p>@endif
    @if($money && $all = $return->moneyInAll())<p>{{ $all[0] }} went back before, so it is {{ $all[1] }} in all.</p>@endif
    @if($return->newOrder)<p>New pieces: <a href="{{ route('admin.shop.order', $return->newOrder) }}">order {{ $return->newOrder->number() }}</a>, {{ mb_strtolower($return->newOrder->statusLabel()) }}.</p>@endif
</div>
@endif
<div class="panel table-scroll"><h2>History</h2>
    <table><tbody>@foreach($return->events as $e)<tr><td>{{ $e->created_at->format('j M Y, H:i') }}</td><td>{{ $e->label() }}</td><td>{{ $e->user?->name }}</td></tr>@endforeach</tbody></table>
</div>
@endsection
