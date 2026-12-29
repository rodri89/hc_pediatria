<?php

namespace Tests\Unit;

use App\Services\Licencia\LicenciaWebReglas as R;
use PHPUnit\Framework\TestCase;

/**
 * Spec 008 de Salud 360 (RF-6, RF-14, RF-15, RF-16, RNF-5): la licencia del médico en la web. Fila de menor id; sin fila,
 * vencida; inactiva, vencida siempre (también dentro de la ventana de aviso); por vencer; vencida que se marca inactiva;
 * vigente. «Hoy» en Argentina sin tocar la zona horaria global. Datos inventados.
 */
class LicenciaWebReglasTest extends TestCase
{
    const HOY = '2026-12-05';

    private function fila($id, $aviso, $vence, $activo = 1)
    {
        return (object) ['id' => $id, 'fecha_aviso_expiracion' => $aviso, 'fecha_expiracion_licencia' => $vence, 'activo' => $activo];
    }

    public function testSinFilaEsVencida()
    {
        $d = R::decidir([], self::HOY);
        $this->assertSame(R::VENCIDA, $d['estado']);
        $this->assertSame('sin_fila', $d['motivo']);
        $this->assertNull($d['fila']);
        $this->assertFalse($d['marcar_inactiva']);
        $this->assertFalse(R::dejaPasar($d));
    }

    public function testVigente()
    {
        $d = R::decidir([$this->fila(1, '2027-11-01', '2027-12-31')], self::HOY);
        $this->assertSame(R::VIGENTE, $d['estado']);
        $this->assertTrue(R::dejaPasar($d));
    }

    public function testPorVencerEnLosBordesDeLaVentana()
    {
        foreach ([['2026-12-05', '2026-12-31'], ['2026-12-01', '2026-12-05'], ['2026-12-01 00:00:00', '2026-12-31 00:00:00']] as $v) {
            $d = R::decidir([$this->fila(1, $v[0], $v[1])], self::HOY);
            $this->assertSame(R::POR_VENCER, $d['estado'], implode(' ', $v));
            $this->assertTrue(R::dejaPasar($d));
        }
    }

    public function testVencidaPorFechaSeMarcaInactiva()
    {
        $d = R::decidir([$this->fila(1, '2026-10-01', '2026-12-04')], self::HOY);
        $this->assertSame(R::VENCIDA, $d['estado']);
        $this->assertSame('vencio', $d['motivo']);
        $this->assertTrue($d['marcar_inactiva']);
        $this->assertFalse(R::dejaPasar($d));
        // Ya inactiva: no hace falta volver a marcarla.
        $this->assertFalse(R::decidir([$this->fila(1, '2026-10-01', '2026-12-04', 0)], self::HOY)['marcar_inactiva']);
    }

    public function testInactivaEsVencidaSiempreTambienEnLaVentanaDeAviso()
    {
        foreach ([['2026-12-01', '2026-12-31'], ['2027-11-01', '2027-12-31']] as $v) {
            $d = R::decidir([$this->fila(1, $v[0], $v[1], 0)], self::HOY);
            $this->assertSame(R::VENCIDA, $d['estado'], implode(' ', $v));
            $this->assertSame('inactiva', $d['motivo']);
            $this->assertFalse($d['marcar_inactiva']);
        }
    }

    public function testConVariasFilasMandaLaDeMenorId()
    {
        $vencida = $this->fila(7, '2026-10-01', '2026-11-30');
        $vigente = $this->fila(9, '2027-11-01', '2027-12-31');
        $d = R::decidir([$vigente, $vencida], self::HOY);
        $this->assertSame(R::VENCIDA, $d['estado']);
        $this->assertSame(7, $d['fila']->id);
        $this->assertSame(R::VIGENTE, R::decidir([$this->fila(3, '2027-11-01', '2027-12-31'), $vencida], self::HOY)['estado']);
        // También como arrays (filas de `DB::table`).
        $this->assertSame(7, R::decidir([(array) $vigente, (array) $vencida], self::HOY)['fila']->id);
    }

    public function testHoyEnArgentinaCercaDeMedianocheSinTocarLaZonaGlobal()
    {
        $antes = date_default_timezone_get();
        date_default_timezone_set('UTC');
        try {
            // 2026-12-06 02:59:59 UTC = 05/12 23:59:59 en Argentina; 03:00:00 UTC = 06/12 00:00.
            $this->assertSame('2026-12-05', R::hoyEnArgentina(gmmktime(2, 59, 59, 12, 6, 2026)));
            $this->assertSame('2026-12-06', R::hoyEnArgentina(gmmktime(3, 0, 0, 12, 6, 2026)));
            $this->assertSame('UTC', date_default_timezone_get(), 'la zona global no cambia');
            // Vence el 05/12: a las 23:59 todavía está por vencer; a las 00:00 del 06, vencida.
            $f = $this->fila(1, '2026-12-01', '2026-12-05');
            $this->assertSame(R::POR_VENCER, R::decidir([$f], R::hoyEnArgentina(gmmktime(2, 59, 59, 12, 6, 2026)))['estado']);
            $this->assertSame(R::VENCIDA, R::decidir([$f], R::hoyEnArgentina(gmmktime(3, 0, 0, 12, 6, 2026)))['estado']);
            $this->assertSame('UTC', date_default_timezone_get());
        } finally {
            date_default_timezone_set($antes);
        }
    }

    public function testFechaFuturaParaRenovar()
    {
        $this->assertTrue(R::esPosteriorAHoy('2026-12-06', self::HOY));
        $this->assertFalse(R::esPosteriorAHoy('2026-12-05', self::HOY));
        $this->assertFalse(R::esPosteriorAHoy('2026-11-30', self::HOY));
        $this->assertFalse(R::esPosteriorAHoy('', self::HOY));
        $this->assertFalse(R::esPosteriorAHoy('no es fecha', self::HOY));
    }
}
