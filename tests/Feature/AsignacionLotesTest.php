<?php

namespace Tests\Feature;

use App\Models\Seped\Pedido;
use App\Models\Sides\SidesPedrenOperacion;
use App\Models\Sides\SidesUsers;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\TablasSides;
use Tests\TestCase;

/**
 * El lote se decide en el picking, en el orden en que se arman los pedidos: lote A con 10
 * y B con 30, y 4 pedidos de 10 a los que SEPED les puso a todos el lote A.
 */
class AsignacionLotesTest extends TestCase
{
    use TablasSides;

    private SidesUsers $operario;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->crearTablasSides();
        $this->crearTablasPedidos();
        Carbon::setTestNow('2026-09-15 10:00:00');

        $this->crearCfg();
        $this->operario = $this->crearUsuario(['name' => 'Ana', 'email' => 'ana@example.com', 'activarPicking' => 1, 'activarPacking' => 1]);

        DB::table('lotes')->insert([
            ['codpadre' => 'P1', 'lote' => 'B', 'feclote' => '2029-01-01 00:00:00', 'deposito' => '01', 'cantidad' => 30, 'codisb' => '505094939'],
            ['codpadre' => 'P1', 'lote' => 'A', 'feclote' => '2027-01-01 00:00:00', 'deposito' => '01', 'cantidad' => 10, 'codisb' => '505094939'],
            ['codpadre' => 'P1', 'lote' => 'V', 'feclote' => '2026-01-01 00:00:00', 'deposito' => '01', 'cantidad' => 99, 'codisb' => '505094939'],
        ]);

        foreach ([1, 2, 3, 4] as $id) {
            $this->crearPedido(['id' => $id, 'estado' => 'RECIBIDO', 'fecha' => "2026-09-1{$id} 08:00:00"]);
            $this->crearRenglon($id, 1, ['codprod' => 'P1', 'cantidad' => 10, 'lote' => 'A', 'feclote' => '2027-01-01 00:00:00']);
        }
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function pickear(int $pedido, int $cantidad): array
    {
        $this->actingAs($this->operario)->post("/picking/{$pedido}/tomar", ['recipiente' => 'C1']);

        $lotes = $this->postJson("/picking/{$pedido}/cantidad", ['item' => 1, 'cantidad' => $cantidad])->assertOk()->json('lotes');
        $this->post("/picking/{$pedido}/terminar");

        return array_map(fn (array $l) => [$l['lote'], $l['cantidad']], $lotes);
    }

    public function test_el_pedido_que_se_arma_primero_se_lleva_el_lote_que_vence_primero(): void
    {
        // Se arma primero el de hoy (4) aunque el 1 llegó antes: el 4 se lleva el A.
        $this->assertSame([['A', 10]], $this->pickear(4, 10));
        $this->assertSame([['B', 10]], $this->pickear(1, 10));
        $this->assertSame([['B', 10]], $this->pickear(2, 10));

        $renglon = SidesPedrenOperacion::query()->where('id_pedido', 1)->where('item', 1)->first();
        $this->assertSame(['B', '2029-01-01 00:00:00'], [$renglon->lote, $renglon->feclote]);
        // pedren de SEPED no se toca.
        $this->assertSame('A', DB::table('pedren')->where('id', 1)->value('lote'));
    }

    public function test_un_renglon_se_reparte_en_dos_lotes_si_uno_no_alcanza(): void
    {
        $this->assertSame([['A', 6]], $this->pickear(1, 6));

        $this->assertSame([['A', 4], ['B', 6]], $this->pickear(2, 10));
        $this->assertSame(1, (int) SidesPedrenOperacion::query()->where('id_pedido', 2)->value('alertalote'));
    }

    public function test_la_pantalla_sugiere_el_lote_libre_antes_de_pickear(): void
    {
        $this->pickear(1, 10);
        $this->actingAs($this->operario)->post('/picking/2/tomar', ['recipiente' => 'C1']);

        $this->get('/picking/2')->assertOk()->assertViewHas('renglones', fn (array $renglones) => $renglones[0]['lotes'] === [
            ['lote' => 'B', 'vence' => '2029-01-01', 'deposito' => '01', 'cantidad' => 10],
        ]);
    }

    public function test_volver_a_guardar_conserva_el_lote_y_reducir_devuelve_unidades(): void
    {
        $this->actingAs($this->operario)->post('/picking/1/tomar', ['recipiente' => 'C1']);
        $this->postJson('/picking/1/cantidad', ['item' => 1, 'cantidad' => 10]);
        $this->postJson('/picking/1/cantidad', ['item' => 1, 'cantidad' => 4])->assertJson(['lotes' => [['lote' => 'A', 'cantidad' => 4]]]);
        $this->post('/picking/1/terminar');

        // Quedan 6 libres del A.
        $this->assertSame([['A', 6], ['B', 4]], $this->pickear(2, 10));
    }

    public function test_pedidos_facturados_anulados_o_sin_unidades_no_comprometen(): void
    {
        $this->pickear(1, 10);
        Pedido::query()->whereKey(1)->update(['estado' => 'ANULADO']);
        $this->assertSame([['A', 10]], $this->pickear(2, 10));

        // Facturado: la existencia del ERP ya descontó esas unidades.
        Pedido::query()->whereKey(2)->update(['estado' => 'FACTURADO']);
        DB::table('lotes')->where('lote', 'A')->update(['cantidad' => 0]);
        $this->assertSame([['B', 10]], $this->pickear(3, 10));
    }

    public function test_sin_existencia_suficiente_lo_que_falta_queda_en_el_ultimo_lote_con_alerta(): void
    {
        DB::table('lotes')->where('lote', 'B')->update(['cantidad' => 3]);

        DB::table('pedren')->where('id', 1)->update(['cantidad' => 15]);

        // El lote V está vencido: no se asigna aunque tenga existencia.
        $this->assertSame([['A', 10], ['B', 5]], $this->pickear(1, 15));
        $this->assertSame(1, (int) SidesPedrenOperacion::query()->where('id_pedido', 1)->value('alertalote'));
    }

    public function test_sin_tabla_de_lotes_usa_la_foto_de_listalote_del_pedido(): void
    {
        DB::table('lotes')->delete();
        DB::table('pedren')->update(['listalote' => 'A_2027-01-01_10_01_P1;B_2029-01-01_30_01_P1;']);

        $this->assertSame([['A', 10]], $this->pickear(1, 10));
        $this->assertSame([['B', 10]], $this->pickear(2, 10));
    }

    public function test_el_siad_recibe_el_reparto_en_lotesdesp(): void
    {
        config(['siad.tokens' => ['token-de-prueba']]);
        DB::table('sides_cfg')->update(['activarPacking' => 0]);
        $this->pickear(1, 6);
        $this->pickear(2, 10);

        $renglon = $this->getJson('/api/siad/token-de-prueba/get_pedido?codisb=505094939&estado=PEND-FACTURA')
            ->assertOk()->json('0.pedren.0');

        $this->assertSame('A', $renglon['lote']);
        $this->assertSame('A_2027-01-01_4_01_P1;B_2029-01-01_6_01_P1;', $renglon['lotesdesp']);
    }
}
