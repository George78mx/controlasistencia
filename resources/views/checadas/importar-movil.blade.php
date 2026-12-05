@extends('layouts.app')
@section('title', 'Importar transacciones móviles')
@section('subtitle', 'Checadas hechas desde la app Hik-Connect (reporte «Transacción móvil»)')
@section('actions')
    <a href="{{ route('checadas.index', ['origen' => 'movil', 'desde' => now()->subDays(7)->toDateString()]) }}" class="btn btn-light"><i class="bi bi-arrow-left me-1"></i>Checadas</a>
@endsection
@section('content')
<div class="row g-3 mb-3">
    <div class="col-lg-5">
        <div class="card h-100">
            <div class="card-header"><span><span class="badge-soft soft-primary me-2">1</span>Exporta el reporte en Hik-Connect</span></div>
            <div class="card-body small">
                <ol class="mb-2 ps-3">
                    <li>En el portal de Hik-Connect for Teams abre el reporte <strong>Transacción móvil</strong>.</li>
                    <li>Elige el periodo y exporta a <strong>Excel</strong>, sin modificar el archivo.</li>
                </ol>
                <p class="text-muted-2 mb-0">Se usan las columnas <code>ID</code>, <code>Fecha</code> y <code>Tiempo</code>; la <code>Ubicación</code> se guarda como referencia. El <strong>ID</strong> debe ser igual al No. de empleado de la plataforma. Puedes subir el mismo periodo varias veces: las checadas ya importadas no se duplican.</p>
            </div>
        </div>
    </div>
    <div class="col-lg-7">
        <div class="card h-100">
            <div class="card-header"><span><span class="badge-soft soft-primary me-2">2</span>Sube el archivo</span></div>
            <div class="card-body">
                <form method="POST" action="{{ route('checadas.movil.procesar') }}" enctype="multipart/form-data" class="row g-3" id="form-movil">
                    @csrf
                    <input type="hidden" name="accion" value="simular" id="accion">
                    <div class="col-12">
                        <input type="file" name="archivo" class="form-control form-control-lg" accept=".xlsx,.xls,.csv" required>
                        <div class="form-text">Excel o CSV, máximo 10 MB.</div>
                    </div>
                    <div class="col-12 d-flex flex-wrap gap-2">
                        <button type="submit" data-accion="simular" class="btn btn-outline-primary"><i class="bi bi-search me-1"></i>Validar sin guardar</button>
                        <button type="submit" data-accion="importar" class="btn btn-primary"><i class="bi bi-upload me-1"></i>Importar</button>
                    </div>
                </form>
            </div>
        </div>
    </div>
</div>

@if($resultado)
    @php
        $r = $resultado['resumen'];
        $s = $resultado['simulado'];
        $acc = ['creada' => [$s ? 'Se importará' : 'Importada', 'success'], 'duplicada' => ['Ya importada', 'secondary'], 'error' => ['Error', 'danger']];
    @endphp
    <div class="card">
        <div class="card-header">
            <span><i class="bi bi-phone me-2"></i>{{ $s ? 'Resultado de la validación' : 'Resultado de la importación' }} · {{ $resultado['archivo'] }}</span>
            <div class="d-flex flex-wrap gap-2">
                <span class="badge-estatus soft-success">{{ $s ? 'Por importar' : 'Importadas' }}: {{ $r['creada'] }}</span>
                <span class="badge-estatus soft-secondary">Ya importadas: {{ $r['duplicada'] }}</span>
                <span class="badge-estatus soft-danger">Con error: {{ $r['error'] }}</span>
            </div>
        </div>
        @if($s && $r['creada'])
            <div class="card-body border-bottom py-2 small"><i class="bi bi-info-circle me-1"></i>No se guardó nada. Si el resultado es correcto, vuelve a seleccionar el archivo y presiona <strong>Importar</strong>.</div>
        @endif
        <div class="table-responsive" style="max-height:560px">
            <table class="table table-hover table-sm">
                <thead><tr><th>Fila</th><th>ID</th><th>Nombre</th><th>Fecha y hora</th><th>Ubicación</th><th>Resultado</th><th>Detalle</th></tr></thead>
                <tbody>
                @forelse($resultado['filas'] as $f)
                    <tr>
                        <td>{{ $f['fila'] }}</td>
                        <td class="mono">{{ $f['numero'] }}</td>
                        <td>{{ $f['nombre'] }}</td>
                        <td class="text-nowrap">{{ $f['fecha_hora'] }}</td>
                        <td class="small text-muted-2 text-truncate" style="max-width:240px" title="{{ $f['ubicacion'] }}">{{ $f['ubicacion'] }}</td>
                        <td><span class="badge-soft soft-{{ $acc[$f['accion']][1] }}">{{ $acc[$f['accion']][0] }}</span></td>
                        <td class="small">@foreach($f['mensajes'] as $m)<div class="{{ $f['accion'] === 'error' ? 'text-danger' : 'text-muted-2' }}">{{ $m }}</div>@endforeach</td>
                    </tr>
                @empty
                    <tr><td colspan="7"><div class="empty"><i class="bi bi-file-earmark"></i>El archivo no tenía transacciones.</div></td></tr>
                @endforelse
                </tbody>
            </table>
        </div>
    </div>
@endif
@endsection
@push('scripts')
<script>
document.getElementById('form-movil').addEventListener('submit', function (e) {
    const boton = e.submitter;
    const accion = boton?.dataset.accion === 'importar' ? 'importar' : 'simular';
    if (accion === 'importar' && !confirm('¿Importar las transacciones móviles? Se recalculará la asistencia de esos días.')) { e.preventDefault(); return; }
    document.getElementById('accion').value = accion;
    this.querySelectorAll('[type=submit]').forEach(b => b.disabled = true);
    if (boton) boton.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span>' + (accion === 'importar' ? 'Importando' : 'Validando');
});
</script>
@endpush
