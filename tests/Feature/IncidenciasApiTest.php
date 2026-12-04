<?php

namespace Tests\Feature;

use App\Models\Asistencia;
use App\Models\Empleado;
use App\Models\Horario;
use App\Models\Incidencia;
use App\Models\TipoIncidencia;
use App\Models\User;
use App\Services\CalculadoraAsistencia;
use App\Services\IncidenciasExternas;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class IncidenciasApiTest extends TestCase
{
    use RefreshDatabase;

    private const URL = 'https://api.prueba.test/api/v1/incidencias';
    private Empleado $empleado;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.incidencias_api' => [
            'url' => self::URL, 'token' => 'token-secreto', 'timeout' => 5, 'por_pagina' => 50,
            'estados' => ['approved'], 'activa' => true, 'hora' => '23:30', 'dias_revision' => 0,
        ]]);
        Carbon::setTestNow('2026-12-05 23:30');

        $h = Horario::create(['nombre' => 'L-S', 'tolerancia_minutos' => 10, 'minutos_para_falta' => 30]);
        foreach (range(1, 7) as $d) $h->dias()->create(['dia_semana' => $d, 'laborable' => $d <= 6, 'entrada' => '09:00', 'salida' => '14:00']);
        $this->empleado = Empleado::create(['numero_empleado' => 'EXT-0021', 'nombre' => 'Prueba', 'horario_id' => $h->id, 'activo' => true]);

        // Sábado 5 de diciembre sin checadas: falta
        app(CalculadoraAsistencia::class)->calcularDia($this->empleado->fresh('horario.dias'), Carbon::parse('2026-12-05'));
    }

    private function respuesta(string $estado = 'approved', bool $hayMas = false, int $pagina = 1): array
    {
        return ['data' => [
            ['folio' => 811, 'empleado' => 'EXT-0021', 'tipo' => 'Permiso', 'tipo_nombre' => 'Sábado del mes', 'estado' => $estado, 'fecha_inicio' => '2026-12-05', 'fecha_fin' => '2026-12-05', 'dias' => 1],
            ['folio' => 812, 'empleado' => 'EXT-0021', 'tipo' => 'Permiso', 'tipo_nombre' => 'Sábado del mes', 'estado' => 'approved', 'fecha_inicio' => '2026-12-26', 'fecha_fin' => '2026-12-26', 'dias' => 1],
        ], 'meta' => ['pagina' => $pagina, 'por_pagina' => 50, 'hay_mas' => $hayMas]];
    }

    private function estatus(string $fecha): string
    {
        return Asistencia::where('empleado_id', $this->empleado->id)->where('fecha', $fecha)->value('estatus');
    }

    public function test_registra_incidencias_y_justifica_la_falta(): void
    {
        $this->assertSame('falta', $this->estatus('2026-12-05'));
        Http::fake([self::URL.'*' => Http::response($this->respuesta())]);

        $r = app(IncidenciasExternas::class)->sincronizarFaltasYRetardos(now(), now());

        Http::assertSent(fn (Request $req) => $req->hasHeader('Authorization', 'Bearer token-secreto')
            && $req['empleado'] === 'EXT-0021' && $req['desde'] === '2026-12-05' && $req['hasta'] === '2026-12-05');
        $this->assertSame(2, $r['creadas']);
        $this->assertSame([], $r['errores']);
        $this->assertSame('justificada', $this->estatus('2026-12-05'));

        $tipo = TipoIncidencia::where('categoria', 'Permiso')->where('nombre', 'Sábado del mes')->firstOrFail();
        $this->assertSame(2, Incidencia::where('origen', 'api')->where('tipo_incidencia_id', $tipo->id)->count());
        $this->assertSame(['811', '812'], Incidencia::orderBy('externo_id')->pluck('externo_id')->all());

        // Repetir no duplica nada
        $r = app(IncidenciasExternas::class)->sincronizarEmpleado($this->empleado, now(), now());
        $this->assertSame(0, $r['creadas']);
        $this->assertSame(2, $r['sin_cambios']);
        $this->assertSame(2, Incidencia::count());
        $this->assertSame(1, TipoIncidencia::count());
    }

    public function test_usa_el_tipo_existente_sin_importar_mayusculas_ni_acentos(): void
    {
        $tipo = TipoIncidencia::create(['clave' => 'SDM', 'categoria' => 'permiso', 'nombre' => 'SABADO DEL MES', 'color' => '#000000']);
        Http::fake([self::URL.'*' => Http::response($this->respuesta())]);

        $r = app(IncidenciasExternas::class)->sincronizarEmpleado($this->empleado, now(), now());

        $this->assertSame([], $r['tipos_nuevos']);
        $this->assertSame(1, TipoIncidencia::count());
        $this->assertSame(2, Incidencia::where('tipo_incidencia_id', $tipo->id)->count());
    }

    public function test_si_la_cancelan_se_quita_y_regresa_la_falta(): void
    {
        Http::fakeSequence(self::URL.'*')->push($this->respuesta())->push($this->respuesta('rejected'));
        $api = app(IncidenciasExternas::class);

        $api->sincronizarEmpleado($this->empleado, now(), now());
        $this->assertSame('justificada', $this->estatus('2026-12-05'));

        $r = $api->sincronizarEmpleado($this->empleado, now(), now());
        $this->assertSame(1, $r['canceladas']);
        $this->assertNull(Incidencia::where('externo_id', '811')->first());
        $this->assertSame('falta', $this->estatus('2026-12-05'));
    }

    public function test_recorre_todas_las_paginas(): void
    {
        Http::fakeSequence(self::URL.'*')
            ->push($this->respuesta('approved', true, 1))
            ->push(['data' => [['folio' => 900, 'empleado' => 'EXT-0021', 'tipo' => 'Vacaciones', 'tipo_nombre' => 'Vacaciones', 'estado' => 'approved', 'fecha_inicio' => '2026-12-07', 'fecha_fin' => '2026-12-09']], 'meta' => ['pagina' => 2, 'hay_mas' => false]]);

        $r = app(IncidenciasExternas::class)->sincronizarEmpleado($this->empleado, now(), now());

        Http::assertSentCount(2);
        Http::assertSent(fn (Request $req) => $req['pagina'] == 2);
        $this->assertSame(3, $r['creadas']);
    }

    public function test_token_rechazado_se_reporta_sin_registrar_nada(): void
    {
        Http::fake([self::URL.'*' => Http::response(['message' => 'Unauthenticated.'], 401)]);

        $r = app(IncidenciasExternas::class)->sincronizarFaltasYRetardos(now(), now());

        $this->assertStringContainsString('rechazó el token', $r['errores'][0]);
        $this->assertSame(0, Incidencia::count());
        $this->assertSame('falta', $this->estatus('2026-12-05'));
    }

    public function test_solo_consulta_empleados_con_falta_o_retardo(): void
    {
        Asistencia::where('empleado_id', $this->empleado->id)->update(['estatus' => 'asistencia']);
        Http::fake();

        $r = app(IncidenciasExternas::class)->sincronizarFaltasYRetardos(now(), now());

        Http::assertNothingSent();
        $this->assertSame(0, $r['empleados']);
    }

    public function test_boton_del_registro_del_empleado(): void
    {
        Http::fake([self::URL.'*' => Http::response($this->respuesta())]);
        $admin = User::create(['name' => 'Admin', 'email' => 'a@a.com', 'password' => 'x', 'activo' => true]);
        $admin->assignRole(Role::create(['name' => 'Administrador', 'guard_name' => 'web']));

        $this->actingAs($admin)->get(route('empleados.show', $this->empleado).'?desde=2026-12-01&hasta=2026-12-05')
            ->assertOk()->assertSee(route('empleados.incidencias-api', $this->empleado), false);

        $this->actingAs($admin)->from(route('empleados.show', $this->empleado))
            ->post(route('empleados.incidencias-api', $this->empleado), ['fecha' => '2026-12-05'])
            ->assertRedirect(route('empleados.show', $this->empleado))
            ->assertSessionHas('ok', fn ($m) => str_contains($m, '2 nuevas') && str_contains($m, 'Estatus del 05/12/2026: Sábado del mes'));

        $this->assertSame('justificada', $this->estatus('2026-12-05'));
    }

    public function test_comando_sin_configuracion(): void
    {
        config(['services.incidencias_api.token' => '']);
        $this->artisan('incidencias:sincronizar')->assertFailed();
    }
}
