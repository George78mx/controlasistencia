<?php

namespace App\Services;

use App\Models\Asistencia;
use App\Models\Empleado;
use App\Models\Incidencia;
use App\Models\Setting;
use App\Models\TipoIncidencia;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * Trae de la API externa (token Bearer) las incidencias aprobadas de los empleados
 * y las registra en la tabla de incidencias; después recalcula su asistencia para que
 * la falta o el retardo quede como "justificada".
 *
 * Respuesta esperada:
 * {"data":[{"folio":811,"empleado":"EXT-0021","tipo":"Permiso","tipo_nombre":"Sábado del mes",
 *   "estado":"approved","fecha_inicio":"2026-12-05","fecha_fin":"2026-12-05","dias":1}],
 *  "meta":{"pagina":1,"por_pagina":50,"hay_mas":false}}
 */
class IncidenciasExternas
{
    /** Estatus de asistencia que se revisan contra la API. */
    public const ESTATUS_A_REVISAR = ['falta', 'retardo'];

    private ?Collection $tipos = null;

    public function __construct(private CalculadoraAsistencia $calculadora) {}

    public function configurada(): bool
    {
        return filled(config('services.incidencias_api.url')) && filled(config('services.incidencias_api.token'));
    }

    /** Consulta todas las páginas de la API para un empleado y un rango de fechas. */
    public function consultar(string $numeroEmpleado, CarbonInterface $desde, CarbonInterface $hasta): array
    {
        if (!$this->configurada()) {
            throw new RuntimeException('La API de incidencias no está configurada: revisa INCIDENCIAS_API_URL e INCIDENCIAS_API_TOKEN en el archivo .env.');
        }

        $cfg = config('services.incidencias_api');
        $registros = [];
        $pagina = 1;

        do {
            try {
                $res = Http::withToken($cfg['token'])
                    ->acceptJson()
                    ->timeout($cfg['timeout'] ?: 20)
                    ->connectTimeout(10)
                    ->get($cfg['url'], [
                        'empleado' => $numeroEmpleado,
                        'desde' => $desde->toDateString(),
                        'hasta' => $hasta->toDateString(),
                        'pagina' => $pagina,
                        'por_pagina' => $cfg['por_pagina'] ?: 50,
                    ]);
            } catch (ConnectionException $e) {
                throw new RuntimeException('No se pudo conectar con la API de incidencias: '.$e->getMessage());
            }

            if (in_array($res->status(), [401, 403], true)) {
                throw new RuntimeException("La API rechazó el token (HTTP {$res->status()}). Revisa INCIDENCIAS_API_TOKEN en el archivo .env.");
            }
            if ($res->failed()) {
                $detalle = $res->json('message') ?? $res->json('error') ?? Str::limit(strip_tags($res->body()), 150);
                throw new RuntimeException("La API de incidencias respondió HTTP {$res->status()}: {$detalle}");
            }

            $json = $res->json();
            if (!is_array($json) || !array_key_exists('data', $json) || !is_array($json['data'])) {
                throw new RuntimeException('La API de incidencias respondió en un formato inesperado (falta "data").');
            }

            $registros = array_merge($registros, $json['data']);
            $hayMas = (bool) data_get($json, 'meta.hay_mas', false) && count($json['data']) > 0;
            $pagina++;
        } while ($hayMas && $pagina <= 100);

        return $registros;
    }

    /**
     * Revisa las faltas y retardos del rango y consulta la API por cada empleado afectado.
     * Es lo que ejecuta la tarea automática al final del día.
     */
    public function sincronizarFaltasYRetardos(CarbonInterface $desde, CarbonInterface $hasta, ?Collection $empleados = null): array
    {
        $pendientes = Asistencia::query()
            ->whereBetween('fecha', [$desde->toDateString(), $hasta->toDateString()])
            ->whereIn('estatus', self::ESTATUS_A_REVISAR)
            ->when($empleados, fn ($q) => $q->whereIn('empleado_id', $empleados->pluck('id')))
            ->get(['empleado_id', 'fecha'])
            ->groupBy('empleado_id');

        $total = $this->resumenVacio();
        $total['empleados'] = $pendientes->count();

        foreach ($pendientes as $empleadoId => $dias) {
            $empleado = Empleado::withTrashed()->with('horario.dias')->find($empleadoId);
            if (!$empleado) continue;
            $r = $this->sincronizarEmpleado($empleado, $dias->min('fecha'), $dias->max('fecha'));
            foreach (['consultadas', 'creadas', 'actualizadas', 'canceladas', 'sin_cambios', 'ignoradas'] as $k) $total[$k] += $r[$k];
            $total['tipos_nuevos'] = array_values(array_unique(array_merge($total['tipos_nuevos'], $r['tipos_nuevos'])));
            $total['errores'] = array_merge($total['errores'], $r['errores']);
        }

        Setting::put('incidencias_api_ultima', json_encode([
            'fecha' => now()->toDateTimeString(),
            'desde' => $desde->toDateString(),
            'hasta' => $hasta->toDateString(),
        ] + $total, JSON_UNESCAPED_UNICODE));

        return $total;
    }

    /** Consulta la API para un empleado, registra sus incidencias y recalcula su asistencia. */
    public function sincronizarEmpleado(Empleado $empleado, CarbonInterface $desde, CarbonInterface $hasta): array
    {
        $r = $this->resumenVacio();
        $r['empleados'] = 1;
        $desde = Carbon::parse($desde->toDateString());
        $hasta = Carbon::parse($hasta->toDateString());
        $recalcularDesde = $desde->copy();
        $recalcularHasta = $hasta->copy();

        try {
            $registros = $this->consultar($empleado->numero_empleado, $desde, $hasta);
        } catch (Throwable $e) {
            $r['errores'][] = "{$empleado->numero_empleado}: {$e->getMessage()}";
            return $r;
        }

        $r['consultadas'] = count($registros);
        $estadosValidos = array_map(fn ($e) => mb_strtolower($e), config('services.incidencias_api.estados', ['approved']));

        foreach ($registros as $reg) {
            try {
                $folio = trim((string) ($reg['folio'] ?? ''));
                $inicio = isset($reg['fecha_inicio']) ? Carbon::parse($reg['fecha_inicio'])->startOfDay() : null;
                $fin = isset($reg['fecha_fin']) ? Carbon::parse($reg['fecha_fin'])->startOfDay() : $inicio;
                if ($folio === '' || !$inicio || $fin < $inicio) {
                    $r['errores'][] = "{$empleado->numero_empleado}: incidencia sin folio o con fechas inválidas.";
                    continue;
                }
                // Por seguridad solo se aceptan registros del empleado consultado
                if (isset($reg['empleado']) && (string) $reg['empleado'] !== (string) $empleado->numero_empleado) {
                    $r['ignoradas']++;
                    continue;
                }

                $estado = mb_strtolower(trim((string) ($reg['estado'] ?? '')));
                $existente = Incidencia::where('origen', 'api')->where('externo_id', $folio)->first();

                if (!in_array($estado, $estadosValidos, true)) {
                    // Ya no está aprobada (cancelada o rechazada): se quita la que se había registrado
                    if ($existente) {
                        $recalcularDesde = $recalcularDesde->min($existente->fecha_inicio);
                        $recalcularHasta = $recalcularHasta->max($existente->fecha_fin);
                        $existente->delete();
                        $r['canceladas']++;
                    } else {
                        $r['ignoradas']++;
                    }
                    continue;
                }

                [$tipo, $nuevo] = $this->tipo((string) ($reg['tipo'] ?? 'Incidencia'), (string) ($reg['tipo_nombre'] ?? $reg['tipo'] ?? 'Incidencia'));
                if ($nuevo) $r['tipos_nuevos'][] = "{$tipo->categoria} / {$tipo->nombre}";

                $datos = [
                    'empleado_id' => $empleado->id,
                    'tipo_incidencia_id' => $tipo->id,
                    'fecha_inicio' => $inicio->toDateString(),
                    'fecha_fin' => $fin->toDateString(),
                    'folio' => $folio,
                    'motivo' => trim(($reg['tipo'] ?? '').': '.($reg['tipo_nombre'] ?? ''), ': ').' · importada de la API',
                    'origen' => 'api',
                    'externo_id' => $folio,
                    'externo_estado' => $reg['estado'] ?? null,
                ];

                if ($existente) {
                    $antes = $existente->only(['empleado_id', 'tipo_incidencia_id', 'folio', 'externo_estado']) + [
                        'fecha_inicio' => $existente->fecha_inicio->toDateString(),
                        'fecha_fin' => $existente->fecha_fin->toDateString(),
                    ];
                    $cambio = array_diff_assoc(array_map('strval', array_intersect_key($datos, $antes)), array_map('strval', $antes));
                    if ($cambio) {
                        $recalcularDesde = $recalcularDesde->min($existente->fecha_inicio);
                        $recalcularHasta = $recalcularHasta->max($existente->fecha_fin);
                        $existente->update($datos + ['sincronizada_at' => now()]);
                        $r['actualizadas']++;
                    } else {
                        $existente->forceFill(['sincronizada_at' => now()])->save();
                        $r['sin_cambios']++;
                    }
                } else {
                    Incidencia::create($datos + ['sincronizada_at' => now()]);
                    $r['creadas']++;
                }
                $recalcularDesde = $recalcularDesde->min($inicio);
                $recalcularHasta = $recalcularHasta->max($fin);
            } catch (Throwable $e) {
                $r['errores'][] = "{$empleado->numero_empleado} folio ".($reg['folio'] ?? '?').': '.Str::limit($e->getMessage(), 200);
            }
        }

        // La asistencia cambia a "justificada" (o regresa a falta/retardo si se canceló)
        $this->calculadora->calcularRango($recalcularDesde, $recalcularHasta, collect([$empleado->loadMissing('horario.dias')]));

        return $r;
    }

    /**
     * Busca el tipo de incidencia del catálogo cuya categoría coincide con "tipo" y cuyo nombre
     * coincide con "tipo_nombre" (sin distinguir mayúsculas ni acentos). Si no existe, lo crea.
     *
     * @return array{0: TipoIncidencia, 1: bool} [tipo, ¿se creó?]
     */
    private function tipo(string $categoria, string $nombre): array
    {
        $this->tipos ??= TipoIncidencia::all();
        $k = fn ($t) => mb_strtolower(trim(Str::ascii((string) $t)));

        $tipo = $this->tipos->first(fn ($t) => $k($t->categoria) === $k($categoria) && $k($t->nombre) === $k($nombre));
        if ($tipo) return [$tipo, false];

        $tipo = TipoIncidencia::create([
            'clave' => $this->claveNueva($nombre),
            'categoria' => trim($categoria),
            'nombre' => trim($nombre),
            'color' => ['#0ea5e9', '#22c55e', '#8b5cf6', '#f59e0b', '#14b8a6', '#ec4899'][$this->tipos->count() % 6],
            'con_goce' => true,
            'activo' => true,
        ]);
        $this->tipos->push($tipo);

        return [$tipo, true];
    }

    private function claveNueva(string $nombre): string
    {
        $palabras = preg_split('/\s+/', strtoupper(Str::ascii($nombre)), -1, PREG_SPLIT_NO_EMPTY);
        $base = substr(implode('', array_map(fn ($p) => $p[0], $palabras)) ?: 'API', 0, 6);
        $clave = $base;
        for ($n = 2; TipoIncidencia::where('clave', $clave)->exists(); $n++) {
            $clave = substr($base, 0, 10 - strlen((string) $n)).$n;
        }
        return $clave;
    }

    private function resumenVacio(): array
    {
        return ['empleados' => 0, 'consultadas' => 0, 'creadas' => 0, 'actualizadas' => 0, 'canceladas' => 0,
                'sin_cambios' => 0, 'ignoradas' => 0, 'tipos_nuevos' => [], 'errores' => []];
    }

    public static function textoResumen(array $r): string
    {
        $t = "{$r['consultadas']} incidencias recibidas: {$r['creadas']} nuevas, {$r['actualizadas']} actualizadas, {$r['canceladas']} canceladas, {$r['sin_cambios']} sin cambios.";
        if ($r['tipos_nuevos']) $t .= ' Tipos nuevos en el catálogo: '.implode(', ', $r['tipos_nuevos']).' (revisa si son con goce).';
        if ($r['errores']) $t .= ' Errores: '.implode(' | ', array_slice($r['errores'], 0, 3));
        return $t;
    }
}
