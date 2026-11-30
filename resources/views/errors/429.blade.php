@extends('errors.layout', ['code' => 429])
@section('title', 'Too many requests')
@section('heading', 'Please slow down')
@section('message', 'Too many requests were made in a short time. Wait a moment and try again.')
