<?php

use Illuminate\Support\Facades\Schedule;

// Se revisa cada minuto; cada equipo solo se consulta cuando se cumple su intervalo
// (configurable en Configuración o por equipo).
Schedule::command('hikvision:sincronizar')->everyMinute()->withoutOverlapping(15)->runInBackground();

// Actualiza faltas del día (pendientes que pasan a falta) y cierra el día anterior.
Schedule::command('asistencia:calcular')->everyFifteenMinutes()->withoutOverlapping(30);

// Recalcula la última semana por si se registraron incidencias o checadas tardías.
Schedule::command('asistencia:calcular --desde='.now()->subDays(7)->toDateString())->dailyAt('02:30');

// Al final del día consulta la API externa de incidencias para quienes tienen falta o retardo.
// Se activa con INCIDENCIAS_API_ACTIVA=true y la hora se define en INCIDENCIAS_API_HORA (.env).
if (config('services.incidencias_api.activa')) {
    Schedule::command('incidencias:sincronizar')
        ->dailyAt(config('services.incidencias_api.hora', '23:30'))
        ->withoutOverlapping(60);
}
