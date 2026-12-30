<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Asistencia extends Model
{
    protected $fillable = [
        'empleado_id', 'fecha', 'horario_id', 'entrada_programada', 'salida_programada', 'entrada', 'salida',
        'num_checadas', 'minutos_retardo', 'minutos_salida_anticipada', 'minutos_trabajados', 'estatus',
        'falta_por_retardo', 'salida_temprana', 'falta_por_salida', 'incidencia_id', 'observaciones',
    ];

    protected $casts = [
        'fecha' => 'date',
        'entrada_programada' => 'datetime',
        'salida_programada' => 'datetime',
        'entrada' => 'datetime',
        'salida' => 'datetime',
        'falta_por_retardo' => 'boolean',
        'salida_temprana' => 'boolean',
        'falta_por_salida' => 'boolean',
    ];

    public const ESTATUS = [
        'asistencia'  => ['Asistencia', 'success'],
        'retardo'     => ['Retardo', 'warning'],
        'falta'       => ['Falta', 'danger'],
        'justificada' => ['Justificada', 'info'],
        'descanso'    => ['Descanso', 'secondary'],
        'festivo'     => ['Festivo', 'primary'],
        'pendiente'   => ['Pendiente', 'light'],
        'sin_horario' => ['Sin horario', 'dark'],
        'sin_registro' => ['Sin registro', 'light'], // solo en pantalla: fecha anterior a los datos de la plataforma
    ];

    public function empleado() { return $this->belongsTo(Empleado::class)->withTrashed(); }

    /** Filtra por la sucursal y/o el equipo principal del empleado. */
    public function scopeDeSucursal($q, $sucursalId = null, $deviceId = null)
    {
        if (!$sucursalId && !$deviceId) return $q;
        return $q->whereIn('empleado_id', Empleado::withTrashed()->deSucursal($sucursalId, $deviceId)->select('id'));
    }

    public function horario() { return $this->belongsTo(Horario::class); }
    public function incidencia() { return $this->belongsTo(Incidencia::class); }

    public function getEstatusTextoAttribute(): string
    {
        $t = self::ESTATUS[$this->estatus][0] ?? $this->estatus;
        if ($this->estatus === 'justificada' && $this->incidencia?->tipo) $t = $this->incidencia->tipo->nombre;
        if ($this->falta_por_retardo && $this->falta_por_salida) $t .= ' (por retardo y salida anticipada)';
        elseif ($this->falta_por_retardo) $t .= ' (por retardo)';
        elseif ($this->falta_por_salida) $t .= ' (salida anticipada)';
        elseif ($this->salida_temprana && in_array($this->estatus, ['asistencia', 'retardo'])) $t .= ' · salida temprana';
        return $t;
    }

    public function getEstatusColorAttribute(): string
    {
        if ($this->salida_temprana && $this->estatus === 'asistencia') return 'orange';
        return self::ESTATUS[$this->estatus][1] ?? 'secondary';
    }

    public static function minutosAHoras(int $min): string
    {
        return sprintf('%d:%02d', intdiv($min, 60), $min % 60);
    }
}
