{{-- The customer's own yes to one email about a cart they left (App\Models\BasketReminder). --}}
@php($reminder = \App\Models\BasketReminder::of(session('reader_hash')))
@if($reminder || \App\Models\BasketReminder::open())
    <h2 id="cart-reminder">Reminder of your cart</h2>
    @if($reminder)
    <p>We email you once when you leave something in your cart. You asked for it on {{ $reminder->consented_at->format('j F Y') }}.</p>
    <form method="post" action="{{ route('reader.reminder.stop') }}">@csrf @method('DELETE')<button type="submit">Stop it</button></form>
    @else
    <form method="post" action="{{ route('reader.reminder') }}">@csrf
        <label for="re-email">Email address you signed in with</label>
        <input id="re-email" type="email" name="email" maxlength="255" autocomplete="email" required>
        <label class="check"><input type="checkbox" name="agree" value="1" required> {{ \App\Models\BasketReminder::CONSENT }}</label>
        <button type="submit">Remind me</button>
    </form>
    @endif
@endif
