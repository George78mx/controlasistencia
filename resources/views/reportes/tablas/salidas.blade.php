<thead><tr><th>Fecha</th><th>No.</th><th>Empleado</th><th>Departamento</th><th>Salida prog.</th><th>Salida real</th><th>Minutos antes</th><th>Estatus</th></tr></thead>
<tbody>
@forelse($registros as $a)
<tr>
    <td>{{ $a->fecha->format('d/m/Y') }}</td>
    <td>{{ $a->empleado?->numero_empleado }}</td>
    <td>{{ $a->empleado?->nombre_completo }}</td>
    <td>{{ $a->empleado?->departamento?->nombre }}</td>
    <td>{{ $a->salida_programada?->format('H:i') }}</td>
    <td>{{ $a->salida?->format('H:i') }}</td>
    <td class="num">{{ $a->minutos_salida_anticipada }}</td>
    <td class="estatus-{{ $a->estatus }}">{{ $a->estatus_texto }}</td>
</tr>
@empty
<tr><td colspan="8">Sin salidas tempranas en el periodo seleccionado.</td></tr>
@endforelse
@if($registros->count())
<tr class="total"><td colspan="6"><strong>Total: {{ $registros->count() }} salidas tempranas ({{ $registros->where('falta_por_salida', true)->count() }} cuentan como falta)</strong></td><td class="num"><strong>{{ $registros->sum('minutos_salida_anticipada') }}</strong></td><td></td></tr>
@endif
</tbody>