{{-- What the buyer of a file gets, before they buy. Only what the owner typed. --}}
@if($rule = \App\Services\Shop\Files\FileRights::rule($product))
    @if($rule->most && $rule->days)<p>You can download it {{ $rule->most }} {{ $rule->most === 1 ? 'time' : 'times' }}, for {{ $rule->days }} {{ $rule->days === 1 ? 'day' : 'days' }} after you pay.</p>
    @elseif($rule->most)<p>You can download it {{ $rule->most }} {{ $rule->most === 1 ? 'time' : 'times' }}.</p>
    @elseif($rule->days)<p>You can download it for {{ $rule->days }} {{ $rule->days === 1 ? 'day' : 'days' }} after you pay.</p>@endif
    @if($rule->preview_path)<p><a href="{{ route('shop.preview', $product->slug) }}">Look inside</a></p>@endif
    @if($rule->licence)<details class="product-terms"><summary>What you may do with it</summary><p class="preserve">{{ $rule->licence }}</p></details>@endif
@endif
