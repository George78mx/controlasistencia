<?php

namespace App\Services;

use App\Models\Checada;
use App\Models\Empleado;
use Carbon\Carbon;
use Illuminate\Support\Str;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Shared\Date as ExcelDate;
use RuntimeException;
use Throwable;

/**
 * Importa el reporte "Transacción móvil" exportado de Hik-Connect for Teams
 * (checadas hechas desde la app con GPS) como checadas de origen "movil".
 *
 * Formato esperado (los títulos de arriba se ignoran):
 *   Nombre | Apellido | ID | Departamento | Fecha | Tiempo | Día laborable | Ubicación | Observaciones
 */
class ImportadorTransaccionesMoviles
{
    /** Encabezados aceptados (sin acentos, en minúsculas) para cada dato. */
    private const COLUMNAS = [
        'numero' => ['id', 'id de persona', 'no. de empleado', 'numero de empleado', 'employee id', 'person id'],
        'fecha' => ['fecha', 'date'],
        'hora' => ['tiempo', 'hora', 'time'],
        'nombre' => ['nombre', 'first name', 'name'],
        'apellido' => ['apellido', 'last name'],
        'departamento' => ['departamento', 'department'],
        'ubicacion' => ['ubicacion', 'location', 'direccion'],
        'observaciones' => ['observaciones', 'remark', 'remarks'],
    ];

    public function __construct(private SincronizadorChecadas $sincronizador) {}

    /** @return array{filas: array, resumen: array} */
    public function importar(string $archivo, bool $simular): array
    {
        try {
            $hoja = IOFactory::load($archivo)->getSheet(0);
        } catch (Throwable $e) {
            throw new RuntimeException('No se pudo leer el archivo: '.$e->getMessage());
        }
        $filas = $hoja->toArray(null, true, false, false);

        [$filaEncabezado, $mapa] = $this->encabezados($filas);
        $resultados = [];
        $afectados = [];
        $vistos = [];

        foreach (array_slice($filas, $filaEncabezado + 1, null, true) as $i => $fila) {
            $v = fn ($c) => isset($mapa[$c]) ? $this->texto($fila[$mapa[$c]] ?? null) : null;
            if (!array_filter(array_map(fn ($x) => $this->texto($x), $fila))) continue; // fila vacía

            $numero = $v('numero');
            $r = ['fila' => $i + 1, 'numero' => $numero, 'nombre' => trim($v('nombre').' '.$v('apellido')),
                  'fecha_hora' => null, 'ubicacion' => $v('ubicacion'), 'accion' => null, 'mensajes' => []];

            $fechaHora = $this->fechaHora($fila[$mapa['fecha']] ?? null, $fila[$mapa['hora']] ?? null);
            if (!$numero) $r['mensajes'][] = 'Falta el ID del empleado.';
            if (!$fechaHora) $r['mensajes'][] = 'Fecha u hora no válidas ('.$v('fecha').' '.$v('hora').').';
            elseif ($fechaHora->isFuture()) $r['mensajes'][] = 'La fecha y hora están en el futuro.';
            if ($r['mensajes']) {
                $r['accion'] = 'error';
                $resultados[] = $r;
                continue;
            }
            $r['fecha_hora'] = $fechaHora->format('d/m/Y H:i');

            $clave = $numero.'|'.$fechaHora->toDateTimeString();
            $existe = isset($vistos[$clave]) || Checada::whereNull('device_id')->where('numero_empleado', $numero)
                ->where('fecha_hora', $fechaHora->toDateTimeString())->exists();
            $vistos[$clave] = true;
            if ($existe) {
                $r['accion'] = 'duplicada';
                $r['mensajes'][] = 'Ya estaba importada.';
                $resultados[] = $r;
                continue;
            }

            $empleado = Empleado::withTrashed()->where('numero_empleado', $numero)->first();
            if (!$empleado) {
                $r['mensajes'][] = 'El ID no existe en el catálogo de empleados: se guarda y se liga cuando lo des de alta.';
            }

            $r['accion'] = 'creada';
            if (!$simular) {
                Checada::create([
                    'device_id' => null,
                    'empleado_id' => $empleado?->id,
                    'numero_empleado' => $numero,
                    'fecha_hora' => $fechaHora,
                    'metodo' => 'App móvil',
                    'ubicacion' => Str::limit((string) $v('ubicacion'), 250, ''),
                    'origen' => 'movil',
                    'raw' => array_filter(array_map(fn ($idx) => $this->texto($fila[$idx] ?? null), $mapa)),
                ]);
                if ($empleado) $afectados[$empleado->id][$fechaHora->toDateString()] = true;
            }
            $resultados[] = $r;
        }

        if ($afectados) {
            // Recalcula esos días: las checadas móviles cuentan igual que las del equipo
            $this->sincronizador->recalcularAfectados($afectados);
        }

        $c = collect($resultados)->countBy('accion');
        return ['filas' => $resultados, 'resumen' => [
            'creada' => $c['creada'] ?? 0, 'duplicada' => $c['duplicada'] ?? 0, 'error' => $c['error'] ?? 0,
            'total' => count($resultados),
        ]];
    }

    /** Busca la fila que contiene los encabezados (puede haber títulos arriba). */
    private function encabezados(array $filas): array
    {
        foreach (array_slice($filas, 0, 20, true) as $n => $fila) {
            $mapa = [];
            foreach ($fila as $idx => $celda) {
                $t = $this->clave($celda);
                foreach (self::COLUMNAS as $campo => $alias) {
                    if (!isset($mapa[$campo]) && in_array($t, $alias, true)) $mapa[$campo] = $idx;
                }
            }
            if (isset($mapa['numero'], $mapa['fecha'], $mapa['hora'])) return [$n, $mapa];
        }
        throw new RuntimeException('No se encontraron las columnas ID, Fecha y Tiempo. Usa el reporte «Transacción móvil» exportado de Hik-Connect sin modificar los encabezados.');
    }

    private function fechaHora($fecha, $hora): ?Carbon
    {
        try {
            if (is_numeric($fecha)) {
                $f = Carbon::instance(ExcelDate::excelToDateTimeObject((float) $fecha))->startOfDay();
            } else {
                $fecha = trim((string) $fecha);
                if (preg_match('/^(\d{4})[-\/](\d{1,2})[-\/](\d{1,2})$/', $fecha, $m)) {
                    [$a, $mes, $d] = [(int) $m[1], (int) $m[2], (int) $m[3]];
                } elseif (preg_match('/^(\d{1,2})[-\/](\d{1,2})[-\/](\d{4})$/', $fecha, $m)) {
                    [$d, $mes, $a] = [(int) $m[1], (int) $m[2], (int) $m[3]];
                } else {
                    return null;
                }
                $f = checkdate($mes, $d, $a) ? Carbon::create($a, $mes, $d) : null;
            }
            if (!$f) return null;

            if (is_numeric($hora)) {
                $segundos = (int) round(fmod((float) $hora, 1) * 86400);
            } elseif (preg_match('/^(\d{1,2}):(\d{2})(?::(\d{2}))?$/', trim((string) $hora), $m) && $m[1] < 24 && $m[2] < 60) {
                $segundos = $m[1] * 3600 + $m[2] * 60 + (int) ($m[3] ?? 0);
            } else {
                return null;
            }
            return $f->copy()->addSeconds($segundos);
        } catch (Throwable) {
            return null;
        }
    }

    private function texto($v): ?string
    {
        if ($v === null) return null;
        if (is_float($v) && floor($v) == $v) $v = (string) (int) $v;
        $v = trim((string) $v);
        return ($v === '' || $v === '--') ? null : $v;
    }

    private function clave($v): string
    {
        return mb_strtolower(trim(Str::ascii((string) $v)));
    }
}
