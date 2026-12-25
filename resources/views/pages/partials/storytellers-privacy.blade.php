{{-- Text for the privacy page. Keep it true to App\Services\Storytellers\StoryDesk and the days in config/site.php. --}}
<section class="article-body" id="storytellers">
    <h2>If you send us your story</h2>
    <p>This applies only if you use the “Tell us your story” form.</p>
    <ul>
        <li><strong>Information:</strong> The name you want readers to see, where you are from or live, your story, your picture if you add one, and your email address. We store your email address encrypted, and beside it a code made from it with a secret key, so that, as long as we have your address, we can find all your stories when you ask us to remove them. We also keep when you agreed to the publication and said that you are 18 or older.</li>
        <li><strong>Why:</strong> To read your story, answer you and publish the story if we accept it. Only our staff who look after the stories see your email address. We never publish it.</li>
        <li><strong>Your picture:</strong> We check it for viruses and save it anew, without the place and camera details that phones hide in pictures.</li>
        <li><strong>Basis:</strong> Your consent. You can take it back at any time.</li>
        <li><strong>How long:</strong> We delete a story we refuse after {{ (int) config('site.storytellers_refused_days') }} days, and a story we never answer after {{ (int) config('site.storytellers_waiting_days') }} days. We delete your email address {{ (int) config('site.storytellers_email_days') }} days after we decide, and the code when we no longer have your address with any story. If we take a story off the site without removing it, we delete it after {{ (int) config('site.storytellers_unpublished_days') }} days, unless we publish it again before then. A published story stays until you ask us to remove it.</li>
        <li><strong>Removal:</strong> Use the <a href="{{ route('contact', ['category' => 'privacy']) }}">privacy request form</a>. We then delete the story and its picture from the site, and also your name, place, portrait and page if we have no other story from you. Name every story you want removed, because later we may no longer see which ones are yours. Other websites and apps may keep copies that people shared.</li>
    </ul>
</section>
