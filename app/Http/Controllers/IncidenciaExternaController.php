<?php

namespace App\Http\Controllers;

use App\Models\Asistencia;
use App\Models\Empleado;
use App\Services\IncidenciasExternas;
use Carbon\Carbon;
use Illuminate\Http\Request;

class IncidenciaExternaController extends Controller
{
    /** Botón del registro del empleado: consulta la API para un día que no fue "Asistencia". */
    public function consultarEmpleado(Request $request, Empleado $empleado, IncidenciasExternas $api)
    {
        $data = $request->validate(['fecha' => ['required', 'date', 'before_or_equal:today']]);
        $fecha = Carbon::parse($data['fecha']);

        if (!$api->configurada()) {
            return back()->with('error', 'La API de incidencias no está configurada en el archivo .env (INCIDENCIAS_API_URL e INCIDENCIAS_API_TOKEN).');
        }

        $r = $api->sincronizarEmpleado($empleado->loadMissing('horario.dias'), $fecha, $fecha);
        $estatus = Asistencia::where('empleado_id', $empleado->id)->where('fecha', $fecha->toDateString())->first()?->estatus_texto;

        if ($r['errores'] && !$r['consultadas']) {
            return back()->with('error', 'No se pudo consultar la API: '.implode(' | ', $r['errores']));
        }
        if (!$r['consultadas']) {
            return back()->with('ok', "La API no tiene incidencias de {$empleado->numero_empleado} para el {$fecha->format('d/m/Y')}.");
        }

        return back()->with('ok', IncidenciasExternas::textoResumen($r).($estatus ? " Estatus del {$fecha->format('d/m/Y')}: {$estatus}." : ''));
    }
}
