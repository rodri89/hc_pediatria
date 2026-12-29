<?php

namespace Tests\Unit;

use App\Services\Salud360\AntecedentesReglas as R;
use PHPUnit\Framework\TestCase;

/**
 * Reglas puras del formato nuevo de antecedentes (spec 011 de Salud 360, T2). Sin base de datos ni Laravel: extiende
 * el TestCase de PHPUnit a propósito, porque el de Laravel levanta la app con la base local real.
 * Todos los textos son inventados.
 */
class AntecedentesReglasTest extends TestCase
{
    // ---------------------------------------------------------------- validar (422 datos)

    public function testUnCuerpoVacioOConUnaSolaParteEsValido()
    {
        $this->assertNull(R::validar([]));
        $this->assertNull(R::validar(['familiares' => ['campos' => ['hta' => ['estado' => 'si']]]]));
        $this->assertNull(R::validar(['personales' => ['ref' => 'loc-1', 'campos' => []]]));
    }

    public function testRechazaLoQueNoTieneLaFormaDelContrato()
    {
        $this->assertNotNull(R::validar('texto'));
        $this->assertNotNull(R::validar(['personales' => 'x']));
        $this->assertNotNull(R::validar(['familiares' => ['campos' => 'x']]));
        $this->assertNotNull(R::validar(['familiares' => ['nota' => 'sin objeto']]));
        $this->assertNotNull(R::validar(['familiares' => ['nota' => ['texto' => null]]]));
        $this->assertNotNull(R::validar(['personales' => ['campos' => []]]), 'personales sin ref');
        $this->assertNotNull(R::validar(['personales' => ['ref' => '', 'campos' => []]]));
        $this->assertNotNull(R::validar(['familiares' => ['campos' => ['hta' => ['estado' => 'quizas']]]]));
        $this->assertNotNull(R::validar(['familiares' => ['campos' => ['hta' => ['estado' => 'si', 'detalle' => 3]]]]));
        $this->assertNotNull(R::validar(['familiares' => ['campos' => ['hta' => 'si']]]));
    }

    // ---------------------------------------------------------------- traducir: tres estados (RF-2, RF-3)

    public function testLosTresEstadosSeEscribenComoUnoCeroYDos()
    {
        $r = R::traducir('familiares', ['campos' => [
            'hta' => ['estado' => 'si'],
            'dbt' => ['estado' => 'no'],
            'asma' => ['estado' => 'sin_cargar'],
        ]]);
        $this->assertSame(1, $r['columnas']['hta']);
        $this->assertSame(0, $r['columnas']['dbt']);
        $this->assertSame(2, $r['columnas']['asma']);
        $this->assertSame([], $r['no_guardados']);
    }

    public function testElSiSinDetalleNoTocaElDetalle()
    {
        $r = R::traducir('familiares', ['campos' => ['hta' => ['estado' => 'si']]]);
        $this->assertSame(['hta' => 1], $r['columnas']);
    }

    public function testNoYSinCargarVacianElDetalleAunqueVengaConTexto()
    {
        $r = R::traducir('personales', ['ref' => 'l', 'campos' => [
            'alergias' => ['estado' => 'no', 'detalle' => 'Penicilina (inventado)'],
            'qx' => ['estado' => 'sin_cargar'],
        ]]);
        $this->assertSame(0, $r['columnas']['alergias']);
        $this->assertSame('', $r['columnas']['alergia_detalle']);
        $this->assertSame(2, $r['columnas']['qx']);
        $this->assertSame('', $r['columnas']['qx_detalle']);
    }

    // ---------------------------------------------------------------- vaciado explícito y campos no tocados (RF-4, RF-7)

    public function testUnDetalleOTextoPresenteYVacioEsUnVaciadoExplicito()
    {
        $r = R::traducir('personales', ['ref' => 'l', 'campos' => [
            'traumatismos' => ['detalle' => ''],
            'enfermedad_actual' => ['texto' => ''],
        ]]);
        $this->assertSame(['traumatismos_detalle' => '', 'enfermedad_actual' => ''], $r['columnas']);
    }

    public function testLoQueNoVieneNoSeToca()
    {
        $r = R::traducir('familiares', ['campos' => ['otro' => ['estado' => 'si', 'detalle' => 'Primo (prueba)']]]);
        $this->assertSame(['otro' => 1, 'otro_detalle' => 'Primo (prueba)'], $r['columnas']);
        $this->assertSame([], R::traducir('familiares', [])['columnas']);
    }

    public function testLaNotaDeFamiliaresVaASuColumnaYSeCopiaEntera()
    {
        $nota = "Nota de prueba:\nsegunda línea | con barra";
        $r = R::traducir('familiares', ['nota' => ['texto' => $nota]]);
        $this->assertSame(['nota' => $nota], $r['columnas']);
        $vacia = R::traducir('familiares', ['nota' => ['texto' => '']]);
        $this->assertSame(['nota' => ''], $vacia['columnas']);
    }

    public function testInternacionesYEnfermedadActualDePersonales()
    {
        $r = R::traducir('personales', ['ref' => 'l', 'campos' => [
            'internaciones' => ['estado' => 'si'],
            'enfermedad_actual' => ['texto' => 'Otitis de prueba'],
            'transfusiones' => ['estado' => 'si', 'detalle' => 'Una vez (prueba)'],
        ]]);
        $this->assertSame(1, $r['columnas']['internaciones']);
        $this->assertSame('Otitis de prueba', $r['columnas']['enfermedad_actual']);
        $this->assertSame('Una vez (prueba)', $r['columnas']['transfusiones_detalle']);
        $this->assertSame([], $r['no_guardados']);
    }

    // ---------------------------------------------------------------- no_guardados (A5, RF-42)

    public function testClavesDesconocidasVanANoGuardadosYNoEscribenNada()
    {
        $r = R::traducir('familiares', ['campos' => [
            'hta' => ['estado' => 'si'],
            'vapeo' => ['estado' => 'si'],
            'dbt' => ['estado' => 'si', 'color' => 'rojo'],
        ], 'adjunto' => ['x' => 1]]);
        $this->assertSame(['hta' => 1, 'dbt' => 1], $r['columnas']);
        $this->assertSame(['familiares.vapeo', 'familiares.dbt.color', 'familiares.adjunto'], $r['no_guardados']);
    }

    public function testCamposQueNoAdmitenEsaParteVanANoGuardados()
    {
        $r = R::traducir('personales', ['ref' => 'l', 'campos' => [
            'internaciones' => ['estado' => 'si', 'detalle' => 'no tiene detalle'],
            'enfermedad_actual' => ['estado' => 'si'],
        ]]);
        $this->assertSame(['internaciones' => 1], $r['columnas']);
        $this->assertSame(['personales.internaciones.detalle', 'personales.enfermedad_actual.estado'], $r['no_guardados']);
    }

    public function testLaNotaNoExisteEnPersonales()
    {
        $r = R::traducir('personales', ['ref' => 'l', 'campos' => [], 'nota' => ['texto' => 'x']]);
        $this->assertSame([], $r['columnas']);
        $this->assertSame(['personales.nota'], $r['no_guardados']);
    }

    public function testUnTextoSobreElTopeNoSeEscribeNiSeRecortaYElEstadoIgualSeGuarda()
    {
        $topes = ['hta_detalle' => 10, 'nota' => 5];
        $r = R::traducir('familiares', [
            'campos' => ['hta' => ['estado' => 'si', 'detalle' => 'once letras']],
            'nota' => ['texto' => 'seis l'],
        ], $topes);
        $this->assertSame(['hta' => 1], $r['columnas']);
        $this->assertSame(['familiares.hta.detalle', 'familiares.nota'], $r['no_guardados']);
    }

    public function testElTopeCuentaCaracteresNoBytes()
    {
        $r = R::traducir('familiares', ['nota' => ['texto' => 'ñandú']], ['nota' => 5]);
        $this->assertSame(['nota' => 'ñandú'], $r['columnas']);
        $this->assertSame([], $r['no_guardados']);
    }

    public function testSinTopeInformadoSeUsaElDeUnTextUtf8mb4()
    {
        $this->assertSame(16383, R::TOPE_POR_DEFECTO);
        $justo = str_repeat('a', 16383);
        $this->assertSame([], R::traducir('familiares', ['nota' => ['texto' => $justo]])['no_guardados']);
        $pasado = $justo . 'a';
        $this->assertSame(['familiares.nota'], R::traducir('familiares', ['nota' => ['texto' => $pasado]])['no_guardados']);
    }

    // ---------------------------------------------------------------- topes desde information_schema (RF-8, D8)

    public function testTopeEnCaracteresSegunElTipoDeColumna()
    {
        $this->assertSame(16383, R::topeEnCaracteres('text', 65535, 65535));
        $this->assertSame(191, R::topeEnCaracteres('varchar', 191, 764));
        $this->assertSame(63, R::topeEnCaracteres('tinytext', 255, 255));
        $this->assertSame(4194303, R::topeEnCaracteres('mediumtext', 16777215, 16777215));
        $this->assertSame(16383, R::topeEnCaracteres('TEXT', 65535, 65535));
        $this->assertNull(R::topeEnCaracteres('int', null, null));
    }

    public function testLasClavesDeLosTopesQueInformaLaLectura()
    {
        $this->assertSame('personales.enfermedad_actual', R::claveDeTope('personales', 'enfermedad_actual'));
        $this->assertSame('personales.alergias.detalle', R::claveDeTope('personales', 'alergia_detalle'));
        $this->assertSame('familiares.nota', R::claveDeTope('familiares', 'nota'));
        $this->assertSame('familiares.enf_oh.detalle', R::claveDeTope('familiares', 'enf_oh_detalle'));
        $this->assertNull(R::claveDeTope('familiares', 'hta'));
    }

    // ---------------------------------------------------------------- ficha de familiares (RF-10 a RF-15)

    public function testQueHacerConLaFichaDeFamiliaresDeLaConsulta()
    {
        // Sin ficha propia: copia de la vigente (RF-10) o, sin vigente, nueva con el resto sin cargar (RF-15).
        $this->assertSame(R::FICHA_COPIAR_VIGENTE, R::modoFamiliares(false, false, true));
        $this->assertSame(R::FICHA_NUEVA, R::modoFamiliares(false, false, false));
        // Con ficha propia vigente: solo lo tocado (RF-11). Propia no vigente: igual ahí, y se informa (RF-13).
        $this->assertSame(R::FICHA_ACTUALIZAR_PROPIA, R::modoFamiliares(true, true, true));
        $this->assertSame(R::FICHA_PROPIA_NO_VIGENTE, R::modoFamiliares(true, false, true));
    }

    public function testLaFichaNuevaCopiaLaVigenteYAplicaEncimaSoloLoTocado()
    {
        $vigente = self::fichaFamiliares([
            'hta' => 1, 'hta_detalle' => 'Abuela (prueba)', 'dbt' => 0, 'nota' => 'Nota vigente (prueba)',
            'id' => 900602, 'consulta_id' => 900105, 'paciente_id' => 900001, 'activo' => 1,
        ]);
        $cambios = R::traducir('familiares', ['campos' => ['asma' => ['estado' => 'si', 'detalle' => 'Hermano (prueba)']]])['columnas'];
        $fila = R::aplicar(R::filaDePartida('familiares', $vigente), $cambios);

        // RF-14: lo cargado que no se tocó sigue igual.
        $this->assertSame(1, $fila['hta']);
        $this->assertSame('Abuela (prueba)', $fila['hta_detalle']);
        $this->assertSame(0, $fila['dbt']);
        $this->assertSame('Nota vigente (prueba)', $fila['nota']);
        // Lo tocado, encima.
        $this->assertSame(1, $fila['asma']);
        $this->assertSame('Hermano (prueba)', $fila['asma_detalle']);
        // Solo columnas del formulario: ni id, ni consulta, ni paciente, ni activo de la vigente.
        foreach (['id', 'consulta_id', 'paciente_id', 'activo', 'created_at', 'updated_at'] as $c) {
            $this->assertArrayNotHasKey($c, $fila);
        }
    }

    public function testElVaciadoExplicitoSiPisaLoDeLaVigente()
    {
        $vigente = self::fichaFamiliares(['hta' => 1, 'hta_detalle' => 'Abuela (prueba)', 'nota' => 'Nota (prueba)']);
        $cambios = R::traducir('familiares', ['campos' => ['hta' => ['estado' => 'no']], 'nota' => ['texto' => '']])['columnas'];
        $fila = R::aplicar(R::filaDePartida('familiares', $vigente), $cambios);
        $this->assertSame(0, $fila['hta']);
        $this->assertSame('', $fila['hta_detalle']);
        $this->assertSame('', $fila['nota']);
    }

    public function testSinFichaDePartidaTodoNaceSinCargarYVacio()
    {
        $fila = R::filaDePartida('familiares', null);
        $this->assertCount(29, $fila, '14 casillas, 14 detalles y la nota');
        $this->assertSame(2, $fila['tabaquismo']);
        $this->assertSame('', $fila['tabaquismo_detalle']);
        $this->assertSame('', $fila['nota']);

        $item = R::filaDePartida('personales', null);
        $this->assertSame(2, $item['internaciones']);
        $this->assertSame(2, $item['alergias']);
        $this->assertSame('', $item['alergia_detalle']);
        $this->assertSame('', $item['enfermedad_actual']);
        $this->assertArrayNotHasKey('numero', $item, 'el número lo pone la numeración (T3)');
    }

    public function testLaPartidaAceptaFilasDeLaBaseComoObjetoYConValoresComoTexto()
    {
        $vigente = (object) self::fichaFamiliares(['hta' => '1', 'hta_detalle' => 'Abuela (prueba)']);
        $fila = R::filaDePartida('familiares', $vigente);
        $this->assertSame(1, $fila['hta']);
        $this->assertSame('Abuela (prueba)', $fila['hta_detalle']);
    }

    public function testUnaOpcionFueraDeLosTresValoresSeCopiaComoSinCargar()
    {
        $vigente = self::fichaFamiliares(['hta' => 7]);
        $this->assertSame(2, R::filaDePartida('familiares', $vigente)['hta']);
    }

    /** Fila de `antecedentes_familiares` sin cargar, con lo indicado encima. */
    private static function fichaFamiliares(array $encima)
    {
        $fila = [];
        foreach (['hta', 'dbt', 'asma', 'alergia', 'enf_cv', 'muerte_subita', 'enf_celiaca', 'enf_tiroideas', 'enf_neurologicas',
                     'convulsion_febril', 'enf_psiquiatrica', 'enf_oh', 'tabaquismo', 'otro'] as $c) {
            $fila[$c] = 2;
            $fila[$c . '_detalle'] = '';
        }
        $fila['nota'] = '';
        return array_merge($fila, $encima);
    }
}
