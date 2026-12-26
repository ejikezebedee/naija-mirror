@extends('layouts.public')
@section('title', 'Contact The Naija Mirror | '.config('app.name'))
@section('description', 'Send a news tip, request a correction, ask about advertising or make a privacy request.')
@section('canonical', route('contact'))
@section('schema')@include('partials.json-ld', ['data' => app(\App\Services\Seo\SchemaBuilder::class)->webPage('ContactPage', route('contact'), 'Contact The Naija Mirror', 'Send a news tip, request a correction, ask about advertising or make a privacy request.', [['name' => 'Home', 'item' => route('home')], ['name' => 'Contact', 'item' => route('contact')]])])@endsection
@section('content')
<article class="article-page">
    <h1>Contact The Naija Mirror</h1>
    <p class="standfirst">We welcome enquiries, news tips, feedback and requests from our readers, contributors and business partners. Please choose the appropriate subject so that your message can be directed to the relevant team.</p>

    <div class="article-body contact-guide">
        <h2>Editorial enquiries and news tips</h2>
        <p>Share information about matters of public interest, potential news stories or developments relevant to our coverage. Include relevant dates, locations and sources where available. Do not put yourself or others at risk to obtain information, and avoid sharing sensitive personal information unnecessarily.</p>
        <h2>Corrections and right of reply</h2>
        <p>If you believe an article contains a factual error or misrepresents an individual or organisation, provide the article URL, the disputed statement and supporting evidence. Refer to our <a href="{{ route('corrections') }}">Corrections Policy</a> for further details.</p>
        <h2>Advertising and partnerships</h2>
        <p>For legitimate advertising, sponsorship and business enquiries, describe your organisation, the nature of the proposed collaboration and your preferred contact details. Commercial enquiries are separate from editorial decisions.</p>
        <h2>Privacy and general enquiries</h2>
        <p>For requests concerning personal information, privacy or website functionality, select the relevant enquiry category. Do not submit passwords, authentication codes or other confidential account credentials through this form.</p>
        <p>We aim to review relevant enquiries as promptly as practicable. Submission of a message does not guarantee publication or acceptance of a proposed partnership. For details about how personal information is handled, see our <a href="{{ route('privacy') }}">Privacy Notice</a>.</p>
    </div>

    <section class="contact-form-section page-links" aria-labelledby="contact-form-title">
        <h2 id="contact-form-title" class="serif">Send us a message</h2>
        @if(session('enquiry_sent'))
            <div class="notice notice-strong" role="status" tabindex="-1" id="contact-result">
                Thank you. Your message has been received.
                @if(session('enquiry_sent') !== 'NM-RECEIVED') Your reference is <strong>{{ session('enquiry_sent') }}</strong>; please quote it if you contact us again about this. @endif
            </div>
        @endif
        @if($errors->contact->any())
            <div role="alert" class="error" id="contact-errors" tabindex="-1">
                <p><strong>Your message was not sent.</strong> Please check:</p>
                <ul>@foreach($errors->contact->all() as $error)<li>{{ $error }}</li>@endforeach</ul>
            </div>
        @endif
        <form method="post" action="{{ route('contact.send') }}" class="contact-form">
            @csrf
            @php($selected = old('category', $category))
            <label for="contact-category">Subject area
                <select id="contact-category" name="category" required @error('category', 'contact') aria-invalid="true" @enderror>
                    <option value="" @selected(! $selected)>Choose one…</option>
                    @foreach($categories as $value => $label)
                        <option value="{{ $value }}" @selected($selected === $value)>{{ $label }}</option>
                    @endforeach
                </select>
            </label>
            <label for="contact-name">Your name <span class="muted">(optional)</span>
                <input id="contact-name" name="name" maxlength="100" autocomplete="name" value="{{ old('name') }}">
            </label>
            <label for="contact-email">Email address for our reply <span class="muted">(optional for tips; required for advertising and privacy requests)</span>
                <input id="contact-email" type="email" name="email" maxlength="255" autocomplete="email" value="{{ old('email') }}" aria-describedby="contact-email-help" @error('email', 'contact') aria-invalid="true" @enderror>
            </label>
            <p id="contact-email-help" class="muted contact-help">Leave it empty if you do not need a reply.</p>
            <label for="contact-subject">Subject
                <input id="contact-subject" name="subject" required minlength="3" maxlength="160" value="{{ old('subject') }}" @error('subject', 'contact') aria-invalid="true" @enderror>
            </label>
            @if(isset($categories['order']))<label for="contact-order">Order number <span class="muted">(optional, only for an order in our shop; it is on your receipt)</span>
                <input id="contact-order" name="order" maxlength="20" autocomplete="off" value="{{ old('order') }}">
            </label>@endif
            <label for="contact-article">Article address <span class="muted">(optional, for corrections and replies)</span>
                <input id="contact-article" type="url" name="article_url" maxlength="500" inputmode="url" placeholder="https://thenaijamirror.com/news/…" value="{{ old('article_url') }}" @error('article_url', 'contact') aria-invalid="true" @enderror>
            </label>
            <label for="contact-message">Message
                <textarea id="contact-message" name="message" rows="8" required minlength="10" maxlength="5000" @error('message', 'contact') aria-invalid="true" @enderror>{{ old('message') }}</textarea>
            </label>
            <div class="hp" aria-hidden="true"><label>Leave empty<input name="website" tabindex="-1" autocomplete="off"></label></div>
            <p class="muted">We use what you send only to deal with your message. It goes to our newsroom inbox{{ isset($categories['order']) ? ', or to the people of our shop if it is about an order' : '' }}, not to a mailing list, and we never need your password or sign-in codes. You do not have to agree to marketing. See the <a href="{{ route('privacy') }}">privacy notice</a> for how long we keep it.</p>
            <button class="primary">Send message</button>
        </form>
    </section>

    @php($listed = array_filter($contacts))
    @if($listed)
        <h2 class="serif">Other ways to reach us</h2>
        <dl class="contact-list">
            @foreach($listed as $label => $value)
                <dt>{{ $label }}</dt>
                <dd>@if(filter_var($value, FILTER_VALIDATE_EMAIL))<a href="mailto:{{ $value }}">{{ $value }}</a>@else{{ $value }}@endif</dd>
            @endforeach
        </dl>
    @endif
    @if($publisher['name'])
        <h2 class="serif">Publisher</h2>
        <p>{{ $publisher['name'] }}@if($publisher['registration']) · {{ $publisher['registration'] }}@endif</p>
        @if($publisher['address'])<p class="preserve">{{ $publisher['address'] }}</p>@endif
    @endif
</article>
@endsection
