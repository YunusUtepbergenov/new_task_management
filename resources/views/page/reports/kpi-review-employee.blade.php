@extends('layouts.main')

@section('styles')
    <link rel="stylesheet" href="{{ asset('css/kpi.css') }}?v={{ filemtime(public_path('css/kpi.css')) }}">
@endsection

@section('main')
    @livewire('reports.kpi-review-employee', ['user' => $user])
@endsection
