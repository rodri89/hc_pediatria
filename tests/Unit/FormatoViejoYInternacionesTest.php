<?php

namespace Tests\Unit;

use App\Services\Salud360\AntecedentesReglas as R;
use PHPUnit\Framework\TestCase;

/**
 * Spec 011 de Salud 360, T6: el formato viejo de antecedentes (`secciones.antecedentes_*` con "<tilde>|<detalle>", el
 * que manda la app instalada hoy) conserva su significado y ahora escribe la nota de familiares (A1, RF-5, RF-6); y las
 * internaciones se cuelgan del ítem de su consulta y se numeran dentro de él (RF-36, RF-37). Sin base de datos.
 */
class FormatoViejoYInternacionesTest extends TestCase
{
    // ---------------------------------------------------------------- formato viejo (RF-5)

    public function testUnaCasillaEnSiConDetalleEscribeLasDosColumnas()
    {
        $this->assertSame(['hta' => 1, 'hta_detalle' => 'Abuela (prueba)'], R::convertirFormatoViejo('familiares', ['hta' => '1|Abuela (prueba)']));
    }

    public function testUnoConElDetalleVacioNoBorraElDetalle()
    {
        $this->assertSame(['alergias' => 1], R::convertirFormatoViejo('personales', ['alergias' => '1|']));
    }

    public function testCeroSigueSiendoNoYConservaElDetalleComoHoy()
    {
        $this->assertSame(['qx' => 0], R::convertirFormatoViejo('personales', ['qx' => '0|']));
        // Hoy "0|texto" guarda el No y el texto: el formato viejo no vacía nada (solo el nuevo aplica RF-3).
        $this->assertSame(['qx' => 0, 'qx_detalle' => 'Amígdalas (prueba)'], R::convertirFormatoViejo('personales', ['qx' => '0|Amígdalas (prueba)']));
    }

    public function testOtraTildeEsSinCargarComoHoy()
    {
        $this->assertSame(['otro' => 2], R::convertirFormatoViejo('personales', ['otro' => '|']));
        $this->assertSame(['otro' => 2], R::convertirFormatoViejo('personales', ['otro' => 'true|']));
    }

    public function testLaNotaDeFamiliaresSeEscribeSoloSiNoEstaVacia()
    {
        $this->assertSame(['nota' => "Nota (prueba)\ncon | barra"], R::convertirFormatoViejo('familiares', ['nota' => "1|Nota (prueba)\ncon | barra"]));
        // Vaciar la nota solo se puede con el formato nuevo.
        $this->assertSame([], R::convertirFormatoViejo('familiares', ['nota' => '0|']));
        $this->assertSame([], R::convertirFormatoViejo('familiares', ['nota' => '1|']));
    }

    public function testLaEnfermedadActualVaciaNoBorraNada()
    {
        $this->assertSame(['enfermedad_actual' => 'Otitis (prueba)'], R::convertirFormatoViejo('personales', ['enfermedad_actual' => '1|Otitis (prueba)']));
        $this->assertSame([], R::convertirFormatoViejo('personales', ['enfermedad_actual' => '0|']));
    }

    public function testLoQueElFormatoViejoNoConoceSeIgnoraComoHoy()
    {
        // La nota de personales (la app la manda; pediatría no la tiene), internaciones (la app no la manda) y claves nuevas.
        $this->assertSame([], R::convertirFormatoViejo('personales', ['nota' => '1|x', 'internaciones' => '1|', 'vapeo' => '1|']));
        $this->assertSame([], R::convertirFormatoViejo('familiares', ['vapeo' => '1|x']));
    }

    public function testUnValorQueNoEsTextoSeIgnora()
    {
        $this->assertSame(['hta' => 1], R::convertirFormatoViejo('familiares', ['hta' => '1|', 'dbt' => null, 'asma' => ['x']]));
    }

    // ---------------------------------------------------------------- topes del formato viejo (producción sin modo estricto)

    public function testUnTextoSobreElTopeNoSeEscribeYSeInformaConLaClaveDeLaApp()
    {
        $r = R::filtrarPorTope('familiares', ['hta' => 1, 'hta_detalle' => 'once letras', 'nota' => 'ok'], ['hta_detalle' => 10, 'nota' => 5]);
        $this->assertSame(['hta' => 1, 'nota' => 'ok'], $r['columnas']);
        $this->assertSame(['familiares.hta.detalle'], $r['no_guardados']);
    }

    public function testSinTopeInformadoVaElPorDefecto()
    {
        $r = R::filtrarPorTope('personales', ['enfermedad_actual' => str_repeat('ñ', 16384)], []);
        $this->assertSame([], $r['columnas']);
        $this->assertSame(['personales.enfermedad_actual'], $r['no_guardados']);
    }

    // ---------------------------------------------------------------- internaciones (RF-36, RF-37)

    public function testUnaInternacionSeNumeraDentroDeSuItemComoLaWeb()
    {
        $this->assertSame(1, R::numeroDeInternacion([]));
        $internaciones = [['activo' => 1], ['activo' => 1], ['activo' => 0], (object) ['activo' => '1']];
        $this->assertSame(4, R::numeroDeInternacion($internaciones));
    }

    public function testLosTextosDeUnaInternacionQueNoEntranEnSuColumna()
    {
        $campos = ['motivo' => 'once letras', 'lugar' => 'ñandú', 'duracion' => '', 'indicacion_alta' => str_repeat('a', 16384)];
        $this->assertSame(['motivo', 'indicacion_alta'], R::textosQueNoEntran($campos, ['motivo' => 10, 'lugar' => 5]));
        $this->assertSame([], R::textosQueNoEntran(['motivo' => 'ok', 'otro' => str_repeat('a', 20000)], []), 'solo los textos de internación');
    }

    public function testElItemDeUnaInternacionTieneQueSerDeEsaConsultaYPaciente()
    {
        $item = ['id' => 5, 'consulta_id' => 101, 'paciente_id' => 7, 'activo' => 1];
        $this->assertTrue(R::itemSirveParaInternacion($item, 101, 7));
        $this->assertTrue(R::itemSirveParaInternacion((object) ['id' => '5', 'consulta_id' => '101', 'paciente_id' => '7', 'activo' => '2'], '101', '7'));
        $this->assertFalse(R::itemSirveParaInternacion($item, 102, 7), 'de otra consulta');
        $this->assertFalse(R::itemSirveParaInternacion($item, 101, 8), 'de otro paciente');
        $this->assertFalse(R::itemSirveParaInternacion(array_merge($item, ['activo' => 0]), 101, 7), 'dado de baja');
        $this->assertFalse(R::itemSirveParaInternacion(null, 101, 7), 'inexistente');
    }
}
