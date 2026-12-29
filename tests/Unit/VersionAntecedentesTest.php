<?php

namespace Tests\Unit;

use App\Services\Salud360\VersionAntecedentes;
use PHPUnit\Framework\TestCase;

/**
 * La marca de versión de los antecedentes nuevos (spec 011 de Salud 360, T7; §1.4 del plan): es el último archivo que se
 * sube y solo da la versión si ya está todo lo que depende de ella. Sin base de datos ni Laravel.
 */
class VersionAntecedentesTest extends TestCase
{
    public function testLaVersionEsLaDos()
    {
        $this->assertSame(2, VersionAntecedentes::VERSION);
    }

    public function testConTodoSubidoNoFaltaNadaYDaLaVersion()
    {
        $this->assertSame([], VersionAntecedentes::faltantes());
        $this->assertSame(2, VersionAntecedentes::disponible());
    }

    public function testSinLaRutaNuevaNoDaVersionAunqueEsteLaMarca()
    {
        $this->assertNull(VersionAntecedentes::disponible(function () {
            return false;
        }));
        $this->assertSame(['ruta PUT consultas/{id}/antecedentes'], VersionAntecedentes::faltantes(function () {
            return false;
        }));
        $this->assertSame(2, VersionAntecedentes::disponible(function () {
            return true;
        }));
    }

    public function testLasDependenciasNombranLoQueSubenLosPasosAnteriores()
    {
        $nombres = implode(' ', VersionAntecedentes::nombresDeDependencias());
        foreach (['AntecedentesService::guardar', 'AntecedentesService::leer', 'ColumnasLegacy::topes',
                     'AntecedentesReglas::convertirFormatoViejo', 'RegistrosService::leer', 'ConsultaController::guardarAntecedentes'] as $d) {
            $this->assertContains($d, $nombres);
        }
    }
}
