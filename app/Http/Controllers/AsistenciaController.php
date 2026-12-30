<?php

namespace App\Http\Controllers;

use App\Models\Departamento;
use App\Models\Empleado;
use App\Services\AsistenciaDelDia;
use App\Services\CalculadoraAsistencia;
use App\Support\SucursalActiva;
use Carbon\Carbon;
use Illuminate\Http\Request;

class AsistenciaController extends Controller
{
    public function index(Request $request, AsistenciaDelDia $asistenciaDelDia)
    {
        $fecha = Carbon::parse($request->fecha ?: now()->toDateString());
        $suc = SucursalActiva::id();
        $dev = $request->integer('device_id') ?: null;

        $delDia = $asistenciaDelDia->obtener($fecha, $suc, $dev);
        $conteo = $delDia->countBy('estatus');
        $salidasTempranas = $delDia->where('salida_temprana', true)->count();

        $registros = $delDia;
        if ($request->estatus === 'salida_temprana') $registros = $registros->where('salida_temprana', true);
        elseif ($request->estatus) $registros = $registros->where('estatus', $request->estatus);
        if ($request->departamento_id || $request->q) {
            $ids = Empleado::withTrashed()->buscar($request->q)
                ->when($request->departamento_id, fn ($q, $v) => $q->where('departamento_id', $v))->pluck('id');
            $registros = $registros->whereIn('empleado_id', $ids);
        }
        $registros = $registros->sortBy(fn ($a) => mb_strtolower((string) $a->empleado?->nombre_completo))->values();

        return view('asistencia.index', [
            'fecha' => $fecha,
            'registros' => $registros,
            'conteo' => $conteo,
            'salidasTempranas' => $salidasTempranas,
            // Días ya pasados que nadie calculó: se muestran, pero los reportes aún no los incluyen
            'sinGuardar' => $fecha->isFuture() ? 0 : $delDia->where('exists', false)->where('estatus', '!=', 'sin_registro')->count(),
            'departamentos' => Departamento::orderBy('nombre')->get(),
        ]);
    }

    public function recalcular(Request $request, CalculadoraAsistencia $calc)
    {
        $data = $request->validate([
            'desde' => ['required', 'date'],
            'hasta' => ['required', 'date', 'after_or_equal:desde'],
        ]);
        $desde = Carbon::parse($data['desde']);
        $hasta = Carbon::parse($data['hasta']);
        if ($desde->diffInDays($hasta) > 120) {
            return back()->with('error', 'El rango máximo para recalcular es de 120 días.');
        }
        @set_time_limit(600);
        $n = $calc->calcularRango($desde, $hasta);
        return back()->with('ok', "Se recalcularon $n registros de asistencia.");
    }
}
