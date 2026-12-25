@extends('layouts.public')
@section('title', 'Tell us your story | '.config('app.name'))
@section('description', 'Send your own story to the Storytellers of '.config('app.name').'.')
@section('canonical', route('storytellers.tell'))
@section('robots', \App\Support\Robots::for(false))
@section('content')
@include('storytellers._css')
@php($problems = $errors->getBag('story'))
@php($was = fn (string $field, string $else = '') => is_string($typed = old($field)) ? $typed : $else)
<nav class="crumb" aria-label="Breadcrumb"><a href="{{ route('storytellers') }}">Storytellers</a> &rsaquo; <span>Tell us your story</span></nav>
<form class="member-form member-single tale-form" method="post" action="{{ route('storytellers.send') }}" enctype="multipart/form-data">
    @csrf
    <h1>Tell us your story</h1>
    @if(session('story_sent'))
        <div class="notice notice-strong" role="status" tabindex="-1"><strong>Thank you. We have your story.</strong> A person in our office reads it first. Nothing appears on the site before that. We write to your email address if we have a question.</div>
    @endif
    <p>A memory, a folktale, the history of your family or village, or something you lived through. Write it in your own words. A person in our office reads every story before it can appear.</p>
    @if($problems->any())
        <div role="alert" class="error" tabindex="-1"><p><strong>Your story was not sent yet.</strong> Please check:</p><ul>@foreach($problems->all() as $error)<li>{{ $error }}</li>@endforeach</ul>@if(old('picture_alt'))<p>Choose your picture again if you added one.</p>@endif</div>
    @endif
    <label for="tale-name">Name readers will see <span class="muted">(your own or a pen name)</span></label>
    <input id="tale-name" name="name" required minlength="2" maxlength="80" autocomplete="name" value="{{ $was('name') }}" @if($problems->has('name')) aria-invalid="true" @endif>
    <label for="tale-email">Your email address <span class="muted">(only our office sees it)</span></label>
    <input id="tale-email" type="email" name="email" required maxlength="255" autocomplete="email" value="{{ $was('email') }}" @if($problems->has('email')) aria-invalid="true" @endif>
    <label for="tale-place">Where you are from or where you live <span class="muted">(readers will see it)</span></label>
    <input id="tale-place" name="place" required maxlength="100" value="{{ $was('place') }}" @if($problems->has('place')) aria-invalid="true" @endif>
    <label for="tale-kind">What kind of story is it?</label>
    <select id="tale-kind" name="kind" required>@foreach(\App\Models\StorytellerStory::KINDS as $value => $label)<option value="{{ $value }}" @selected($was('kind', 'memory') === $value)>{{ $label }}</option>@endforeach</select>
    <label for="tale-language">Language of your story</label>
    <select id="tale-language" name="language" required>@foreach(\App\Models\StorytellerStory::LANGUAGES as $value => $label)<option value="{{ $value }}" @selected($was('language', 'en') === $value)>{{ $label }}</option>@endforeach</select>
    <label for="tale-title">Title</label>
    <input id="tale-title" name="title" required minlength="3" maxlength="160" value="{{ $was('title') }}" @if($problems->has('title')) aria-invalid="true" @endif>
    <label for="tale-body">Your story</label>
    <p id="tale-body-help" class="muted">Leave an empty line between paragraphs. Please leave out phone numbers, home addresses and website addresses, and other people’s full names if they did not agree.</p>
    <textarea id="tale-body" name="body" rows="14" required minlength="200" maxlength="{{ \App\Models\StorytellerStory::MOST }}" aria-describedby="tale-body-help" @if($problems->has('body')) aria-invalid="true" @endif>{{ $was('body') }}</textarea>
    <label for="tale-picture">A picture <span class="muted">(optional; JPEG, PNG or WebP, up to 10 MB and {{ \App\Services\Storytellers\StoryPictures::MOST_PIXELS / 1_000_000 }} megapixels)</span></label>
    <input id="tale-picture" type="file" name="picture" accept="image/jpeg,image/png,image/webp" @if($problems->has('picture')) aria-invalid="true" @endif>
    <label for="tale-picture-alt">What does the picture show? <span class="muted">(only if you add one)</span></label>
    <input id="tale-picture-alt" name="picture_alt" maxlength="200" value="{{ $was('picture_alt') }}" @if($problems->has('picture_alt')) aria-invalid="true" @endif>
    <div class="hp" aria-hidden="true"><label>Leave empty<input name="website" tabindex="-1" autocomplete="off"></label></div>
    <label class="check"><input type="checkbox" name="agree" value="1" required @checked($was('agree') === '1')> <span>This is my own story, and the picture is mine if I added one. {{ config('app.name') }} may publish them on this site and may correct spelling. I can ask to have them removed at any time.</span></label>
    <label class="check"><input type="checkbox" name="adult" value="1" required @checked($was('adult') === '1')> <span>I am 18 or older.</span></label>
    <button>Send my story</button>
    <p class="muted">Sending a story does not mean that we will publish it. How we handle your details: <a href="{{ route('privacy') }}#storytellers">privacy notice</a>.</p>
</form>
@endsection
