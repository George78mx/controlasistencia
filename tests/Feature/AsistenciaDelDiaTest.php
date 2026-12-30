<?php

namespace Tests\Feature;

use App\Models\Asistencia;
use App\Models\Checada;
use App\Models\Empleado;
use App\Models\Horario;
use App\Models\Incidencia;
use App\Models\Sucursal;
use App\Models\TipoIncidencia;
use App\Models\User;
use App\Services\AsistenciaDelDia;
use App\Services\CalculadoraAsistencia;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class AsistenciaDelDiaTest extends TestCase
{
    use RefreshDatabase;

    private Horario $horario;
    private Sucursal $sucursal;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-30 12:00'); // miércoles
        $this->horario = Horario::create(['nombre' => 'L-V', 'tolerancia_minutos' => 10, 'minutos_para_falta' => 30, 'minutos_salida_temprana' => 1, 'minutos_salida_falta' => 60]);
        foreach (range(1, 7) as $d) $this->horario->dias()->create(['dia_semana' => $d, 'laborable' => $d <= 5, 'entrada' => '09:00', 'salida' => '18:00']);
        $this->sucursal = Sucursal::create(['nombre' => 'Centro']);
    }

    private function empleado(string $numero, array $extra = []): Empleado
    {
        return Empleado::create($extra + ['numero_empleado' => $numero, 'nombre' => "Emp$numero", 'horario_id' => $this->horario->id, 'activo' => true]);
    }

    private function checar(Empleado $e, string ...$horas): void
    {
        foreach ($horas as $h) Checada::create(['numero_empleado' => $e->numero_empleado, 'empleado_id' => $e->id, 'fecha_hora' => $h, 'origen' => 'movil']);
    }

    private function justificar(Empleado $e, string $fecha): void
    {
        $tipo = TipoIncidencia::firstOrCreate(['clave' => 'SAB'], ['nombre' => 'Sábado del mes', 'color' => '#000000']);
        Incidencia::create(['empleado_id' => $e->id, 'tipo_incidencia_id' => $tipo->id, 'fecha_inicio' => $fecha, 'fecha_fin' => $fecha, 'folio' => '811']);
    }

    /** @return array<string,string> número de empleado => estatus */
    private function estatus(string $fecha, ?int $suc = null): array
    {
        return app(AsistenciaDelDia::class)->obtener(Carbon::parse($fecha), $suc)
            ->mapWithKeys(fn ($a) => ['e'.$a->empleado->numero_empleado => $a->estatus])->sortKeys()->all();
    }

    public function test_dia_pasado_muestra_a_todos_sin_guardar_nada(): void
    {
        $calculado = $this->empleado('1');
        $this->empleado('2');
        $justificado = $this->empleado('3');
        $conChecadas = $this->empleado('4');
        $this->checar($calculado, '2026-12-28 09:00', '2026-12-28 18:00');
        $this->checar($conChecadas, '2026-12-28 09:20', '2026-12-28 18:05');
        $this->justificar($justificado, '2026-12-28');
        app(CalculadoraAsistencia::class)->calcularDia($calculado->fresh(), Carbon::parse('2026-12-28'));

        $this->assertSame(['e1' => 'asistencia', 'e2' => 'falta', 'e3' => 'justificada', 'e4' => 'retardo'], $this->estatus('2026-12-28'));
        $this->assertSame(1, Asistencia::count());
    }

    public function test_fecha_futura_muestra_incidencias_descansos_y_pendientes(): void
    {
        $this->empleado('1');
        $this->justificar($this->empleado('2'), '2026-12-31');

        $this->assertSame(['e1' => 'pendiente', 'e2' => 'justificada'], $this->estatus('2026-12-31'));
        $this->assertSame(['e1' => 'descanso', 'e2' => 'descanso'], $this->estatus('2027-01-02'));
        $this->assertSame(0, Asistencia::count());
    }

    public function test_antes_de_los_datos_no_se_afirma_falta(): void
    {
        $this->checar($this->empleado('1'), '2026-12-28 09:00');
        $this->assertSame(['e1' => 'sin_registro'], $this->estatus('2026-12-01'));
        $this->assertSame(['e1' => 'falta'], $this->estatus('2026-12-29'));
    }

    public function test_respeta_ingreso_baja_inactivos_y_sucursal(): void
    {
        $this->checar($this->empleado('1', ['sucursal_id' => $this->sucursal->id]), '2026-12-01 09:00');
        $this->empleado('2', ['fecha_ingreso' => '2026-12-29']);
        $this->empleado('3', ['activo' => false, 'fecha_baja' => '2026-12-28']);
        $this->empleado('4', ['activo' => false]);

        $this->assertSame(['e1', 'e3'], array_keys($this->estatus('2026-12-28')));
        $this->assertSame(['e1', 'e2'], array_keys($this->estatus('2026-12-29')));
        $this->assertSame(['e1'], array_keys($this->estatus('2026-12-29', $this->sucursal->id)));
    }

    public function test_pantalla_filtros_y_aviso(): void
    {
        $admin = User::create(['name' => 'A', 'email' => 'a@a.com', 'password' => 'x', 'activo' => true]);
        $admin->assignRole(Role::create(['name' => 'Administrador', 'guard_name' => 'web']));
        $this->checar($this->empleado('1'), '2026-12-28 09:00');
        $this->empleado('2');
        $this->justificar($this->empleado('3'), '2026-12-28');
        $this->actingAs($admin);

        $this->get(route('asistencia.index', ['fecha' => '2026-12-28']))->assertOk()
            ->assertSee('Todos 3')->assertSee('Emp2')->assertSee('Sábado del mes')->assertSee('folio 811')->assertSee('3 empleado(s) no tenían calculado');
        $this->get(route('asistencia.index', ['fecha' => '2026-12-28', 'estatus' => 'falta']))->assertOk()
            ->assertSee('Emp2')->assertDontSee('Emp3');
        $this->get(route('asistencia.index', ['fecha' => '2026-12-28', 'q' => 'Emp3']))->assertOk()
            ->assertSee('Emp3')->assertDontSee('Emp2');
        $this->get(route('asistencia.index', ['fecha' => '2026-12-31']))->assertOk()
            ->assertSee('Emp1')->assertDontSee('no tenían calculado');
        $this->assertSame(0, Asistencia::count());

        // Recalcular los guarda y el aviso desaparece
        $this->post(route('asistencia.recalcular'), ['desde' => '2026-12-28', 'hasta' => '2026-12-28']);
        $this->assertSame(3, Asistencia::count());
        $this->get(route('asistencia.index', ['fecha' => '2026-12-28']))->assertDontSee('no tenían calculado');
    }
}
