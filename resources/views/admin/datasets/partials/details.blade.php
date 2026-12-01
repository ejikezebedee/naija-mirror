<div class="editor-grid">
    <div>
        <label>Title<input name="title" maxlength="200" required value="{{ old('title', $dataset?->title) }}"></label>
        <label>What it shows (public)<textarea name="summary" rows="3" maxlength="3000">{{ old('summary', $dataset?->summary) }}</textarea></label>
        <label>How it was compiled (public: what was included, left out, adjusted or estimated)<textarea name="methodology" rows="4" maxlength="10000">{{ old('methodology', $dataset?->methodology) }}</textarea></label>
    </div>
    <div>
        <label>Source<input name="source_name" maxlength="200" required value="{{ old('source_name', $dataset?->source_name) }}" placeholder="e.g. National Bureau of Statistics"></label>
        <label>Source link<input type="url" name="source_url" maxlength="2048" value="{{ old('source_url', $dataset?->source_url) }}"></label>
        <label>Licence<input name="licence" maxlength="200" value="{{ old('licence', $dataset?->licence) }}" placeholder="e.g. Open data, public record, CC BY 4.0"></label>
    </div>
</div>
