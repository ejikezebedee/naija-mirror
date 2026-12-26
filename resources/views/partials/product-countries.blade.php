{{-- Where a product is sent, or not. $where = ProductLabel::$countries. The browser knows the names of countries in every language (language.js). --}}
{{ $where['only'] ? 'We send this only to:' : 'We do not send this to:' }}
@foreach(\App\Services\Shop\Legal\Markets::shown($where['countries']) as $code => $name)<span data-country="{{ $code }}">{{ $name }}</span>{{ $loop->last ? '.' : ',' }} @endforeach
