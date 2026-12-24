Running low in the shop:

@foreach($lines as $line)
{!! $line['product']->name !!}{!! $line['option'] === '' ? '' : ', '.$line['option'] !!}: {{ $line['left'] === 0 ? 'none left' : $line['left'].' left' }}
@endforeach

See your stock: {{ route('admin.shop.stock') }}

You chose the number that sends this email on each product's stock page.
