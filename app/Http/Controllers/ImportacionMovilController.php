<?php

namespace App\Http\Controllers;

use App\Services\ImportadorTransaccionesMoviles;
use Illuminate\Http\Request;
use RuntimeException;

class ImportacionMovilController extends Controller
{
    public function form()
    {
        return view('checadas.importar-movil', ['resultado' => session('resultado_movil')]);
    }

    public function importar(Request $request, ImportadorTransaccionesMoviles $importador)
    {
        $request->validate([
            'archivo' => ['required', 'file', 'extensions:xlsx,xls,csv', 'max:10240'],
        ], [
            'archivo.required' => 'Selecciona el archivo exportado de Hik-Connect.',
            'archivo.extensions' => 'El archivo debe ser Excel (.xlsx, .xls) o CSV.',
        ]);

        $simular = $request->input('accion') !== 'importar';
        @set_time_limit(300);

        try {
            $resultado = $importador->importar($request->file('archivo')->getRealPath(), $simular);
        } catch (RuntimeException $e) {
            return back()->with('error', $e->getMessage());
        }
        $resultado['simulado'] = $simular;
        $resultado['archivo'] = $request->file('archivo')->getClientOriginalName();

        $r = $resultado['resumen'];
        $mensaje = $simular
            ? "Validación terminada (no se guardó nada): {$r['creada']} por importar, {$r['duplicada']} ya importadas, {$r['error']} con error."
            : "Importación terminada: {$r['creada']} checadas móviles nuevas, {$r['duplicada']} ya importadas, {$r['error']} con error. La asistencia de esos días se recalculó.";

        return redirect()->route('checadas.movil')
            ->with('resultado_movil', $resultado)
            ->with($r['error'] ? 'error' : 'ok', $mensaje);
    }
}
