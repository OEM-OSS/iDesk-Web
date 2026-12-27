@extends('layouts.app')

@section('title', __('relays.title'))
@section('subtitle', __('common.system'))

@section('content')
    @livewire(App\Livewire\RelayNodeManager::class)
@endsection
