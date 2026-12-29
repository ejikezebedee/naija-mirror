{{-- What the owner says yes to when it is a change of a story on the site: $change from the engine (ask_package.change) --}}
@if(is_array($change))
    <p><strong>{{ \App\Models\Correction::TYPES[$change['type'] ?? ''] ?? 'Update' }} of story {{ $change['story'] ?? '' }} on the site.</strong> Readers will see this note: “{{ $change['note'] ?? '' }}”</p>
@endif
