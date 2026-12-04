<?php

namespace App\Console\Commands;

use App\Models\Empleado;
use App\Services\IncidenciasExternas;
use Carbon\Carbon;
use Illuminate\Console\Command;

class SincronizarIncidencias extends Command
{
    protected $signature = 'incidencias:sincronizar
        {--desde= : Fecha inicial (por defecto hoy menos INCIDENCIAS_API_DIAS_REVISION)}
        {--hasta= : Fecha final (por defecto hoy)}
        {--empleado= : Número de empleado}';

    protected $description = 'Consulta la API externa de incidencias para los empleados con falta o retardo y las registra';

    public function handle(IncidenciasExternas $api): int
    {
        if (!$api->configurada()) {
            $this->error('Falta configurar INCIDENCIAS_API_URL e INCIDENCIAS_API_TOKEN en el archivo .env.');
            return self::FAILURE;
        }

        $hasta = Carbon::parse($this->option('hasta') ?: now()->toDateString());
        $desde = Carbon::parse($this->option('desde') ?: now()->subDays(config('services.incidencias_api.dias_revision', 3))->toDateString());
        $empleados = null;
        if ($this->option('empleado')) {
            $empleados = Empleado::where('numero_empleado', $this->option('empleado'))->get();
            if ($empleados->isEmpty()) {
                $this->error('No existe ese número de empleado.');
                return self::FAILURE;
            }
        }

        $r = $api->sincronizarFaltasYRetardos($desde, $hasta, $empleados);
        $this->info("Del {$desde->toDateString()} al {$hasta->toDateString()}: {$r['empleados']} empleados con falta o retardo revisados.");
        $this->line(IncidenciasExternas::textoResumen($r));
        foreach ($r['errores'] as $e) $this->warn($e);

        return $r['errores'] && !$r['consultadas'] ? self::FAILURE : self::SUCCESS;
    }
}
