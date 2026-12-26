@if(session('message'))<p role="status" class="notice">{{ session('message') }}</p>@endif
@if($errors->any())<div class="notice" role="alert"><p>Please look at this again:</p><ul>@foreach(array_unique($errors->all()) as $error)<li>{{ $error }}</li>@endforeach</ul></div>@endif
