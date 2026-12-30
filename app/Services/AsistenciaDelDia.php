<?php

namespace App\Services;

use App\Models\Asistencia;
use App\Models\Checada;
use App\Models\Empleado;
use App\Models\Incidencia;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Collection;

/**
 * Lista a todos los empleados de una fecha: los que ya tienen su asistencia guardada y los que no
 * (días sin calcular o fechas futuras), que se evalúan al momento. Consultar nunca guarda nada;
 * los registros evaluados al momento se distinguen porque $asistencia->exists es false.
 */
class AsistenciaDelDia
{
    public function __construct(private CalculadoraAsistencia $calculadora) {}

    public function obtener(CarbonInterface $fecha, ?int $sucursalId = null, ?int $deviceId = null): Collection
    {
        $fecha = Carbon::parse($fecha->toDateString());
        $dia = $fecha->toDateString();

        $registros = Asistencia::with(['empleado.departamento', 'empleado.puesto', 'incidencia.tipo'])
            ->where('fecha', $dia)->deSucursal($sucursalId, $deviceId)->get();

        $faltantes = Empleado::with(['departamento', 'puesto', 'horario.dias'])
            ->deSucursal($sucursalId, $deviceId)
            ->whereNotIn('id', $registros->pluck('empleado_id'))
            ->where(fn ($q) => $q->where('activo', true)->orWhere('fecha_baja', '>=', $dia))
            ->get()
            ->filter(fn ($e) => $e->laboraEn($fecha));
        if ($faltantes->isEmpty()) return $registros;

        $checadas = Checada::whereIn('numero_empleado', $faltantes->pluck('numero_empleado'))
            ->whereBetween('fecha_hora', [$fecha->copy()->subDay(), $fecha->copy()->addDays(2)])
            ->orderBy('fecha_hora')->get()->groupBy('numero_empleado');
        $incidencias = Incidencia::with('tipo')->whereIn('empleado_id', $faltantes->pluck('id'))
            ->where('fecha_inicio', '<=', $dia)->where('fecha_fin', '>=', $dia)->get()->groupBy('empleado_id');

        // Antes de la primera checada de la plataforma no hay datos para afirmar que alguien faltó
        $primera = Checada::min('fecha_hora');
        $hayDatos = $primera && $dia >= Carbon::parse($primera)->toDateString();

        foreach ($faltantes as $empleado) {
            $datos = $this->calculadora->evaluarDia($empleado, $fecha,
                $checadas->get($empleado->numero_empleado, collect()), $incidencias->get($empleado->id, collect()));
            if ($datos['estatus'] === 'falta' && !$datos['entrada'] && !$hayDatos) $datos['estatus'] = 'sin_registro';

            $a = new Asistencia(['empleado_id' => $empleado->id, 'fecha' => $dia] + $datos);
            $a->setRelation('empleado', $empleado);
            $a->setRelation('incidencia', $incidencias->get($empleado->id)?->firstWhere('id', $datos['incidencia_id']));
            $registros->push($a);
        }

        return $registros;
    }
}
