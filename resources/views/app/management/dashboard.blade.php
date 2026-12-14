@extends('layouts.app')

@section('title', 'Painel do gestor')
@section('subtitle', 'Atualiza sozinho a cada 30 segundos.')

@section('actions')
    <div class="d-flex gap-2">
        <a href="{{ route('app.reports.index') }}" class="btn btn-light btn-sm">Relatórios</a>
        <a href="{{ route('app.distribution.index') }}" class="btn btn-light btn-sm">Roleta</a>
    </div>
@endsection

@section('content')
    <div data-autorefresh="{{ route('app.management.dashboard', ['parcial' => 1]) }}" data-interval="30">
        @include('app.management.dashboard-body')
    </div>
@endsection
