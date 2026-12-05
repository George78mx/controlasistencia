<?php

namespace Tests\Feature;

use App\Models\Asistencia;
use App\Models\Checada;
use App\Models\Device;
use App\Models\Empleado;
use App\Models\Horario;
use App\Models\User;
use App\Services\CalculadoraAsistencia;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class ReglasSalidaTempranaTest extends TestCase
{
    use RefreshDatabase;

    private Horario $horario;
    private Empleado $empleado;
    private int $equipoId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->horario = Horario::create(['nombre' => 'Oficina', 'tolerancia_minutos' => 10, 'minutos_para_falta' => 30,
            'minutos_salida_temprana' => 1, 'minutos_salida_falta' => 60]);
        foreach (range(1, 7) as $d) $this->horario->dias()->create(['dia_semana' => $d, 'laborable' => true, 'entrada' => '09:00', 'salida' => '18:00']);
        $this->equipoId = Device::create(['nombre' => 'E', 'ip' => '127.0.0.1', 'usuario' => 'x', 'password' => 'x'])->id;
        $this->empleado = Empleado::create(['numero_empleado' => '1', 'nombre' => 'Uno', 'horario_id' => $this->horario->id, 'activo' => true]);
    }

    /** Calcula el 24/11 ya cerrado el día, con entrada y salida dadas. */
    private function dia(string $entrada, string $salida): Asistencia
    {
        Carbon::setTestNow('2026-11-25 01:00');
        Checada::query()->delete();
        foreach ([$entrada, $salida] as $h) {
            Checada::create(['device_id' => $this->equipoId, 'numero_empleado' => '1', 'empleado_id' => $this->empleado->id, 'fecha_hora' => "2026-11-24 $h"]);
        }
        return app(CalculadoraAsistencia::class)->calcularDia(Empleado::with('horario.dias')->find($this->empleado->id), Carbon::parse('2026-11-24'));
    }

    public function test_salir_a_tiempo_no_marca_nada(): void
    {
        $a = $this->dia('08:55', '18:00:30');
        $this->assertSame('asistencia', $a->estatus);
        $this->assertFalse($a->salida_temprana);
    }

    public function test_un_minuto_antes_es_salida_temprana(): void
    {
        $a = $this->dia('08:55', '17:59');
        $this->assertSame('asistencia', $a->estatus);
        $this->assertTrue($a->salida_temprana);
        $this->assertFalse($a->falta_por_salida);
        $this->assertSame(1, $a->minutos_salida_anticipada);
        $this->assertSame('Asistencia · salida temprana', $a->estatus_texto);
        $this->assertSame('orange', $a->estatus_color);
    }

    public function test_cincuenta_y_nueve_minutos_antes_sigue_siendo_salida_temprana(): void
    {
        $a = $this->dia('08:55', '17:01');
        $this->assertSame('asistencia', $a->estatus);
        $this->assertTrue($a->salida_temprana);
    }

    public function test_sesenta_minutos_antes_es_falta(): void
    {
        $a = $this->dia('08:55', '17:00');
        $this->assertSame('falta', $a->estatus);
        $this->assertTrue($a->falta_por_salida);
        $this->assertSame('Falta (salida anticipada)', $a->estatus_texto);

        $a = $this->dia('08:55', '13:00');
        $this->assertSame('falta', $a->estatus);
        $this->assertSame(300, $a->minutos_salida_anticipada);
    }

    public function test_retardo_y_salida_temprana_juntos(): void
    {
        $a = $this->dia('09:20', '17:45');
        $this->assertSame('retardo', $a->estatus);
        $this->assertTrue($a->salida_temprana);
        $this->assertSame('Retardo · salida temprana', $a->estatus_texto);

        $a = $this->dia('09:40', '16:00');
        $this->assertSame('falta', $a->estatus);
        $this->assertSame('Falta (por retardo y salida anticipada)', $a->estatus_texto);
    }

    public function test_reglas_en_cero_no_aplican(): void
    {
        $this->horario->update(['minutos_salida_temprana' => 0, 'minutos_salida_falta' => 0]);
        $a = $this->dia('08:55', '15:00');
        $this->assertSame('asistencia', $a->estatus);
        $this->assertFalse($a->salida_temprana);
        $this->assertFalse($a->falta_por_salida);
    }

    public function test_los_minutos_se_editan_en_el_horario(): void
    {
        $admin = User::create(['name' => 'A', 'email' => 'a@a.com', 'password' => 'x', 'activo' => true]);
        $admin->assignRole(Role::create(['name' => 'Administrador', 'guard_name' => 'web']));
        $datos = ['nombre' => 'Oficina', 'tolerancia_minutos' => 10, 'minutos_para_falta' => 30, 'activo' => 1,
                  'minutos_salida_temprana' => 5, 'minutos_salida_falta' => 90,
                  'dias' => [1 => ['laborable' => 1, 'entrada' => '09:00', 'salida' => '18:00']]];

        $this->actingAs($admin)->get(route('horarios.edit', $this->horario))->assertOk()
            ->assertSee('name="minutos_salida_temprana"', false)->assertSee('name="minutos_salida_falta"', false);
        $this->actingAs($admin)->put(route('horarios.update', $this->horario), $datos)->assertRedirect(route('horarios.index'));
        $this->assertSame([5, 90], [$this->horario->fresh()->minutos_salida_temprana, $this->horario->fresh()->minutos_salida_falta]);

        // La falta no puede ser menor que la salida temprana
        $this->actingAs($admin)->from(route('horarios.edit', $this->horario))
            ->put(route('horarios.update', $this->horario), ['minutos_salida_temprana' => 30, 'minutos_salida_falta' => 10] + $datos)
            ->assertSessionHasErrors('minutos_salida_falta');
    }

    public function test_reporte_de_salidas_tempranas(): void
    {
        $this->dia('08:55', '17:30');
        $admin = User::create(['name' => 'A', 'email' => 'a@a.com', 'password' => 'x', 'activo' => true]);
        $admin->assignRole(Role::create(['name' => 'Administrador', 'guard_name' => 'web']));

        $this->actingAs($admin)->get(route('reportes.ver', ['salidas', 'desde' => '2026-11-24', 'hasta' => '2026-11-24']))
            ->assertOk()->assertSee('Total: 1 salidas tempranas');
        $this->actingAs($admin)->get(route('asistencia.index', ['fecha' => '2026-11-24', 'estatus' => 'salida_temprana']))
            ->assertOk()->assertSee('Salida temprana 1')->assertSee('Asistencia · salida temprana');
        $this->actingAs($admin)->get(route('reportes.ver', ['general', 'desde' => '2026-11-24', 'hasta' => '2026-11-24']))->assertOk();
    }
}
