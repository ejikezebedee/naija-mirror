@extends('layouts.admin')
@section('title', 'Publisher settings')
@section('content')
@php($v = fn ($key) => old(str_replace('.', '__', $key), $values[$key]))
<div class="admin-heading"><div><div class="kicker">Administration / Publisher</div><h1>Publisher settings</h1><p>Legal identity, contacts and policy texts. These must be completed and approved by the publisher before launch.</p></div></div>
<form method="post" action="{{ route('admin.settings.update') }}">
    @csrf @method('PUT')
    <div class="editor-grid">
        <div>
            <fieldset class="panel">
                <legend>Publisher identity</legend>
                <label>Legal name of the publisher<input name="publisher__legal_name" maxlength="200" value="{{ $v('publisher.legal_name') }}"></label>
                <label>Registered address<textarea name="publisher__address" rows="3" maxlength="500">{{ $v('publisher.address') }}</textarea></label>
                <label>Company / registration number<input name="publisher__registration" maxlength="200" value="{{ $v('publisher.registration') }}"></label>
                <label>Founded (year)<input type="number" name="publisher__founding_year" min="1900" max="2100" value="{{ $v('publisher.founding_year') }}"></label>
                <label>Logo (approved media)<select name="publisher__logo_media_id"><option value="">None</option>@foreach($logos as $m)<option value="{{ $m->id }}" @selected((string) $v('publisher.logo_media_id') === (string) $m->id)>#{{ $m->id }} · {{ \Illuminate\Support\Str::limit($m->alt, 60) }}</option>@endforeach</select></label>
                <label>Official profiles (one URL per line; used as sameAs)<textarea name="publisher__same_as" rows="3" maxlength="1500">{{ $v('publisher.same_as') }}</textarea></label>
            </fieldset>
            <fieldset class="panel">
                <legend>Editorial contacts</legend>
                <label>Editor-in-chief<input name="contact__editor_in_chief" maxlength="160" value="{{ $v('contact.editor_in_chief') }}"></label>
                <label>Editorial email<input type="email" name="contact__editorial_email" maxlength="255" value="{{ $v('contact.editorial_email') }}"></label>
                <label>Corrections email<input type="email" name="contact__corrections_email" maxlength="255" value="{{ $v('contact.corrections_email') }}"></label>
                <label>Tips email<input type="email" name="contact__tips_email" maxlength="255" value="{{ $v('contact.tips_email') }}"></label>
                <label>Email alerts for new contact messages (not shown publicly; the alert contains only the category and reference)<input type="email" name="notifications__enquiries_email" maxlength="255" value="{{ $v('notifications.enquiries_email') }}"></label>
                <label>Privacy contact email (shown on the privacy notice)<input type="email" name="contact__privacy_email" maxlength="255" value="{{ $v('contact.privacy_email') }}"></label>
                <label>Telephone<input name="contact__phone" maxlength="60" value="{{ $v('contact.phone') }}"></label>
            </fieldset>
            <fieldset class="panel">
                <legend>Reader features</legend>
                <input type="hidden" name="features__listen" value="0">
                <label class="check"><input type="checkbox" name="features__listen" value="1" @checked($v('features.listen') ?? true)> Readers can listen to a story (their own phone or computer reads it aloud; free, and the text is sent to nobody)</label>
                <input type="hidden" name="features__comments" value="0">
                <label class="check"><input type="checkbox" name="features__comments" value="1" @checked($v('features.comments'))> Allow reader comments on articles where editors enable them</label>
                <p class="muted">A commenter's first comment, and any comment that needs a check, waits for a moderator. After a moderator has published one of their comments, later comments from the same email address and display name appear at once, and moderators can still hide or remove them (see Audience, Comments).</p>
            </fieldset>
            <fieldset class="panel" id="shows">
                <legend>YouTube, shows and shop</legend>
                <label>YouTube channel (puts a Subscribe button at the top of every page; empty = no button)<input name="social__youtube_url" maxlength="300" placeholder="https://www.youtube.com/@yourchannel" value="{{ $v('social.youtube_url') }}"></label>
                <label>Weekly shows (one per line: Day | Show | What it is; empty = not shown)<textarea name="show__schedule" rows="4" maxlength="2000" placeholder="Mondays | The Naija Mirror Podcast | A long conversation">{{ $v('show.schedule') }}</textarea></label>
                <input type="hidden" name="features__shop" value="0">
                <label class="check"><input type="checkbox" name="features__shop" value="1" @checked($v('features.shop') ?? true)> Shop is open (off = the shop's pages and links disappear)</label>
            </fieldset>
            <fieldset class="panel" id="storytellers">
                <legend>Storytellers</legend>
                <input type="hidden" name="features__storytellers" value="0">
                <label class="check"><input type="checkbox" name="features__storytellers" value="1" @checked($v('features.storytellers') ?? true)> The Storytellers room is open (off = its pages and links disappear; nothing is deleted)</label>
                <p class="muted">Off does not take the pictures away. The pictures stay on the server, and whoever has the exact address of a picture can still open it. To take the pictures of one person away, hide that person in Storytellers.</p>
                <input type="hidden" name="features__storytellers_form" value="0">
                <label class="check"><input type="checkbox" name="features__storytellers_form" value="1" @checked($v('features.storytellers_form') ?? true)> Readers can send their own story (nothing appears before you approve it)</label>
            </fieldset>
            <fieldset class="panel" id="football">
                <legend>Transfer Mirror (football)</legend>
                <input type="hidden" name="features__football" value="0">
                <label class="check"><input type="checkbox" name="features__football" value="1" @checked($v('features.football') ?? true)> Transfer Mirror is open (off = its pages, menu links and places on the front page disappear; no story is deleted)</label>
                <p class="muted">Visitors see links to it only while it has a published story. Off does not close the stories themselves: whoever has the address of a story can still read it.</p>
            </fieldset>
            <fieldset class="panel" id="about-page">
                <legend>About page</legend>
                <label>Headline<input name="about__headline" maxlength="120" value="{{ $v('about.headline') }}"></label>
                <label>Your picture (approved media; upload it in the Media library first)<select name="about__photo_media_id"><option value="">None</option>@foreach($logos as $m)<option value="{{ $m->id }}" @selected((string) $v('about.photo_media_id') === (string) $m->id)>#{{ $m->id }} · {{ \Illuminate\Support\Str::limit($m->alt, 60) }}</option>@endforeach</select></label>
                <p class="muted">The name beside the picture is the editor-in-chief entered above. The text is the About text on the right.</p>
            </fieldset>
            <fieldset class="panel">
                <legend>Front page</legend>
                <label>Section blocks, in order (one section address per line; sections with no published stories are hidden automatically)
                    <textarea name="home__sections" rows="8" maxlength="1000">{{ $v('home.sections') ?? implode("\n", \App\Services\HomePage::DEFAULT_SECTIONS) }}</textarea>
                </label>
                <p class="muted">Available: {{ \App\Models\Category::query()->whereNull('parent_id')->orderBy('position')->pluck('slug')->implode(', ') }}</p>
            </fieldset>
            <fieldset class="panel" id="podcast">
                <legend>Podcast</legend>
                <label>Podcast title<input name="podcast__title" maxlength="150" value="{{ $v('podcast.title') }}" placeholder="{{ \App\Support\Podcast::DEFAULT_TITLE }}"></label>
                <label>Podcast description (shown in podcast apps)<textarea name="podcast__description" rows="4" maxlength="3500" placeholder="{{ \App\Support\Podcast::DEFAULT_DESCRIPTION }}">{{ $v('podcast.description') }}</textarea></label>
                <label>Podcast artwork (approved, square, at least 1600 × 1600 px)<select name="podcast__artwork_media_id"><option value="">The Naija Mirror podcast artwork (built in)</option>@foreach($artworks as $m)<option value="{{ $m->id }}" @selected((string) $v('podcast.artwork_media_id') === (string) $m->id)>#{{ $m->id }} · {{ \Illuminate\Support\Str::limit($m->alt, 60) }}</option>@endforeach</select></label>
                <label>Podcast contact email (podcast directories send ownership checks here; empty = the editorial email)<input type="email" name="podcast__owner_email" maxlength="255" value="{{ $v('podcast.owner_email') }}"></label>
                <p class="muted">Feed address for Apple Podcasts, Spotify and other apps: <code>{{ route('podcast.feed') }}</code></p>
            </fieldset>
            <fieldset class="panel">
                <legend>Advertising</legend>
                <label>ads.txt (served at /ads.txt; paste the lines your advertising partner gives you)
                    <textarea name="commercial__ads_txt" rows="4" maxlength="5000">{{ $v('commercial.ads_txt') }}</textarea>
                </label>
                <p class="muted">Direct-sold placements are managed under Ad placements. Third-party ad networks (such as Google AdSense) need a consent tool certified by Google before they can be switched on.</p>
            </fieldset>
        </div>
        <div>
            <fieldset class="panel">
                <legend>Policy pages (same formatting as articles)</legend>
                <label>About<textarea name="page__about" rows="8" maxlength="20000">{{ $v('page.about') }}</textarea></label>
                @include('admin.partials.setting-change', ['key' => 'page.about'])
                <label>Editorial policy<textarea name="page__editorial_policy" rows="10" maxlength="40000">{{ $v('page.editorial_policy') }}</textarea></label>
                @include('admin.partials.setting-change', ['key' => 'page.editorial_policy'])
                <label>Corrections policy<textarea name="page__corrections_policy" rows="6" maxlength="10000">{{ $v('page.corrections_policy') }}</textarea></label>
                @include('admin.partials.setting-change', ['key' => 'page.corrections_policy'])
                <label>Privacy notice<textarea name="page__privacy" rows="10" maxlength="40000">{{ $v('page.privacy') }}</textarea></label>
                @include('admin.partials.setting-change', ['key' => 'page.privacy'])
                <p class="muted">Legal texts should be reviewed by a qualified adviser before publication.</p>
            </fieldset>
            <button class="primary">Save settings</button>
        </div>
    </div>
</form>
@endsection
