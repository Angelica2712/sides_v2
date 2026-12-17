<?php

namespace Tests\Feature;

use App\Models\Sides\SidesCfg;
use App\Models\Sides\SidesModuloSucursal;
use App\Models\Sides\SidesUsers;
use Tests\Concerns\TablasSides;
use Tests\TestCase;

class AdminTest extends TestCase
{
    use TablasSides;

    private SidesUsers $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->crearTablasSides();
        $this->crearTablasPedidos();

        $this->crearCfg(['codisb' => 'SIDES', 'nombre' => 'SIDES', 'procAlcabalaPicking' => 1]);
        $this->admin = $this->crearUsuario(['name' => 'Admin', 'email' => 'admin@example.com', 'codisb' => 'SIDES', 'esAdmin' => 1, 'activarPicking' => 1]);
    }

    private function modulosDe(string $codisb): array
    {
        return SidesModuloSucursal::query()->where('codisb', $codisb)->where('activo', 1)->orderBy('modulo')->pluck('modulo')->all();
    }

    public function test_solo_el_administrador_entra_y_ve_administracion_en_el_menu(): void
    {
        $operario = $this->crearUsuario(['email' => 'op@example.com', 'codisb' => 'SIDES', 'activarPicking' => 1, 'activarConfig' => 1]);

        $this->actingAs($operario)->get('/admin')->assertForbidden();
        $this->actingAs($operario)->get('/home')->assertDontSee('Administración');

        $this->actingAs($this->admin)->get('/home')->assertSee('Administración');
        $this->get('/admin')->assertOk()->assertSee('Droguerías')->assertSee('Código SIDES');
        $this->get('/admin/droguerias/SIDES')->assertOk()->assertSee('Tamaño de la etiqueta')->assertSee('Imprimir las etiquetas al terminar Packing');
    }

    public function test_crear_drogueria_con_sus_modulos(): void
    {
        $this->actingAs($this->admin)->post('/admin/droguerias', [
            'codisb' => 'DROGA1',
            'nombre' => 'Droguería Uno',
            'modulos' => ['etiquetas', 'guias', 'rutas', 'inventado'],
            'activarPacking' => '1',
            'procAlcabalaPicking' => '1',
            'formatoPersEtiq' => 'rptetiqueta10x7',
            'activar_etiqueta_packing' => '1',
            'activarImpTicket' => '1',
        ])->assertRedirect(route('admin.edit', 'DROGA1'))
            ->assertSessionHas('mensaje', 'Droguería Droguería Uno creada. Ahora crea su usuario encargado para que pueda entrar.');

        $drogueria = SidesCfg::query()->find('DROGA1');
        $this->assertSame(['Droguería Uno', 1, 0], [$drogueria->nombre, (int) $drogueria->activarPacking, (int) $drogueria->procAlcabalaPicking]);
        $this->assertSame(['etiquetas', 'guias', 'rutas'], $this->modulosDe('DROGA1'));
        $this->assertSame(
            ['rptetiqueta10x7', 1, 1, 1, 0],
            [$drogueria->formatoPersEtiq, (int) $drogueria->activarEtiPacking, (int) $drogueria->activar_etiqueta_packing, (int) $drogueria->activarImpTicket, (int) $drogueria->mostrarEntrega]
        );

        $this->post('/admin/droguerias', ['codisb' => 'DROGA2', 'nombre' => 'Dos', 'formatoPersEtiq' => 'gigante'])
            ->assertSessionHasErrors(['formatoPersEtiq' => 'Elige un tamaño de etiqueta de la lista.']);

        $this->post('/admin/droguerias', ['codisb' => 'DROGA2', 'nombre' => 'Dos', 'formatoPersEtiq' => 'personalizado', 'etiquetaAncho' => '10', 'ticketAncho' => '500'])
            ->assertSessionHasErrors([
                'etiquetaAncho' => 'El ancho de la etiqueta debe ser un número entero entre 25 y 300 mm.',
                'etiquetaAlto' => 'Escribe el alto de la etiqueta en milímetros.',
                'ticketAncho' => 'El ancho del ticket debe ser un número entero entre 40 y 120 mm.',
            ]);

        $this->post('/admin/droguerias', ['codisb' => 'DROGA1', 'nombre' => 'Repetida'])
            ->assertSessionHasErrors(['codisb' => 'Ya existe una droguería con ese código.']);
    }

    public function test_etiqueta_a_medida_y_ancho_del_ticket(): void
    {
        $this->actingAs($this->admin)->put('/admin/droguerias/SIDES', [
            'nombre' => 'SIDES',
            'modulos' => ['etiquetas'],
            'formatoPersEtiq' => 'personalizado',
            'etiquetaAncho' => '120',
            'etiquetaAlto' => '75',
            'ticketAncho' => '58',
        ])->assertRedirect(route('admin.index'));

        $drogueria = SidesCfg::query()->find('SIDES');
        $this->assertSame(['personalizado', 120, 75, 58], [$drogueria->formatoPersEtiq, (int) $drogueria->etiquetaAncho, (int) $drogueria->etiquetaAlto, (int) $drogueria->ticketAncho]);

        // Al volver a un tamaño de la lista se borran las medidas; el ticket vacío vuelve al ancho de siempre.
        $this->put('/admin/droguerias/SIDES', ['nombre' => 'SIDES', 'modulos' => ['etiquetas'], 'formatoPersEtiq' => 'rptetiqueta15x10', 'ticketAncho' => ''])
            ->assertRedirect(route('admin.index'));

        $drogueria->refresh();
        $this->assertSame(['rptetiqueta15x10', null, null, null], [$drogueria->formatoPersEtiq, $drogueria->etiquetaAncho, $drogueria->etiquetaAlto, $drogueria->ticketAncho]);
    }

    public function test_orientacion_de_la_etiqueta(): void
    {
        $this->actingAs($this->admin)->put('/admin/droguerias/SIDES', ['nombre' => 'SIDES', 'modulos' => ['etiquetas'], 'etiquetaOrientacion' => 'vertical'])
            ->assertRedirect(route('admin.index'));
        $this->assertSame('vertical', SidesCfg::query()->find('SIDES')->etiquetaOrientacion);
        $this->assertMatchesRegularExpression('/value="vertical"\s+checked/', $this->get('/admin/droguerias/SIDES')->getContent());

        $this->put('/admin/droguerias/SIDES', ['nombre' => 'SIDES', 'modulos' => ['etiquetas'], 'etiquetaOrientacion' => 'diagonal'])
            ->assertSessionHasErrors(['etiquetaOrientacion' => 'Elige si la etiqueta va horizontal o vertical.']);
    }

    public function test_apagar_batch_picking_lo_quita_del_menu_de_la_drogueria(): void
    {
        $operario = $this->crearUsuario(['email' => 'op@example.com', 'codisb' => 'SIDES', 'activarPicking' => 1]);
        $this->actingAs($operario)->get('/batch-picking')->assertOk();

        $this->actingAs($this->admin)->put('/admin/droguerias/SIDES', [
            'nombre' => 'SIDES',
            'modulos' => ['etiquetas'],
            'activarPacking' => '1',
            'procAlcabalaPicking' => '1',
        ])->assertRedirect(route('admin.index'));

        $this->assertSame(['etiquetas'], $this->modulosDe('SIDES'));
        // Sin Batch Picking los pedidos no pueden llegar en espera.
        $this->assertSame(0, (int) SidesCfg::query()->find('SIDES')->procAlcabalaPicking);

        $operario = SidesUsers::query()->find($operario->id);
        $this->actingAs($operario)->get('/batch-picking')->assertForbidden();
        $this->get('/home')->assertDontSee('Batch Picking');
    }

    public function test_no_se_apaga_batch_picking_con_pedidos_en_espera(): void
    {
        $this->crearPedido(['id' => 40, 'estado' => 'ALCABALA', 'codisb' => 'SIDES']);

        $this->actingAs($this->admin)->from('/admin/droguerias/SIDES')->put('/admin/droguerias/SIDES', [
            'nombre' => 'SIDES',
            'modulos' => [],
            'activarPacking' => '1',
        ])->assertRedirect('/admin/droguerias/SIDES')
            ->assertSessionHasErrors(['modulos' => 'No se puede desactivar Batch Picking: la droguería tiene 1 pedidos en espera y 0 lotes en curso. Libéralos o termina los lotes primero.']);

        $this->assertContains('batch', $this->modulosDe('SIDES'));
    }
}
