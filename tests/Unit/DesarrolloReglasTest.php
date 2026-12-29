<?php

namespace Tests\Unit;

use App\Services\Salud360\DesarrolloReglas;
use PHPUnit\Framework\TestCase;

/**
 * El desarrollo madurativo del paciente como lo muestra la web (spec 012 de Salud 360, T2): el valor de cada hito según
 * la consulta más reciente que lo tiene (D1, D2, D8, D11) y el tramo de cada consulta según su primer hito (D10). Sin
 * base de datos ni Laravel. Los casos son los de `database/salud360_t011/cargar_t012.sql` (todo inventado).
 */
class DesarrolloReglasTest extends TestCase
{
    const OBSERVACION = 31;

    /** El `mes` del catálogo de los hitos que usan los casos (los de la web), más la observación. */
    const MESES = [31 => 500, 70 => 6, 71 => 6, 75 => 6, 76 => 6, 93 => 9, 94 => 9, 105 => 12, 107 => 12, 108 => 12, 109 => 12, 110 => 12];

    /** Las consultas de `cargar_t012.sql`: id => [activo, created_at]. La 900899 no existe. */
    private static function consultas()
    {
        return [
            900801 => [1, '2025-12-20 10:00:00'],
            900802 => [1, '2026-03-20 10:00:00'],
            900803 => [1, '2026-06-20 18:00:00'],
            900804 => [1, '2026-06-20 09:00:00'],
            900805 => [2, '2026-09-20 10:00:00'],
            900806 => [0, '2026-10-20 10:00:00'],
        ];
    }

    /** Una fila como la arma la lectura: la de `desarrollo_madurativo_pacientes` con su consulta (LEFT JOIN). */
    private static function fila($id, $consulta, $hito, $checked, $activo = 1)
    {
        $c = isset(self::consultas()[$consulta]) ? self::consultas()[$consulta] : null;
        return [
            'id' => $id,
            'hito' => $hito,
            'checked' => $checked,
            'activo' => $activo,
            'consulta_id' => $consulta,
            'consulta_existe' => $c !== null,
            'consulta_activo' => $c === null ? null : $c[0],
            'consulta_fecha' => $c === null ? null : $c[1],
        ];
    }

    /** Las filas 900830–900844 del paciente 900020, en el orden de su id. */
    private static function filasDeCargarT012()
    {
        return [
            self::fila(900830, 900801, 31, 2),
            self::fila(900831, 900801, 70, 0),
            self::fila(900832, 900801, 71, 1),
            self::fila(900833, 900801, 75, 1),
            self::fila(900834, 900802, 76, 2),
            self::fila(900835, 900802, 93, 1),
            self::fila(900836, 900802, 75, 0),
            self::fila(900837, 900803, 94, 1, 0),
            self::fila(900838, 900804, 105, 0),
            self::fila(900839, 900803, 105, 1),
            self::fila(900840, 900805, 107, 1),
            self::fila(900841, 900806, 108, 1),
            self::fila(900842, 900806, 93, 0),
            self::fila(900843, 0, 109, 1),
            self::fila(900844, 900899, 110, 1),
        ];
    }

    // ------------------------------------------------------------------ valores (D1, D2, D8, D11)

    public function testLosValoresDeCargarT012SonLosEsperados()
    {
        $this->assertSame([
            'dm_70' => ['valor' => '0', 'consulta_id' => '900801', 'fecha' => '2025-12-20'],
            'dm_71' => ['valor' => '1', 'consulta_id' => '900801', 'fecha' => '2025-12-20'],
            'dm_75' => ['valor' => '0', 'consulta_id' => '900802', 'fecha' => '2026-03-20'],
            'dm_93' => ['valor' => '1', 'consulta_id' => '900802', 'fecha' => '2026-03-20'],
            'dm_105' => ['valor' => '0', 'consulta_id' => '900804', 'fecha' => '2026-06-20'],
            'dm_107' => ['valor' => '1', 'consulta_id' => '900805', 'fecha' => '2026-09-20'],
        ], DesarrolloReglas::valoresDelPaciente(self::filasDeCargarT012(), self::OBSERVACION));
    }

    public function testGanaLaConsultaMasRecienteAunqueSeaUnNoLogrado()
    {
        $v = DesarrolloReglas::valoresDelPaciente([
            self::fila(1, 900802, 75, 0),
            self::fila(2, 900801, 75, 1), // fila con id mayor, pero de una consulta más vieja
        ], self::OBSERVACION);
        $this->assertSame('0', $v['dm_75']['valor']);
        $this->assertSame('900802', $v['dm_75']['consulta_id']);
    }

    public function testAIgualDiaGanaLaConsultaDeIdMayorSinMirarLaHoraNiElIdDeLaFila()
    {
        // 900803 se creó a las 18 y 900804 a las 9 del mismo día; gana 900804 por id mayor (D8).
        $v = DesarrolloReglas::valoresDelPaciente([
            self::fila(10, 900804, 105, 0),
            self::fila(11, 900803, 105, 1),
        ], self::OBSERVACION);
        $this->assertSame(['valor' => '0', 'consulta_id' => '900804', 'fecha' => '2026-06-20'], $v['dm_105']);
    }

    public function testCuentaLaAbiertaDeOtroMedicoYLasPosterioresALaQueSeMira()
    {
        $v = DesarrolloReglas::valoresDelPaciente([self::fila(1, 900805, 107, 1)], self::OBSERVACION);
        $this->assertSame('900805', $v['dm_107']['consulta_id'], 'D2: abiertas y de cualquier médico cuentan');
    }

    public function testNoCuentanLaConsultaDadaDeBajaNiLaInexistenteNiLaFilaSinConsulta()
    {
        $this->assertSame([], DesarrolloReglas::valoresDelPaciente([
            self::fila(1, 900806, 108, 1),
            self::fila(2, 0, 109, 1),
            self::fila(3, 900899, 110, 1),
        ], self::OBSERVACION));
        // La dada de baja tampoco tapa a la anterior.
        $v = DesarrolloReglas::valoresDelPaciente([self::fila(1, 900802, 93, 1), self::fila(2, 900806, 93, 0)], self::OBSERVACION);
        $this->assertSame('1', $v['dm_93']['valor']);
    }

    public function testNoCuentanLaObservacionNiUnCheckedDistintoDeCeroOUnoNiUnaFilaDadaDeBaja()
    {
        $this->assertSame([], DesarrolloReglas::valoresDelPaciente([
            self::fila(1, 900801, 31, 2),
            self::fila(2, 900801, 31, 1), // la observación no es un hito aunque tenga 0/1
            self::fila(3, 900802, 76, 2),
            self::fila(4, 900802, 76, -1),
            self::fila(5, 900803, 94, 1, 0),
        ], self::OBSERVACION));
    }

    public function testAceptaValoresComoTextoComoLosDevuelveLaBase()
    {
        // PDO devuelve números como texto según el driver: '1', '900802', '2026-03-20 10:00:00'.
        $v = DesarrolloReglas::valoresDelPaciente([[
            'id' => '7', 'hito' => '93', 'checked' => '1', 'activo' => '1', 'consulta_id' => '900802',
            'consulta_existe' => '1', 'consulta_activo' => '1', 'consulta_fecha' => '2026-03-20 10:00:00',
        ]], '31');
        $this->assertSame(['dm_93' => ['valor' => '1', 'consulta_id' => '900802', 'fecha' => '2026-03-20']], $v);
    }

    public function testSinFilasNoHayValores()
    {
        $this->assertSame([], DesarrolloReglas::valoresDelPaciente([], self::OBSERVACION));
        // Sin hito «Observacion» en el catálogo, los demás hitos cuentan igual.
        $this->assertSame(
            ['dm_70' => ['valor' => '1', 'consulta_id' => '900801', 'fecha' => '2025-12-20']],
            DesarrolloReglas::valoresDelPaciente([self::fila(1, 900801, 70, 1)], null)
        );
    }

    // ------------------------------------------------------------------ tramos (D10, D11)

    public function testLosTramosDeCargarT012SonLosEsperados()
    {
        $this->assertSame(
            ['900801' => 6, '900802' => 9, '900803' => 12, '900804' => 12, '900805' => 12],
            DesarrolloReglas::tramosPorConsulta(self::filasDeCargarT012(), self::MESES, self::OBSERVACION)
        );
    }

    public function testElTramoEsElDelHitoDeLaFilaDeMenorIdContandoLosNoLogrados()
    {
        $t = DesarrolloReglas::tramosPorConsulta([
            self::fila(20, 900801, 93, 1),
            self::fila(12, 900801, 70, 0), // menor id, «no logrado»: manda igual
        ], self::MESES, self::OBSERVACION);
        $this->assertSame(['900801' => 6], $t);
    }

    public function testElTramoSaltaLasFilasQueNoCuentan()
    {
        $t = DesarrolloReglas::tramosPorConsulta([
            self::fila(1, 900801, 31, 2),      // observación
            self::fila(2, 900801, 76, 2),      // checked raro
            self::fila(3, 900801, 94, 1, 0),   // fila dada de baja
            self::fila(4, 900801, 105, 1),
        ], self::MESES, self::OBSERVACION);
        $this->assertSame(['900801' => 12], $t);
    }

    public function testSinTramoParaLaConsultaDadaDeBajaLaInexistenteLaSinConsultaNiUnHitoFueraDelCatalogo()
    {
        $this->assertSame([], DesarrolloReglas::tramosPorConsulta([
            self::fila(1, 900806, 108, 1),
            self::fila(2, 0, 109, 1),
            self::fila(3, 900899, 110, 1),
            self::fila(4, 900801, 9999, 1), // hito que el catálogo no tiene: no da tramo
        ], self::MESES, self::OBSERVACION));
    }

    // ------------------------------------------------------------------ el bloque `desarrollo_paciente` (T3)

    /** Las filas como las devuelve la lectura: con el `mes` del catálogo de su hito (null si el catálogo no lo tiene). */
    private static function conMes(array $filas)
    {
        return array_map(function ($f) {
            $f['mes'] = isset(self::MESES[$f['hito']]) ? self::MESES[$f['hito']] : null;
            return $f;
        }, $filas);
    }

    public function testElBloqueDeCargarT012TieneLaVersionLosValoresYLosTramos()
    {
        $bloque = DesarrolloReglas::bloque(self::conMes(self::filasDeCargarT012()), self::OBSERVACION);
        $this->assertSame(1, $bloque['version']);
        $this->assertSame(
            '{"version":1,"valores":{"dm_70":{"valor":"0","consulta_id":"900801","fecha":"2025-12-20"},'
            . '"dm_71":{"valor":"1","consulta_id":"900801","fecha":"2025-12-20"},'
            . '"dm_75":{"valor":"0","consulta_id":"900802","fecha":"2026-03-20"},'
            . '"dm_93":{"valor":"1","consulta_id":"900802","fecha":"2026-03-20"},'
            . '"dm_105":{"valor":"0","consulta_id":"900804","fecha":"2026-06-20"},'
            . '"dm_107":{"valor":"1","consulta_id":"900805","fecha":"2026-09-20"}},'
            . '"tramos":{"900801":6,"900802":9,"900803":12,"900804":12,"900805":12}}',
            json_encode($bloque)
        );
    }

    public function testSinHitosElBloqueSaleConObjetosVaciosNoConListas()
    {
        $this->assertSame('{"version":1,"valores":{},"tramos":{}}', json_encode(DesarrolloReglas::bloque([], self::OBSERVACION)));
        // Solo filas que no cuentan: igual.
        $this->assertSame('{"version":1,"valores":{},"tramos":{}}', json_encode(DesarrolloReglas::bloque(self::conMes([self::fila(1, 900806, 108, 1)]), self::OBSERVACION)));
    }

    public function testElBloqueTomaElMesDeCadaFilaYUnHitoSinMesNoDaTramoPeroSiValor()
    {
        $filas = self::conMes([self::fila(1, 900801, 9999, 1), self::fila(2, 900801, 70, 0)]);
        $bloque = json_decode(json_encode(DesarrolloReglas::bloque($filas, self::OBSERVACION)), true);
        $this->assertSame(['900801' => 6], $bloque['tramos'], 'la fila del hito sin catálogo se saltea para el tramo');
        $this->assertSame(['dm_70', 'dm_9999'], array_keys($bloque['valores']));
    }
}
