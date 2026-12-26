{{-- Which days. $to = the page. --}}
<section class="panel no-print" aria-labelledby="books-days"><h2 id="books-days">Which days</h2>
    <nav class="filter" aria-label="Days">@foreach(\App\Http\Controllers\Admin\ShopFiguresController::PERIODS as $key => $name)<a href="{{ route($at, ['period' => $key]) }}" @if($period === (string) $key) aria-current="page" class="pill" @endif>{{ $name }}</a> @endforeach</nav>
    <form method="get" action="{{ route($at) }}" class="inline-form">
        <label>From<input type="date" name="from" required value="{{ $from->toDateString() }}"></label>
        <label>To<input type="date" name="to" required value="{{ $to->toDateString() }}"></label>
        <button>Show these days</button>
    </form>
</section>
