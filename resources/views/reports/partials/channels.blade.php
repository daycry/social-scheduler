{{-- Cuentas cuyas cifras no se suman con las de otras redes: una tabla por cuenta y el aviso de lo que calcula la aplicacion. --}}
@foreach ($channels as $channel)
    <h3>{{ $channel['label'] }}</h3>
    <table>
        <tr><th>Metrica</th><th class="num">Valor</th>@if ($compare)<th class="num">Anterior</th><th class="num">Variacion</th>@endif</tr>
        @foreach ($channel['cards'] as $c)
            <tr>
                <td>{{ $c['label'] }}</td>
                <td class="num {{ $c['available'] ? '' : 'muted' }}">{{ $fmt($c['total']) }}</td>
                @if ($compare)<td class="num">{{ $fmt($c['previous']) }}</td><td class="num">{{ $pct($c['delta_pct']) }}</td>@endif
            </tr>
        @endforeach
    </table>
    @if ($timelines)
        @include('reports.partials.timeline', ['timeline' => $channel['timeline'], 'of' => $channel['label']])
    @endif
    <p class="muted">{{ $channel['notice'] }}</p>
@endforeach
