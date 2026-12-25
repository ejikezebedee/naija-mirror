{{-- The wish list button of a product page. $wished = null for visitors who are not signed in. --}}
@if($wished === null)<p class="muted"><a href="{{ route('reader') }}">Sign in</a> to keep a wish list.</p>
@elseif($wished)<form method="post" action="{{ route('reader.wish.delete', $product->id) }}">@csrf @method('DELETE')<p>On your wish list. <a href="{{ route('reader') }}#wishes">See the list</a></p><button class="save-later">Take it off<span class="sr-only"> my wish list</span></button></form>
@else<form method="post" action="{{ route('reader.wishes') }}">@csrf <input type="hidden" name="product" value="{{ $product->id }}"><button class="save-later">Add to my wish list</button></form>@endif
