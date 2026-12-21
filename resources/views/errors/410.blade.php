@extends('errors.layout')

@section('title', 'Ya no está disponible')
@section('message', $exception->getMessage() ?: 'Lo que buscas ha caducado.')
