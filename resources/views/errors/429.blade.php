@extends('errors.layout')

@php($espera = (int) ($exception->getHeaders()['Retry-After'] ?? 0))
@section('title', 'Demasiados intentos')
@section('message', $espera > 0 ? "Espera {$espera} ".($espera === 1 ? 'segundo' : 'segundos').' y vuelve a probar.' : 'Espera un momento y vuelve a probar.')
