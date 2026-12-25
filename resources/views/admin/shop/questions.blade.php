@extends('layouts.admin')
@section('title', 'Questions and answers')
@section('content')
<div class="admin-heading"><div><div class="kicker"><a href="{{ route('admin.shop') }}">Shop</a></div><h1>Questions and answers</h1><p>What buyers often ask, with your own answer. They appear on the product’s page, or at the end of the shop page when they are for the whole shop.</p></div></div>
@include('admin.shop.marketing-links')
@unless(\App\Support\ShopSwitch::Questions->isOn())<div class="notice">Questions and answers are switched off on the Shop page, so none is shown.</div>@endunless
@foreach($questions as $one)
<details class="panel"><summary>{{ $one->question }} <span class="muted">{{ $one->product?->name ?? 'The whole shop' }}</span></summary>
<form method="post" action="{{ route('admin.shop.questions.update', $one) }}">@csrf @method('PUT')
@include('admin.shop.question-fields', ['typed' => false])<button>Save</button></form>
<form method="post" action="{{ route('admin.shop.questions.destroy', $one) }}">@csrf @method('DELETE')<button>Delete<span class="sr"> {{ $one->question }}</span></button></form></details>
@endforeach
<form class="panel" method="post" action="{{ route('admin.shop.questions.store') }}">@csrf <h2>New question</h2>
@include('admin.shop.question-fields', ['one' => new \App\Models\ProductQuestion, 'typed' => true])<button class="primary">Add</button></form>
@endsection
