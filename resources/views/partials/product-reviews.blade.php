{{-- Reviews by real buyers. $reviews = ProductReview::about(), or null: then nothing says a word about stars.
     $mine = this customer's own review, $mayReview = they bought it. --}}
<section class="product-reviews" id="reviews" aria-labelledby="reviews-title">
    <h2 id="reviews-title">{{ $reviews ? 'Reviews' : 'Your review' }}</h2>
    @if($reviews)
    <p><strong>{{ $reviews['average'] }} out of 5</strong>, from {{ $reviews['count'] }} {{ $reviews['count'] === 1 ? 'review' : 'reviews' }}. Only people who bought it here can write one. We read each review before it appears, and never change a word.</p>
    <ul class="review-list">
        @foreach($reviews['latest'] as $review)<li><p><strong translate="no">{{ $review->name }}</strong> <span class="review-stars" aria-hidden="true">{{ str_repeat('★', $review->stars) }}{{ str_repeat('☆', 5 - $review->stars) }}</span> <span class="sr-only">{{ $review->stars }} out of 5 stars.</span> <span class="muted">{{ $review->created_at?->format('j F Y') }}. {{ $review->order_id ? 'Bought here' : '' }}</span></p>
        <p>{!! nl2br(e($review->text)) !!}</p></li>@endforeach
    </ul>
    @endif
    @if($mine)
    <p>{{ ['waiting' => 'We read your review before it appears.', 'approved' => 'Your review is on this page.', 'refused' => 'Your review is not shown. You can change it and send it again.'][$mine->status] }}</p>
    <form method="post" action="{{ route('shop.unreview', $product->slug) }}">@csrf @method('DELETE')<button class="save-later">Delete my review</button></form>
    @endif
    @if($mayReview)
    <details @if(! $mine || $errors->hasAny(['stars', 'text', 'name'])) open @endif><summary>{{ $mine ? 'Change my review' : 'Write a review' }}</summary>
    <form class="member-form" method="post" action="{{ route('shop.review', $product->slug) }}">@csrf
        <fieldset class="size-choice"><legend>Stars</legend>
            @foreach([1, 2, 3, 4, 5] as $stars)<label><input type="radio" name="stars" value="{{ $stars }}" required @checked((int) old('stars', $mine?->stars) === $stars)> <span>{{ $stars }}</span></label>@endforeach
        </fieldset>
        <label for="review-name">Name shown with it</label><input id="review-name" name="name" required maxlength="60" autocomplete="nickname" value="{{ old('name', $mine->name ?? session('reader_name')) }}">
        <label for="review-text">Your review</label><textarea id="review-text" name="text" rows="5" required minlength="10" maxlength="2000">{{ old('text', $mine?->text) }}</textarea>
        <p class="muted">Everyone can read it, with the name you write here. <a href="{{ route('privacy') }}#shop">Privacy</a></p>
        <button>Send my review</button>
    </form></details>
    @endif
</section>
