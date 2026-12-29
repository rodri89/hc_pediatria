<?php

namespace Tests\Unit;

use App\Services\Salud360\AntecedentesReglas as R;
use PHPUnit\Framework\TestCase;

/**
 * Reglas puras del bloque `antecedentes` de `GET consultas/{id}` (spec 011 de Salud 360, T5; §1.3 del plan): qué ítems
 * se leen y en qué orden, cómo se traduce cada fila al formato de la app y qué topes se informan. Sin base de datos;
 * textos inventados.
 */
class AntecedentesLecturaTest extends TestCase
{
    private static function item($id, $numero, $consultaId, $consultaActivo = 1, $activo = 1)
    {
        return ['id' => $id, 'numero' => $numero, 'consulta_id' => $consultaId, 'consulta_activo' => $consultaActivo, 'activo' => $activo];
    }

    // ---------------------------------------------------------------- qué ítems y en qué orden (RF-17, RF-21)

    public function testElMismoConjuntoQueLaWebMasElItemDeLaConsultaPedida()
    {
        $items = [
            self::item(1, 1, 101),
            self::item(2, 2, 102),
            self::item(3, 0, 109, 2),        // consulta abierta pedida: entra
            self::item(4, 3, 110, 0),        // consulta borrada: no
            self::item(5, 4, 111, 2),        // otra consulta abierta: no
            self::item(6, 5, 103, 1, 0),     // ítem dado de baja: no
            self::item(7, 6, 104, 1, 2),     // ítem sin confirmar: no
        ];
        $ids = array_column(R::itemsALeer($items, 109), 'id');
        $this->assertSame([3, 1, 2], $ids);
    }

    public function testElItemDeLaConsultaPedidaDadoDeBajaNoEntra()
    {
        $this->assertSame([], R::itemsALeer([self::item(3, 1, 109, 2, 0)], 109));
    }

    public function testOrdenPorNumeroYAIgualNumeroPorId()
    {
        $items = [self::item(14, 5, 204), self::item(13, 2, 203), self::item(12, 2, 202), self::item(11, 1, 201), self::item(20, 0, 205)];
        $this->assertSame([20, 11, 12, 13, 14], array_column(R::itemsALeer($items, 999), 'id'));
    }

    public function testMarcaElDeEstaConsultaYAceptaObjetosConTexto()
    {
        $items = [(object) ['id' => '8', 'numero' => '1', 'consulta_id' => '101', 'consulta_activo' => '1', 'activo' => '1'],
            (object) ['id' => '9', 'numero' => '2', 'consulta_id' => '102', 'consulta_activo' => '1', 'activo' => '1']];
        $leidos = R::itemsALeer($items, '102');
        $this->assertSame([false, true], array_column($leidos, 'de_esta_consulta'));
        $this->assertSame([8, 9], array_column($leidos, 'id'));
    }

    // ---------------------------------------------------------------- cada fila en el formato de la app (RF-22)

    public function testUnItemDePersonalesTraeTodosSusCamposConLosTresEstados()
    {
        $fila = ['enfermedad_actual' => 'Otitis (prueba)', 'internaciones' => 1,
            'alergias' => 1, 'alergia_detalle' => 'Polen (prueba)', 'qx' => 0, 'qx_detalle' => '',
            'traumatismos' => 2, 'traumatismos_detalle' => '', 'transfusiones' => '1', 'transfusiones_detalle' => 'Una (prueba)',
            'otro' => 7, 'otro_detalle' => 'resto viejo'];
        $this->assertSame([
            'enfermedad_actual' => ['texto' => 'Otitis (prueba)'],
            'internaciones' => ['estado' => 'si'],
            'alergias' => ['estado' => 'si', 'detalle' => 'Polen (prueba)'],
            'qx' => ['estado' => 'no', 'detalle' => ''],
            'traumatismos' => ['estado' => 'sin_cargar', 'detalle' => ''],
            'transfusiones' => ['estado' => 'si', 'detalle' => 'Una (prueba)'],
            // Un valor fuera de 0, 1 y 2 se lee «sin cargar»; el detalle se muestra tal cual está.
            'otro' => ['estado' => 'sin_cargar', 'detalle' => 'resto viejo'],
        ], R::camposDeFila('personales', $fila));
    }

    public function testUnaFichaDeFamiliaresTraeLasCatorceCasillasYLaNotaAparte()
    {
        $fila = ['nota' => "Nota (prueba)\ncon | barra"];
        foreach (R::CAMPOS['familiares'] as $mapa) {
            $fila[$mapa[0]] = 2;
            $fila[$mapa[1]] = '';
        }
        $fila['hta'] = 1;
        $fila['hta_detalle'] = 'Abuela (prueba)';
        $campos = R::camposDeFila('familiares', (object) $fila);
        $this->assertCount(14, $campos);
        $this->assertSame(['estado' => 'si', 'detalle' => 'Abuela (prueba)'], $campos['hta']);
        $this->assertSame(['estado' => 'sin_cargar', 'detalle' => ''], $campos['tabaquismo']);
        $this->assertArrayNotHasKey('nota', $campos);
    }

    public function testLoQueSeLeeSeVuelveAEscribirIgual()
    {
        // Ida y vuelta: traducir lo leído da las mismas columnas (salvo los detalles de No/sin cargar, que se vacían).
        $fila = ['enfermedad_actual' => 'x', 'internaciones' => 2, 'alergias' => 1, 'alergia_detalle' => 'y',
            'qx' => 0, 'qx_detalle' => '', 'traumatismos' => 2, 'traumatismos_detalle' => '',
            'transfusiones' => 1, 'transfusiones_detalle' => '', 'otro' => 0, 'otro_detalle' => ''];
        $r = R::traducir('personales', ['ref' => 'l', 'campos' => R::camposDeFila('personales', $fila)]);
        $this->assertSame([], $r['no_guardados']);
        foreach ($fila as $columna => $valor) {
            $this->assertSame($valor, $r['columnas'][$columna], $columna);
        }
    }

    // ---------------------------------------------------------------- topes (RF-8, D8)

    public function testLosTopesSeInformanConLasClavesDeLaAppYSinTopeLeidoVaElPorDefecto()
    {
        $topes = R::topesDeLectura([
            'antecedentes_personales' => ['enfermedad_actual' => 16383, 'alergia_detalle' => 191, 'numero' => null],
            'antecedentes_familiares' => ['nota' => 16383, 'hta_detalle' => 500],
            'internaciones' => ['motivo' => 16383, 'lugar' => 100],
        ]);
        $this->assertSame(16383, $topes['personales.enfermedad_actual']);
        $this->assertSame(191, $topes['personales.alergias.detalle']);
        $this->assertSame(16383, $topes['personales.qx.detalle'], 'sin tope leído');
        $this->assertSame(500, $topes['familiares.hta.detalle']);
        $this->assertSame(16383, $topes['familiares.nota']);
        $this->assertSame(100, $topes['internacion.lugar']);
        $this->assertSame(16383, $topes['internacion.indicacion_alta']);
        // 6 de personales + 15 de familiares + 4 de internaciones; nada que no sea texto.
        $this->assertCount(25, $topes);
        $this->assertArrayNotHasKey('personales.internaciones', $topes);
    }
}
