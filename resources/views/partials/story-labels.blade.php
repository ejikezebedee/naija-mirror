{{-- What a reader must know before opening a story: paid, opinion, analysis, for members. Every list of headlines prints it. --}}
@if($item->kind !== \App\Enums\ArticleKind::News) <span class="kind kind-{{ $item->kind->value }}">{{ $item->kind->label() }}</span>@endif @if(\App\Support\Members::locks($item)) <span class="members-tag">For members</span>@endif
