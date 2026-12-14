@extends('errors.layout')

@section('code', '403')
@section('message', 'Acesso negado')
@section('detail')
    {{ $exception->getMessage() ?: 'Você não tem permissão para esta ação.' }}
@endsection
