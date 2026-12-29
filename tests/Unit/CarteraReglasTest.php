<?php

namespace Tests\Unit;

use App\Services\Salud360\CarteraReglas;
use PHPUnit\Framework\TestCase;

/**
 * La cartera del médico en `GET pacientes?desde=&limite=` (la lista de pacientes de la app): qué página se pide y si
 * quedan más. Pura, sin base de datos.
 */
class CarteraReglasTest extends TestCase
{
    public function testPorDefectoArrancaEnCeroConPaginasDe300()
    {
        $this->assertSame(['desde' => 0, 'limite' => 300], CarteraReglas::pagina(null, null));
        $this->assertSame(['desde' => 0, 'limite' => 300], CarteraReglas::pagina('', ''));
    }

    public function testRespetaLoPedidoDentroDelTope()
    {
        $this->assertSame(['desde' => 600, 'limite' => 300], CarteraReglas::pagina('600', '300'));
        $this->assertSame(['desde' => 10, 'limite' => 2], CarteraReglas::pagina(10, 2));
    }

    public function testNuncaMasDe300PorPagina()
    {
        $this->assertSame(300, CarteraReglas::pagina(0, '5000')['limite']);
    }

    public function testValoresQueNoSirvenVuelvenAlPorDefecto()
    {
        $this->assertSame(['desde' => 0, 'limite' => 300], CarteraReglas::pagina('-5', '0'));
        $this->assertSame(['desde' => 0, 'limite' => 300], CarteraReglas::pagina('abc', '1.5'));
        $this->assertSame(['desde' => 0, 'limite' => 300], CarteraReglas::pagina(['x'], -1));
    }

    public function testHayMasEsUnNumeroComoLoLeeLaApp()
    {
        $this->assertSame(1, CarteraReglas::hayMas(0, 300, 301));
        $this->assertSame(0, CarteraReglas::hayMas(300, 1, 301));
        $this->assertSame(0, CarteraReglas::hayMas(0, 0, 0));
        $this->assertSame(0, CarteraReglas::hayMas(900, 0, 10), 'pidiendo de más');
    }
}
