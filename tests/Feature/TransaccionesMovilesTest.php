<?php

namespace Tests\Feature;

use App\Models\Asistencia;
use App\Models\Checada;
use App\Models\Empleado;
use App\Models\Horario;
use App\Models\Sucursal;
use App\Models\User;
use App\Services\ImportadorTransaccionesMoviles;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class TransaccionesMovilesTest extends TestCase
{
    use RefreshDatabase;

    private Empleado $empleado;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-04 19:00');
        $h = Horario::create(['nombre' => 'Campo', 'tolerancia_minutos' => 10, 'minutos_para_falta' => 30, 'minutos_salida_temprana' => 1, 'minutos_salida_falta' => 60]);
        foreach (range(1, 7) as $d) $h->dias()->create(['dia_semana' => $d, 'laborable' => true, 'entrada' => '09:00', 'salida' => '18:00']);
        $suc = Sucursal::create(['nombre' => 'Milenio']);
        $this->empleado = Empleado::create(['numero_empleado' => '6605737952', 'nombre' => 'Jorge', 'horario_id' => $h->id, 'sucursal_id' => $suc->id, 'activo' => true]);
    }

    /** Arma un archivo con el mismo formato del reporte «Transacción móvil» de Hik-Connect. */
    private function archivo(array $filas): string
    {
        $wb = new Spreadsheet();
        $s = $wb->getActiveSheet();
        $s->setCellValue('A2', 'Transacción móvil')->mergeCells('A2:I2');
        $s->setCellValue('A3', 'Hora de exportación: 2026-12-04 18:52')->mergeCells('A3:I3');
        $s->fromArray(['Nombre', 'Apellido', 'ID', 'Departamento', 'Fecha', 'Tiempo', 'Día laborable', 'Ubicación', 'Observaciones'], null, 'A4');
        foreach ($filas as $i => $f) {
            $s->fromArray($f, null, 'A'.($i + 5));
            $s->setCellValueExplicit('C'.($i + 5), $f[2], \PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_STRING);
        }
        $ruta = tempnam(sys_get_temp_dir(), 'mov').'.xlsx';
        (new Xlsx($wb))->save($ruta);
        return $ruta;
    }

    private function fila(string $id, string $fecha, string $hora): array
    {
        return ['Jorge', 'Galván', $id, 'Milenio Motors', $fecha, $hora, 'Viernes', 'Avenida Periférico Poniente', '--'];
    }

    public function test_importa_y_calcula_la_asistencia(): void
    {
        $ruta = $this->archivo([$this->fila('6605737952', '2026-12-04', '08:55'), $this->fila('6605737952', '2026-12-04', '18:41')]);
        $imp = app(ImportadorTransaccionesMoviles::class);

        $r = $imp->importar($ruta, true); // validar sin guardar
        $this->assertSame(2, $r['resumen']['creada']);
        $this->assertSame(0, Checada::count());

        $r = $imp->importar($ruta, false);
        $this->assertSame(2, $r['resumen']['creada']);
        $c = Checada::orderBy('fecha_hora')->first();
        $this->assertNull($c->device_id);
        $this->assertSame('movil', $c->origen);
        $this->assertSame($this->empleado->id, $c->empleado_id);
        $this->assertSame('Avenida Periférico Poniente', $c->ubicacion);
        $this->assertSame('App móvil', $c->equipo_nombre);

        $a = Asistencia::where('empleado_id', $this->empleado->id)->where('fecha', '2026-12-04')->first();
        $this->assertSame('asistencia', $a->estatus);
        $this->assertSame('08:55', $a->entrada->format('H:i'));
        $this->assertSame('18:41', $a->salida->format('H:i'));

        // Volver a subir el mismo archivo no duplica
        $r = $imp->importar($ruta, false);
        $this->assertSame(2, $r['resumen']['duplicada']);
        $this->assertSame(2, Checada::count());
    }

    public function test_errores_y_empleado_no_registrado(): void
    {
        $ruta = $this->archivo([
            $this->fila('9999999999', '2026-12-04', '09:00'),
            $this->fila('6605737952', '2026-13-40', '09:00'),
            $this->fila('6605737952', '2026-12-04', '25:99'),
            $this->fila('', '2026-12-04', '09:00'),
            $this->fila('6605737952', '2026-12-31', '09:00'),
        ]);

        $r = app(ImportadorTransaccionesMoviles::class)->importar($ruta, false);

        $this->assertSame(1, $r['resumen']['creada']);
        $this->assertSame(4, $r['resumen']['error']);
        $this->assertStringContainsString('no existe en el catálogo', $r['filas'][0]['mensajes'][0]);
        $this->assertNull(Checada::first()->empleado_id);

        // Al dar de alta al empleado, su checada móvil se liga sola
        $nuevo = Empleado::create(['numero_empleado' => '9999999999', 'nombre' => 'Nuevo', 'activo' => true]);
        $this->assertSame($nuevo->id, Checada::first()->empleado_id);
    }

    public function test_archivo_sin_columnas_esperadas(): void
    {
        $wb = new Spreadsheet();
        $wb->getActiveSheet()->fromArray(['Hola', 'Mundo'], null, 'A1');
        $ruta = tempnam(sys_get_temp_dir(), 'mal').'.xlsx';
        (new Xlsx($wb))->save($ruta);

        $this->expectExceptionMessage('No se encontraron las columnas ID, Fecha y Tiempo');
        app(ImportadorTransaccionesMoviles::class)->importar($ruta, false);
    }

    public function test_pantalla_y_filtro_por_sucursal(): void
    {
        $admin = User::create(['name' => 'A', 'email' => 'a@a.com', 'password' => 'x', 'activo' => true]);
        $admin->assignRole(Role::create(['name' => 'Administrador', 'guard_name' => 'web']));
        $ruta = $this->archivo([$this->fila('6605737952', '2026-12-04', '08:55')]);

        $this->actingAs($admin)->get(route('checadas.movil'))->assertOk();
        $this->actingAs($admin)->post(route('checadas.movil.procesar'), [
            'accion' => 'importar', 'archivo' => new UploadedFile($ruta, 'Transacción móvil.xlsx', null, null, true),
        ])->assertRedirect(route('checadas.movil'))->assertSessionHas('ok');
        $this->assertSame(1, Checada::where('origen', 'movil')->count());

        // Aparece al consultar la sucursal del empleado y con el filtro de origen
        $this->assertSame(1, Checada::deSucursal($this->empleado->sucursal_id)->count());
        $this->assertSame(0, Checada::deSucursal(Sucursal::create(['nombre' => 'Otra'])->id)->count());
        $this->actingAs($admin)->get(route('checadas.index', ['desde' => '2026-12-04', 'origen' => 'movil']))
            ->assertOk()->assertSee('App móvil')->assertSee('Avenida Periférico Poniente');
    }
}
