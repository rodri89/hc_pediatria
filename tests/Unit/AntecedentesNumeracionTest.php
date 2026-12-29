<?php

namespace Tests\Unit;

use App\Services\Salud360\AntecedentesReglas as R;
use PHPUnit\Framework\TestCase;

/**
 * Numeración de los ítems de antecedentes personales (spec 011 de Salud 360, T3): el número nuevo como el «Nuevo» de
 * la web (D10, RF-29) y el plan del script que repara la numeración (D6, D16, RF-38). Sin base de datos.
 *
 * Un ítem es un arreglo con lo que el script lee de la base: `id`, `numero`, `activo` (del ítem), `consulta_activo`
 * (0 borrada, 1 cerrada, 2 abierta), `internaciones` (1/0/2) e `internaciones_activas` (cuántas tiene).
 */
class AntecedentesNumeracionTest extends TestCase
{
    private static function item($id, $numero, $consultaActivo = 1, $activo = 1, $internaciones = 2, $activas = 0)
    {
        return [
            'id' => $id, 'numero' => $numero, 'activo' => $activo, 'consulta_activo' => $consultaActivo,
            'internaciones' => $internaciones, 'internaciones_activas' => $activas,
        ];
    }

    // ---------------------------------------------------------------- número nuevo (D10)

    public function testLaWebCuentaLosItemsActivosDeConsultasCerradas()
    {
        $items = [
            self::item(1, 1), self::item(2, 2),
            self::item(3, 0, 2),          // consulta abierta: no cuenta
            self::item(4, 3, 0),          // consulta borrada: no cuenta
            self::item(5, 4, 1, 0),       // ítem dado de baja: no cuenta
            self::item(6, 5, 1, 2),       // ítem sin confirmar (activo 2): no cuenta
        ];
        $this->assertSame(2, R::cantidadQueCuentaLaWeb($items));
        $this->assertSame(3, R::numeroNuevo($items));
    }

    public function testSinItemsElPrimeroEsElUno()
    {
        $this->assertSame(1, R::numeroNuevo([]));
    }

    public function testElNumeroNuevoNoMiraLosNumerosSoloLaCuentaComoLaWeb()
    {
        // 1, 2, 2, 5: la web cuenta 4 y da 5, aunque el 5 ya exista. El repetido lo corrige el script.
        $items = [self::item(1, 1), self::item(2, 2), self::item(3, 2), self::item(4, 5)];
        $this->assertSame(5, R::numeroNuevo($items));
    }

    public function testAceptaFilasComoObjetoYValoresComoTexto()
    {
        $items = [(object) ['id' => '7', 'numero' => '1', 'activo' => '1', 'consulta_activo' => '1',
            'internaciones' => '2', 'internaciones_activas' => '0']];
        $this->assertSame(2, R::numeroNuevo($items));
    }

    public function testUnItemQueYaExisteEnCeroNoSeCuentaASiMismo()
    {
        // T4: el ítem en 0 de una consulta cerrada entra en la cuenta de la web; al numerarlo no puede contarse.
        $items = [self::item(1, 1), self::item(2, 2), self::item(3, 0)];
        $this->assertSame(4, R::numeroNuevo($items));
        $this->assertSame(3, R::numeroNuevo($items, 3));
        // El de una consulta abierta no estaba en la cuenta: excluirlo no cambia nada.
        $abierta = [self::item(1, 1), self::item(2, 2), self::item(3, 0, 2)];
        $this->assertSame(3, R::numeroNuevo($abierta, 3));
        $this->assertSame(3, R::numeroNuevo($abierta, '3'));
    }

    // ---------------------------------------------------------------- plan de renumeración (D6)

    public function testUnPacienteBienNumeradoNoSeToca()
    {
        $items = [self::item(10, 2), self::item(11, 1), self::item(12, 3)];
        $plan = R::planRenumeracion($items);
        $this->assertFalse($plan['tocar']);
        $this->assertSame([], $plan['numeros']);
        $this->assertSame([], $plan['internaciones']);
    }

    public function testRepetidosYHuecosConservanLosBuenosYReparanLosDemasPorOrdenDeId()
    {
        // Como el paciente 900002 de la base descartable: 1, 2, 2, 5.
        $items = [self::item(411, 1), self::item(412, 2), self::item(413, 2), self::item(414, 5)];
        $plan = R::planRenumeracion($items);
        $this->assertTrue($plan['tocar']);
        $this->assertSame([
            413 => ['antes' => 2, 'despues' => 3],
            414 => ['antes' => 5, 'despues' => 4],
        ], $plan['numeros']);
    }

    public function testElRepetidoQueSeQuedaConElNumeroEsElMasViejo()
    {
        // El de menor id conserva el 1 aunque venga después en la lista.
        $items = [self::item(30, 1), self::item(20, 1)];
        $plan = R::planRenumeracion($items);
        $this->assertSame([30 => ['antes' => 1, 'despues' => 2]], $plan['numeros']);
    }

    public function testLosCeroRecibenLosLibresEnElOrdenEnQueSeCrearon()
    {
        $items = [self::item(5, 0), self::item(3, 2), self::item(4, 0), self::item(6, -1)];
        $plan = R::planRenumeracion($items);
        $this->assertSame([
            4 => ['antes' => 0, 'despues' => 1],
            5 => ['antes' => 0, 'despues' => 3],
            6 => ['antes' => -1, 'despues' => 4],
        ], $plan['numeros']);
    }

    public function testUnNumeroMayorQueLaCantidadSeReemplazaAunqueSeaUnico()
    {
        $items = [self::item(1, 1), self::item(2, 7)];
        $this->assertSame([2 => ['antes' => 7, 'despues' => 2]], R::planRenumeracion($items)['numeros']);
    }

    public function testSoloEntraElConjuntoQueCuentaLaWeb()
    {
        // El ítem de la consulta abierta (número 0) y el de la borrada no se tocan ni ocupan número.
        $items = [self::item(1, 1), self::item(2, 2), self::item(3, 0, 2), self::item(4, 0, 0), self::item(5, 1, 1, 0)];
        $plan = R::planRenumeracion($items);
        $this->assertFalse($plan['tocar']);
        $this->assertSame([], $plan['numeros']);
    }

    // ---------------------------------------------------------------- internaciones (D6, D16)

    public function testMarcaInternacionesEnLosItemsConInternacionesActivasDeUnPacienteQueSeRepara()
    {
        // D16: el ítem vacío en 0 al que la API le colgó internaciones se numera y queda «Internaciones: Sí».
        $items = [
            self::item(1, 1, 1, 1, 0, 2),   // en «No» con internaciones: se marca
            self::item(2, 0, 1, 1, 2, 1),   // sin cargar, en 0, con internaciones: se numera y se marca
            self::item(3, 2, 1, 1, 1, 1),   // ya marcado: no se toca
            self::item(4, 3, 1, 1, 2, 0),   // sin internaciones: no se toca
        ];
        $plan = R::planRenumeracion($items);
        $this->assertSame([2 => ['antes' => 0, 'despues' => 4]], $plan['numeros']);
        $this->assertSame([
            1 => ['antes' => 0, 'despues' => 1],
            2 => ['antes' => 2, 'despues' => 1],
        ], $plan['internaciones']);
    }

    public function testUnPacienteBienNumeradoNoSeTocaAunqueLeFalteMarcarInternaciones()
    {
        // D6: el script toca solo a los pacientes con la numeración rota.
        $items = [self::item(1, 1, 1, 1, 2, 1)];
        $plan = R::planRenumeracion($items);
        $this->assertFalse($plan['tocar']);
        $this->assertSame([], $plan['internaciones']);
    }

    // ---------------------------------------------------------------- reversión

    public function testLaReversionDeLaNumeracionVuelveCadaValorSoloSiNadieLoCambioDespues()
    {
        $plan = R::planRenumeracion([self::item(411, 1), self::item(413, 2), self::item(412, 2, 1, 1, 0, 1)]);
        $this->assertSame([
            'UPDATE antecedentes_personales SET numero = 2 WHERE id = 413 AND numero = 3;',
            'UPDATE antecedentes_personales SET internaciones = 0 WHERE id = 412 AND internaciones = 1;',
        ], R::reversionRenumeracion($plan));
    }

    public function testSinCambiosNoHayReversion()
    {
        $this->assertSame([], R::reversionRenumeracion(R::planRenumeracion([self::item(1, 1)])));
    }
}
