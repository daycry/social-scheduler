@extends('errors.layout')

@if ($exception instanceof \Illuminate\Routing\Exceptions\InvalidSignatureException)
    @section('title', 'Enlace no válido')
    @section('message', __('Invalid signature.', locale: 'es'))
@else
    @section('title', 'No tienes permiso')
    @section('message', 'Tu cuenta no puede ver esta página ni hacer esta acción. Si crees que es un error, habla con quien gestiona la marca.')
@endif
