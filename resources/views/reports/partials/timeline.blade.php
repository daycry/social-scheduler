{{-- Barras de una serie de visualizaciones; no pinta nada si no hay dato. `of`: a quien pertenece si no es el total. --}}
@php
    $max = collect($timeline['points'])->max('value') ?: 0;
    $weekly = $timeline['granularity'] === 'week';
@endphp
@if ($max > 0)
    <h3>{{ isset($of) ? $of.' · ' : '' }}{{ $timeline['label'] }} por {{ $weekly ? 'semana' : 'dia' }}</h3>
    <table class="chart"><tr>
        @foreach ($timeline['points'] as $p)
            <td style="height:90px;"><div style="background:{{ $color }};height:{{ $p['value'] === null ? 1 : max(1, round(($p['value'] / $max) * 88)) }}px;"></div></td>
        @endforeach
    </tr></table>
    <p class="muted" style="margin:2px 0 12px 0;">{{ $data['period']['from'] }} ... {{ $data['period']['to'] }} (maximo {{ $weekly ? 'semanal' : 'diario' }}: {{ $fmt($max) }})</p>
    @isset($notice)<p class="muted">{{ $notice }}</p>@endisset
@endif
