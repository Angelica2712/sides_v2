<?php

namespace Tests\Feature;

use App\Models\Sides\SidesPedrenOperacion;
use App\Models\Sides\SidesRutaSalida;
use App\Models\Sides\SidesUsers;
use Illuminate\Support\Carbon;
use Tests\Concerns\TablasSides;
use Tests\TestCase;

class SalidasRutaTest extends TestCase
{
    use TablasSides;

    private SidesUsers $encargado;

    private SidesUsers $operario;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->crearTablasSides();
        $this->crearTablasPedidos();
        // Miércoles 2026-11-25 (ISO dayOfWeekIso = 3; mañana = Jueves 4; Viernes = 5).
        Carbon::setTestNow('2026-11-25 10:00:00');

        $this->crearCfg();

        $this->encargado = $this->crearUsuario([
            'name' => 'Carlos Encargado',
            'email' => 'encargado@example.com',
            'activarConfig' => 1,
            'activarPicking' => 1,
            'activarPacking' => 1,
            'activarMonitor' => 1,
        ]);
        $this->operario = $this->crearUsuario([
            'name' => 'Ana Operaria',
            'email' => 'operaria@example.com',
            'activarPicking' => 1,
            'activarPacking' => 1,
            'activarMonitor' => 1,
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_solo_quien_tiene_configuracion_puede_programar_salidas(): void
    {
        $this->actingAs($this->operario)->get('/configuracion/salidas-rutas')->assertForbidden();
        $this->actingAs($this->operario)->put('/configuracion/salidas-rutas', ['rutas' => []])->assertForbidden();
        $this->actingAs($this->operario)->post('/configuracion/salidas-rutas', ['ruta' => 'MERIDA', 'dias' => [4]])->assertForbidden();

        // El operario no ve el botón de configurar en Picking ni en Alcabala de packing.
        $this->actingAs($this->operario)->get('/picking')->assertOk()->assertDontSee('Salidas por ruta');
        $this->actingAs($this->operario)->get('/retenidos')->assertOk()->assertDontSee('Salidas por ruta');

        // El encargado sí accede y ve el botón en ambos módulos.
        $this->actingAs($this->encargado)->get('/picking')->assertOk()->assertSee('Salidas por ruta');
        $this->actingAs($this->encargado)->get('/retenidos')->assertOk()->assertSee('Salidas por ruta');
        $this->actingAs($this->encargado)->get('/configuracion/salidas-rutas')->assertOk()->assertSee('Salidas por ruta');
    }

    public function test_programar_dias_fijos_y_fecha_puntual_con_vencimiento_automatico(): void
    {
        // Agregar ruta por nombre con días fijos (Mar y Jue) y sin fecha puntual.
        $this->actingAs($this->encargado)
            ->post('/configuracion/salidas-rutas', [
                'ruta' => 'Mérida',
                'dias' => [2, 4],
                'volver' => 'picking',
            ])
            ->assertRedirect(route('salidas.index', ['volver' => 'picking']));

        // Hoy es Miércoles (3), así que Mérida (Mar=2, Jue=4) sale mañana (Jueves 26/11).
        $this->crearPedido(['id' => 101, 'estado' => 'RECIBIDO', 'ruta' => 'MERIDA', 'nomcli' => 'FARMACIA ANDINA']);

        $this->actingAs($this->operario)->get('/picking')
            ->assertOk()
            ->assertSee('Sale mañana');

        // Fecha puntual sobreescribe los días fijos: si se adelanta Mérida para hoy (2026-11-25), sale hoy.
        $this->actingAs($this->encargado)
            ->put('/configuracion/salidas-rutas', [
                'rutas' => [
                    ['ruta' => 'Mérida', 'dias' => [2, 4], 'fecha_puntual' => '2026-11-25'],
                ],
                'volver' => 'picking',
            ])
            ->assertRedirect(route('salidas.index', ['volver' => 'picking']));

        $this->actingAs($this->operario)->get('/picking')
            ->assertOk()
            ->assertSee('Sale hoy');

        // Al día siguiente (Jueves 2026-11-26), la fecha puntual del 25 ya expiró y vuelven a regir los días fijos (Jueves = 4 -> Sale hoy).
        Carbon::setTestNow('2026-11-26 09:00:00');
        $this->actingAs($this->operario)->get('/picking')->assertOk()->assertSee('Sale hoy');

        // El Viernes 2026-11-27, próxima salida según días fijos [2,4] es Martes 01/12.
        Carbon::setTestNow('2026-11-27 09:00:00');
        $this->actingAs($this->operario)->get('/picking')->assertOk()->assertSee('Sale Mar 01/12');
    }

    public function test_picking_y_batch_ordenan_por_prioridad_y_filtran_por_dia(): void
    {
        // Hoy = Miércoles (3).
        SidesRutaSalida::query()->create(['codisb' => '505094939', 'ruta' => 'CARACAS', 'dias_semana' => [3]]);
        SidesRutaSalida::query()->create(['codisb' => '505094939', 'ruta' => 'MERIDA', 'dias_semana' => [4]]);
        SidesRutaSalida::query()->create(['codisb' => '505094939', 'ruta' => 'VALENCIA', 'dias_semana' => [5]]);

        // Aunque el más antiguo es SIN RUTA y el más nuevo es CARACAS (hoy), debe quedar: Hoy -> Mañana -> Viernes -> Sin programar.
        $this->crearPedido(['id' => 10, 'estado' => 'RECIBIDO', 'ruta' => 'ZULIA', 'nomcli' => 'CLI SIN PROGRAMAR', 'fecprocesado' => '2026-11-25 07:00:00']);
        $this->crearPedido(['id' => 11, 'estado' => 'RECIBIDO', 'ruta' => 'VALENCIA', 'nomcli' => 'CLI VIERNES', 'fecprocesado' => '2026-11-25 07:30:00']);
        $this->crearPedido(['id' => 12, 'estado' => 'RECIBIDO', 'ruta' => 'MERIDA', 'nomcli' => 'CLI MANANA', 'fecprocesado' => '2026-11-25 08:00:00']);
        $this->crearPedido(['id' => 13, 'estado' => 'RECIBIDO', 'ruta' => 'CARACAS', 'nomcli' => 'CLI HOY', 'fecprocesado' => '2026-11-25 09:00:00']);

        // Picking: orden automático por prioridad.
        $this->actingAs($this->operario)->get('/picking')
            ->assertOk()
            ->assertSeeInOrder(['CLI HOY', 'CLI MANANA', 'CLI VIERNES', 'CLI SIN PROGRAMAR'])
            ->assertSee('Sale hoy')
            ->assertSee('Sale mañana')
            ->assertSee('Sale Vie 27/11');

        // Picking: filtro "Salen mañana".
        $this->actingAs($this->operario)->get('/picking?salida=manana')
            ->assertOk()
            ->assertSee('CLI MANANA')
            ->assertDontSee('CLI HOY')
            ->assertDontSee('CLI VIERNES')
            ->assertDontSee('CLI SIN PROGRAMAR');

        // Batch Picking: mismo orden por prioridad y filtro "Salen hoy".
        $this->actingAs($this->operario)->get('/batch-picking')
            ->assertOk()
            ->assertSeeInOrder(['CLI HOY', 'CLI MANANA', 'CLI VIERNES', 'CLI SIN PROGRAMAR']);

        $this->actingAs($this->operario)->get('/batch-picking?salida=hoy')
            ->assertOk()
            ->assertSee('CLI HOY')
            ->assertDontSee('CLI MANANA');
    }

    public function test_packing_y_alcabala_de_packing_ordenan_y_filtran_por_dia_de_salida(): void
    {
        SidesRutaSalida::query()->create(['codisb' => '505094939', 'ruta' => 'CARACAS', 'dias_semana' => [3]]);
        SidesRutaSalida::query()->create(['codisb' => '505094939', 'ruta' => 'MERIDA', 'fecha_puntual' => '2026-11-26']);

        // Dos pedidos en cola de Packing.
        $this->crearPedido(['id' => 201, 'estado' => 'PACKING', 'codcli' => 'C1', 'nomcli' => 'PACK MANANA', 'ruta' => 'MERIDA', 'fecpacking' => '2026-11-25 08:00:00']);
        $this->crearPedido(['id' => 202, 'estado' => 'PACKING', 'codcli' => 'C2', 'nomcli' => 'PACK HOY', 'ruta' => 'CARACAS', 'fecpacking' => '2026-11-25 09:00:00']);
        $this->crearRenglon(201, 201, ['cantidad' => 2]);
        $this->crearRenglon(202, 202, ['cantidad' => 2]);
        SidesPedrenOperacion::query()->insert([
            ['id_pedido' => 201, 'item' => 201, 'codisb' => '505094939', 'cantdesp' => 2, 'chequeado' => 2],
            ['id_pedido' => 202, 'item' => 202, 'codisb' => '505094939', 'cantdesp' => 2, 'chequeado' => 2],
        ]);

        // Cola de Packing: Hoy primero.
        $this->actingAs($this->operario)->get('/packing')
            ->assertOk()
            ->assertSeeInOrder(['PACK HOY', 'PACK MANANA']);

        $this->actingAs($this->operario)->get('/packing?salida=manana')
            ->assertOk()
            ->assertSee('PACK MANANA')
            ->assertDontSee('PACK HOY');

        // Retenemos ambos en Alcabala de packing (primero el de mañana, luego el de hoy).
        $this->actingAs($this->operario)->get('/packing/201')->assertOk();
        $this->post('/packing/201/terminar', ['cantBultos' => '1', 'retener' => 1])->assertRedirect(route('packing.index'));

        $this->actingAs($this->operario)->get('/packing/202')->assertOk();
        $this->post('/packing/202/terminar', ['cantBultos' => '1', 'retener' => 1])->assertRedirect(route('packing.index'));

        // Alcabala de packing: Hoy aparece antes que Mañana, y los filtros separan cada día.
        $this->actingAs($this->operario)->get('/retenidos')
            ->assertOk()
            ->assertSeeInOrder(['PACK HOY', 'PACK MANANA'])
            ->assertSee('Sale hoy')
            ->assertSee('Sale mañana');

        $this->actingAs($this->operario)->get('/retenidos?salida=manana')
            ->assertOk()
            ->assertSee('PACK MANANA')
            ->assertDontSee('PACK HOY');
    }

    public function test_monitor_prioriza_filtra_y_aisla_por_sucursal(): void
    {
        SidesRutaSalida::query()->create(['codisb' => '505094939', 'ruta' => 'CARACAS', 'dias_semana' => [3]]);
        SidesRutaSalida::query()->create(['codisb' => '505094939', 'ruta' => 'MERIDA', 'dias_semana' => [4]]);
        // Otra sucursal con la misma ruta no debe afectar.
        SidesRutaSalida::query()->create(['codisb' => '999', 'ruta' => 'ZULIA', 'dias_semana' => [3]]);

        $this->crearPedido(['id' => 301, 'estado' => 'RECIBIDO', 'ruta' => 'ZULIA', 'nomcli' => 'MON OTRO', 'fecenviado' => '2026-11-25 07:00:00']);
        $this->crearPedido(['id' => 302, 'estado' => 'RECIBIDO', 'ruta' => 'MERIDA', 'nomcli' => 'MON MANANA', 'fecenviado' => '2026-11-25 08:00:00']);
        $this->crearPedido(['id' => 303, 'estado' => 'RECIBIDO', 'ruta' => 'CARACAS', 'nomcli' => 'MON HOY', 'fecenviado' => '2026-11-25 09:00:00']);

        $this->actingAs($this->operario)->get('/monitor')
            ->assertOk()
            ->assertSeeInOrder(['MON HOY', 'MON MANANA', 'MON OTRO']);

        // El fragmento AJAX del monitor también respeta ?salida=hoy.
        $this->actingAs($this->operario)->get('/monitor/contenido?salida=hoy')
            ->assertOk()
            ->assertSee('MON HOY')
            ->assertDontSee('MON MANANA')
            ->assertDontSee('MON OTRO');

        // Quitar días y fecha puntual borra la programación de la ruta.
        $this->actingAs($this->encargado)->put('/configuracion/salidas-rutas', [
            'rutas' => [
                ['ruta' => 'CARACAS', 'dias' => [], 'fecha_puntual' => ''],
                ['ruta' => 'MERIDA', 'dias' => [], 'fecha_puntual' => ''],
            ],
        ])->assertRedirect();

        $this->assertSame(0, SidesRutaSalida::query()->where('codisb', '505094939')->count());
        $this->assertSame(1, SidesRutaSalida::query()->where('codisb', '999')->count());
    }
}
