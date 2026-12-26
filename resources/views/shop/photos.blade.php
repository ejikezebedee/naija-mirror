<label for="photos">Photos, up to {{ \App\Services\Shop\Care\CareFiles::MOST }} (optional)</label>
<input id="photos" name="photos[]" type="file" multiple accept="image/jpeg,image/png,image/webp" aria-describedby="photos-help">
<p class="muted" id="photos-help">JPEG, PNG or WebP. We take out where and when they were taken.</p>
