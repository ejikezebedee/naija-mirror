@extends('layouts.public')
@section('title', 'Make a complaint | '.config('app.name'))
@section('description', 'How to complain about something The Naija Mirror published, and how we handle complaints and appeals.')
@section('canonical', route('complaints'))
@section('content')
@php($bag = $errors->getBag('complaint'))
<article class="article-page page-links">
    <h1>Make a complaint</h1>
    <p class="standfirst">If you think something we published is inaccurate, unfair, intrudes on privacy or breaks our <a href="{{ route('policy') }}">editorial policy</a>, tell us here.</p>

    @if(session('complaint'))<p class="notice" role="status">{{ session('complaint') }}</p>@endif
    @if($bag->any())<div class="error" role="alert"><strong>Please check the form:</strong><ul>@foreach($bag->all() as $m)<li>{{ $m }}</li>@endforeach</ul></div>@endif

    <section class="source-box" aria-labelledby="how-title">
        <h2 id="how-title" class="serif">How we handle complaints</h2>
        <ol>
            <li>You get a reference number by email straight away.</li>
            <li>An editor investigates and aims to reply within {{ \App\Models\Complaint::RESPONSE_DAYS }} days with a decision: upheld, partly upheld or not upheld. When we got something wrong, we correct it openly on the article.</li>
            <li>If you disagree, you can appeal within {{ \App\Models\Complaint::APPEAL_DAYS }} days using the link in our decision email. A different editor reviews it; that decision is final.</li>
        </ol>
        <p class="muted">For a quick correction you can also <a href="{{ route('contact', ['category' => 'corrections']) }}">contact the newsroom</a>. Your name and email are used only for this complaint and deleted two years after it is closed (<a href="{{ route('privacy') }}">privacy notice</a>).</p>
    </section>

    <form method="post" action="{{ route('complaints.store') }}">
        @csrf
        <label>What is the complaint about?<select name="type" required>@foreach(\App\Models\Complaint::TYPES as $k => $label)<option value="{{ $k }}" @selected(old('type') === $k)>{{ $label }}</option>@endforeach</select></label>
        <label>Link to the article (if it is about one)<input type="url" name="article_url" maxlength="500" value="{{ old('article_url', $articleUrl) }}" placeholder="https://thenaijamirror.com/news/…"></label>
        <label>What is wrong, and why?<textarea name="description" rows="8" minlength="20" maxlength="8000" required>{{ old('description') }}</textarea></label>
        <label>What would put it right? (optional)<textarea name="outcome_sought" rows="3" maxlength="3000">{{ old('outcome_sought') }}</textarea></label>
        <label>Your name<input name="name" maxlength="120" required value="{{ old('name') }}" autocomplete="name"></label>
        <label>Your email (for our reply)<input type="email" name="email" maxlength="190" required value="{{ old('email') }}" autocomplete="email"></label>
        <label class="hp" aria-hidden="true">Website<input name="website" tabindex="-1" autocomplete="off"></label>
        <label class="check"><input type="checkbox" name="understood" value="1" required @checked(old('understood'))> I have read how complaints are handled.</label>
        <button class="primary">Send complaint</button>
    </form>
</article>
@endsection
