<?php

namespace Tests\Feature;

use Tests\Concerns\TablasSides;
use Tests\TestCase;

/** El manual de usuario en PDF se descarga desde la entrada y desde el menú, sin ningún permiso. */
class ManualUsuarioTest extends TestCase
{
    use TablasSides;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->crearTablasSides();
        $this->crearTablasPedidos();
        $this->crearCfg(['codisb' => 'SIDES', 'nombre' => 'SIDES']);
    }

    public function test_el_pdf_del_manual_existe(): void
    {
        $this->assertFileExists(public_path('manual/Manual_SIDES_v2.pdf'));
    }

    public function test_la_entrada_ofrece_descargar_el_manual(): void
    {
        $this->get('/login')->assertOk()
            ->assertSee('Primera vez en SIDES')
            ->assertSee('manual/Manual_SIDES_v2.pdf');
    }

    public function test_cualquier_usuario_ve_el_manual_en_el_menu(): void
    {
        $operario = $this->crearUsuario(['email' => 'op@example.com', 'codisb' => 'SIDES', 'activarPicking' => 1]);

        $this->actingAs($operario)->get('/home')->assertOk()
            ->assertSee('Manual de usuario')
            ->assertSee('manual/Manual_SIDES_v2.pdf');
    }
}
