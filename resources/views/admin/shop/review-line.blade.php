<article class="review-line"><h3>{{ $review->product?->name }}: {{ $review->stars }} of 5 stars</h3>
<p>{!! nl2br(e($review->text)) !!}</p>
<p class="muted">{{ $review->name }}, {{ $review->updated_at?->format('j M Y, H:i') }} UTC.@if($review->order_id && Gate::check('shop.orders')) <a href="{{ route('admin.shop.order', $review->order_id) }}">The order</a>.@endif @if($review->decided_at){{ $review->status === 'approved' ? 'Shown' : 'Not shown' }}{{ $review->decider ? ', decided by '.$review->decider->name : '' }}.@endif</p>
<form method="post" action="{{ route('admin.shop.reviews.decide', $review) }}">@csrf @method('PUT') <input type="hidden" name="seen" value="{{ $review->seen() }}">
@if($review->status !== 'approved')<button class="primary" name="do" value="approve">Approve<span class="sr"> the review by {{ $review->name }}</span></button>@endif
@if($review->status !== 'refused')<button name="do" value="refuse">{{ $review->status === 'approved' ? 'Take it down' : 'Refuse' }}<span class="sr"> the review by {{ $review->name }}</span></button>@endif</form></article>
