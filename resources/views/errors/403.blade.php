@extends('errors.layout')

@if ($exception instanceof \Illuminate\Routing\Exceptions\InvalidSignatureException)
    @section('title', 'Enlace no válido')
    @section('message', 'El enlace ha caducado o no es válido. Pide uno nuevo.')
@else
    @section('title', 'No tienes permiso')
    @section('message', 'Tu cuenta no puede ver esta página ni hacer esta acción. Si crees que es un error, habla con quien gestiona la marca.')
@endif
