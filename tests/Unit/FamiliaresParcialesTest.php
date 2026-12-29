<?php

namespace Tests\Unit;

use App\Services\Salud360\AntecedentesReglas as R;
use PHPUnit\Framework\TestCase;

/**
 * Plan del script que completa las fichas de familiares parciales (spec 011 de Salud 360, T3; D9, RF-16): las que dejó
 * la app antes de este cambio, con casillas «sin cargar» y la nota vacía. Se completan desde la ficha activa anterior
 * del paciente, solo en lo «sin cargar» o vacío, sin pisar nunca un dato. Sin base de datos; textos inventados.
 */
class FamiliaresParcialesTest extends TestCase
{
    const HASTA = '2026-12-28';

    /** Ficha de `antecedentes_familiares` sin cargar, con lo indicado encima. */
    private static function ficha($id, array $encima = [], $creada = '2026-09-05 10:00:00', $activo = 1)
    {
        $fila = ['id' => $id, 'paciente_id' => 900001, 'consulta_id' => 1, 'activo' => $activo, 'created_at' => $creada];
        foreach (['hta', 'dbt', 'asma', 'alergia', 'enf_cv', 'muerte_subita', 'enf_celiaca', 'enf_tiroideas', 'enf_neurologicas',
                     'convulsion_febril', 'enf_psiquiatrica', 'enf_oh', 'tabaquismo', 'otro'] as $c) {
            $fila[$c] = 2;
            $fila[$c . '_detalle'] = '';
        }
        $fila['nota'] = '';
        return array_merge($fila, $encima);
    }

    /** Ficha completa como las que guarda la web: ninguna casilla en 2. */
    private static function completa($id, array $encima = [], $creada = '2026-05-05 10:00:00')
    {
        $fila = self::ficha($id, [], $creada);
        foreach (R::CAMPOS['familiares'] as $mapa) {
            $fila[$mapa[0]] = 0;
        }
        return array_merge($fila, $encima);
    }

    // ---------------------------------------------------------------- qué es una ficha parcial (D9)

    public function testParcialEsConAlgunaCasillaSinCargarYCreadaAntesDelDespliegue()
    {
        $this->assertTrue(R::esFichaParcial(self::ficha(1, ['hta' => 1]), self::HASTA));
        $this->assertFalse(R::esFichaParcial(self::completa(2), self::HASTA), 'sin casillas en 2');
        $this->assertFalse(R::esFichaParcial(self::ficha(3, [], '2026-12-28 00:00:00'), self::HASTA), 'creada el día del despliegue');
        $this->assertFalse(R::esFichaParcial(self::ficha(4, [], '2027-01-02 09:00:00'), self::HASTA), 'creada después');
        $this->assertFalse(R::esFichaParcial(self::ficha(5, [], null), self::HASTA), 'sin fecha de alta no se sabe');
    }

    public function testUnaNotaVaciaSolaNoLaHaceParcial()
    {
        $this->assertFalse(R::esFichaParcial(self::completa(1, ['nota' => '']), self::HASTA));
    }

    public function testLaFechaTopeTieneQueSerAAAAMMDD()
    {
        $this->expectException(\InvalidArgumentException::class);
        R::esFichaParcial(self::ficha(1), '28/12/2026');
    }

    // ---------------------------------------------------------------- qué se completa (D9, RF-14)

    public function testCompletaLasCasillasSinCargarConSuDetalleYLaNotaVacia()
    {
        $anterior = self::completa(10, ['hta' => 1, 'hta_detalle' => 'Abuela (prueba)', 'dbt' => 0, 'nota' => 'Nota anterior (prueba)']);
        $parcial = self::ficha(20, ['asma' => 1, 'asma_detalle' => 'Hermano (prueba)']);
        $cambios = R::completarDesdeAnterior($parcial, $anterior);

        $this->assertSame(['antes' => 2, 'despues' => 1], $cambios['hta']);
        $this->assertSame(['antes' => '', 'despues' => 'Abuela (prueba)'], $cambios['hta_detalle']);
        $this->assertSame(['antes' => 2, 'despues' => 0], $cambios['dbt']);
        $this->assertSame(['antes' => '', 'despues' => 'Nota anterior (prueba)'], $cambios['nota']);
        // Lo que cargó la app en la parcial no se pisa.
        $this->assertArrayNotHasKey('asma', $cambios);
        $this->assertArrayNotHasKey('asma_detalle', $cambios);
        // Una casilla en 0 de la anterior con detalle vacío no agrega un detalle vacío.
        $this->assertArrayNotHasKey('dbt_detalle', $cambios);
    }

    public function testNuncaPisaUnDato()
    {
        // Casilla en 2 con un detalle escrito (no debería pasar, pero si pasa el detalle se queda) y nota escrita.
        $anterior = self::completa(10, ['hta' => 1, 'hta_detalle' => 'Abuela (prueba)', 'nota' => 'Nota anterior (prueba)']);
        $parcial = self::ficha(20, ['hta_detalle' => 'Escrito en la parcial (prueba)', 'nota' => 'Nota de la parcial (prueba)']);
        $cambios = R::completarDesdeAnterior($parcial, $anterior);
        $this->assertSame(['antes' => 2, 'despues' => 1], $cambios['hta']);
        $this->assertArrayNotHasKey('hta_detalle', $cambios);
        $this->assertArrayNotHasKey('nota', $cambios);
    }

    public function testLoQueLaAnteriorTampocoTieneNoSeCompleta()
    {
        $anterior = self::ficha(10, ['hta' => 1, 'hta_detalle' => 'Abuela (prueba)']);
        $parcial = self::ficha(20);
        $this->assertSame([
            'hta' => ['antes' => 2, 'despues' => 1],
            'hta_detalle' => ['antes' => '', 'despues' => 'Abuela (prueba)'],
        ], R::completarDesdeAnterior($parcial, $anterior));
    }

    public function testUnaNotaConSoloEspaciosCuentaComoVacia()
    {
        $anterior = self::completa(10, ['nota' => 'Nota anterior (prueba)']);
        $cambios = R::completarDesdeAnterior(self::ficha(20, ['nota' => "  \n"]), $anterior);
        $this->assertSame(['antes' => "  \n", 'despues' => 'Nota anterior (prueba)'], $cambios['nota']);
    }

    // ---------------------------------------------------------------- plan de un paciente

    public function testElPlanCompletaCadaParcialConLaActivaAnteriorDelPaciente()
    {
        $fichas = [
            self::completa(601, ['hta' => 1, 'hta_detalle' => 'Abuela (prueba)', 'nota' => 'Nota vieja (prueba)'], '2026-01-05 10:00:00'),
            self::completa(602, ['hta' => 1, 'hta_detalle' => 'Abuela (prueba)', 'dbt' => 1, 'nota' => 'Nota vigente (prueba)'], '2026-05-05 10:00:00'),
            self::ficha(603, ['asma' => 1, 'asma_detalle' => 'Hermano (prueba)'], '2026-09-05 10:00:00'),
        ];
        $plan = R::planFamiliaresParciales($fichas, self::HASTA);
        $this->assertSame([603], array_keys($plan));
        $this->assertSame(602, $plan[603]['desde']);
        $this->assertSame(['antes' => '', 'despues' => 'Nota vigente (prueba)'], $plan[603]['cambios']['nota']);
        $this->assertSame(['antes' => 2, 'despues' => 1], $plan[603]['cambios']['dbt']);
    }

    public function testDosParcialesSeguidasLaSegundaUsaLaPrimeraYaCompletada()
    {
        $fichas = [
            self::completa(1, ['hta' => 1, 'hta_detalle' => 'Abuela (prueba)', 'nota' => 'Nota (prueba)']),
            self::ficha(2, ['asma' => 1], '2026-09-05 10:00:00'),
            self::ficha(3, ['dbt' => 1], '2026-10-05 10:00:00'),
        ];
        $plan = R::planFamiliaresParciales($fichas, self::HASTA);
        $this->assertSame(2, $plan[3]['desde']);
        // Lo que la 2 recibió de la 1 llega a la 3; lo que cargó la app en la 2 (asma) también.
        $this->assertSame(['antes' => 2, 'despues' => 1], $plan[3]['cambios']['hta']);
        $this->assertSame(['antes' => 2, 'despues' => 1], $plan[3]['cambios']['asma']);
        $this->assertSame(['antes' => '', 'despues' => 'Nota (prueba)'], $plan[3]['cambios']['nota']);
        $this->assertArrayNotHasKey('dbt', $plan[3]['cambios']);
    }

    public function testNoUsaNiCompletaFichasInactivasYSinAnteriorNoHayNada()
    {
        $fichas = [
            self::completa(1, ['hta' => 1, 'nota' => 'Borrada (prueba)'], '2026-01-01 10:00:00'),
            self::ficha(2, [], '2026-09-05 10:00:00'),
            self::ficha(3, [], '2026-09-06 10:00:00', 2),
        ];
        $fichas[0]['activo'] = 0;
        $this->assertSame([], R::planFamiliaresParciales($fichas, self::HASTA));
    }

    public function testUnaParcialQueNoTieneNadaParaCompletarNoEntraEnElPlan()
    {
        $fichas = [self::ficha(1, ['hta' => 1], '2026-01-01 10:00:00'), self::ficha(2, ['hta' => 1], '2026-02-01 10:00:00')];
        $this->assertSame([], R::planFamiliaresParciales($fichas, self::HASTA));
    }

    // ---------------------------------------------------------------- reversión

    public function testLaReversionVuelveASinCargarYVacio()
    {
        $fichas = [
            self::completa(1, ['hta' => 1, 'hta_detalle' => "Abuela 'paterna' (prueba)", 'nota' => 'Nota (prueba)']),
            self::ficha(2, [], '2026-09-05 10:00:00'),
        ];
        $sql = R::reversionFamiliaresParciales(R::planFamiliaresParciales($fichas, self::HASTA));
        $this->assertCount(1, $sql);
        $this->assertStringStartsWith('UPDATE antecedentes_familiares SET ', $sql[0]);
        $this->assertStringEndsWith(' WHERE id = 2;', $sql[0]);
        $this->assertContains('hta = 2', $sql[0]);
        $this->assertContains("hta_detalle = ''", $sql[0]);
        $this->assertContains("nota = ''", $sql[0]);
        $this->assertContains('dbt = 2', $sql[0]);
        // Nunca copia en la reversión el texto que se completó: vuelve a lo que había.
        $this->assertNotContains('Abuela', $sql[0]);
    }

    public function testLaReversionDevuelveLaNotaOriginalDeEspaciosEnUnaSolaLinea()
    {
        $fichas = [
            self::completa(1, ['nota' => 'Nota (prueba)']),
            self::ficha(2, ['nota' => "  \n"], '2026-09-05 10:00:00'),
        ];
        $sql = R::reversionFamiliaresParciales(R::planFamiliaresParciales($fichas, self::HASTA));
        $this->assertContains("nota = '  \\n'", $sql[0]);
        $this->assertNotContains("\n", $sql[0]);
    }

    public function testLosTextosDeLasSentenciasSeEscapanIgualEnMysqlYMariadb()
    {
        $this->assertSame("''", R::literalSql(''));
        $this->assertSame("'Abuela \\'paterna\\''", R::literalSql("Abuela 'paterna'"));
        $this->assertSame("'a\\\\b\\nc\\rd\\0e'", R::literalSql("a\\b\nc\rd\0e"));
        $this->assertSame('2', R::literalSql(2));
    }
}
