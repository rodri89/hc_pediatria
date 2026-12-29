<?php

namespace Tests\Unit;

use App\Services\Licencia\LicenciaWebReglas;
use App\Services\Salud360\LicenciaApiReglas;
use PHPUnit\Framework\TestCase;

/**
 * La licencia del médico en la API Salud 360 de pediatría con la regla de la spec 008 de Salud 360 (la misma que la web,
 * `LicenciaWebReglas`): la decisión, lo que viaja en `auth/perfil` y en el rechazo `403 licencia_vencida`, y el panel de
 * licencias del administrador (listar, validar y la reactivación al renovar, RF-30). Sin base de datos. Datos inventados.
 */
class LicenciaApiReglasTest extends TestCase
{
    const HOY = '2026-12-29';

    private static function fila($id, $vence, $aviso, $activo = 1, $usuario = 900900, $importe = '15000')
    {
        return (object) ['id' => $id, 'medico_user_id' => $usuario, 'fecha_expiracion_licencia' => $vence,
            'fecha_aviso_expiracion' => $aviso, 'importe' => $importe, 'activo' => $activo];
    }

    // ------------------------------------------------------------------ la decisión es la de la web

    public function testDecideIgualQueLaWeb()
    {
        $casos = [
            'sin fila' => [],
            'vigente' => [self::fila(1, '2027-06-01', '2027-05-01')],
            'por vencer' => [self::fila(1, '2027-01-10', '2026-12-20')],
            'vencida por fecha' => [self::fila(1, '2026-12-28', '2026-12-01')],
            'inactiva en la ventana' => [self::fila(1, '2027-01-10', '2026-12-20', 0)],
            'inactiva y lejana' => [self::fila(1, '2027-06-01', '2027-05-01', 0)],
            'varias filas: la de menor id' => [self::fila(5, '2027-06-01', '2027-05-01'), self::fila(2, '2026-01-01', '2025-12-01')],
        ];
        foreach ($casos as $nombre => $filas) {
            $this->assertSame(LicenciaWebReglas::decidir($filas, self::HOY), LicenciaApiReglas::decidir($filas, self::HOY), $nombre);
        }
        $this->assertSame(LicenciaWebReglas::VENCIDA, LicenciaApiReglas::decidir([self::fila(1, '2027-01-10', '2026-12-20', 0)], self::HOY)['estado'],
            'RF-15: inactiva es vencida también dentro de la ventana de aviso');
        $d = LicenciaApiReglas::decidir([self::fila(1, '2026-12-28', '2026-12-01')], self::HOY);
        $this->assertTrue($d['marcar_inactiva'], 'vencida por fecha: la fila se marca inactiva, como la web');
        $this->assertSame(2, LicenciaApiReglas::decidir([self::fila(5, '2027-06-01', '2027-05-01'), self::fila(2, '2026-01-01', '2025-12-01')], self::HOY)['fila']->id);
    }

    public function testDejaPasarSoloVigenteOPorVencer()
    {
        $this->assertTrue(LicenciaApiReglas::dejaPasar(LicenciaApiReglas::decidir([self::fila(1, '2027-06-01', '2027-05-01')], self::HOY)));
        $this->assertTrue(LicenciaApiReglas::dejaPasar(LicenciaApiReglas::decidir([self::fila(1, '2027-01-10', '2026-12-20')], self::HOY)));
        $this->assertFalse(LicenciaApiReglas::dejaPasar(LicenciaApiReglas::decidir([], self::HOY)), 'sin fila no entra');
        $this->assertFalse(LicenciaApiReglas::dejaPasar(LicenciaApiReglas::decidir([self::fila(1, '2027-06-01', '2027-05-01', 0)], self::HOY)));
    }

    // ------------------------------------------------------------------ perfil y rechazo (contrato de la app, spec 004)

    public function testElPerfilLlevaVenceAvisoYPorVencer()
    {
        $this->assertSame(['vence' => '2027-01-10', 'aviso_desde' => '2026-12-20', 'por_vencer' => true],
            LicenciaApiReglas::paraElPerfil(LicenciaApiReglas::decidir([self::fila(1, '2027-01-10 00:00:00', '2026-12-20')], self::HOY)));
        $this->assertSame(['vence' => '2027-06-01', 'aviso_desde' => '2027-05-01', 'por_vencer' => false],
            LicenciaApiReglas::paraElPerfil(LicenciaApiReglas::decidir([self::fila(1, '2027-06-01', '2027-05-01')], self::HOY)));
    }

    public function testElRechazoLlevaLaFechaONullSinFila()
    {
        $this->assertNull(LicenciaApiReglas::paraElRechazo(LicenciaApiReglas::decidir([], self::HOY)), 'sin fila: licencia null (la app lo distingue)');
        $this->assertSame(['vence' => '2026-12-28', 'vencida' => true],
            LicenciaApiReglas::paraElRechazo(LicenciaApiReglas::decidir([self::fila(1, '2026-12-28', '2026-12-01')], self::HOY)));
    }

    // ------------------------------------------------------------------ panel del administrador

    public function testListarUnaPorMedicoVinculadoConLaFormaQueLeeLaApp()
    {
        $usuarios = [
            ['id' => 900900, 'medico_id_tobb' => 77, 'usuario_tipo' => 2, 'activo' => 1],
            ['id' => 900901, 'medico_id_tobb' => 78, 'usuario_tipo' => 2, 'activo' => 1],   // sin fila
            ['id' => 900902, 'medico_id_tobb' => 79, 'usuario_tipo' => 2, 'activo' => 1],   // número repetido
            ['id' => 900903, 'medico_id_tobb' => 79, 'usuario_tipo' => 2, 'activo' => 1],
            ['id' => 900904, 'medico_id_tobb' => 80, 'usuario_tipo' => 2, 'activo' => 0],   // usuario dado de baja
            ['id' => 900905, 'medico_id_tobb' => 0, 'usuario_tipo' => 2, 'activo' => 1],    // sin vincular
            ['id' => 900906, 'medico_id_tobb' => 81, 'usuario_tipo' => 1, 'activo' => 1],   // administrador
        ];
        $licencias = [
            self::fila(12, '2026-12-28', '2026-12-01', 1, 900900, '1500.50'),
            self::fila(10, '2027-01-10', '2026-12-20', 1, 900900, '15000'),  // la de menor id manda
            self::fila(13, '2027-06-01', '2027-05-01', 1, 900904),
        ];
        $r = LicenciaApiReglas::listar($usuarios, $licencias, self::HOY);
        $this->assertSame([[
            'medico_id_tobb' => 77, 'vence' => '2027-01-10', 'aviso_desde' => '2026-12-20', 'importe' => 15000.0,
            'activo' => 1, 'vencida' => 0, 'por_vencer' => 1, 'filas' => 2,
        ]], $r['licencias']);
        $this->assertSame([78], $r['medicos_sin_licencia']);
        $this->assertSame([79], $r['medicos_duplicados']);
    }

    public function testLaLicenciaParaLaAppMarcaVencidaYPorVencerConLaRegla()
    {
        $inactivaEnVentana = LicenciaApiReglas::paraLaApp(77, self::fila(1, '2027-01-10', '2026-12-20', 0), 1, self::HOY);
        $this->assertSame(1, $inactivaEnVentana['vencida']);
        $this->assertSame(0, $inactivaEnVentana['por_vencer'], 'RF-15');
        $this->assertSame(1500.5, LicenciaApiReglas::paraLaApp(77, self::fila(1, '2027-06-01', '2027-05-01', 1, 1, '1500.50'), 1, self::HOY)['importe']);
        $this->assertSame(0.0, LicenciaApiReglas::paraLaApp(77, self::fila(1, '2027-06-01', '2027-05-01', 1, 1, 'abc'), 1, self::HOY)['importe']);
    }

    public function testValidarElCuerpoDelPut()
    {
        $ok = LicenciaApiReglas::validar(['vence' => '2027-06-01', 'aviso_desde' => '2027-05-01', 'importe' => 1500.5, 'activo' => 1]);
        $this->assertSame(['datos' => ['fecha_aviso_expiracion' => '2027-05-01', 'fecha_expiracion_licencia' => '2027-06-01', 'importe' => '1500.50', 'activo' => 1]], $ok);
        $this->assertSame('15000', LicenciaApiReglas::validar(['vence' => '2027-06-01', 'aviso_desde' => '2027-05-01', 'importe' => 15000, 'activo' => 0])['datos']['importe']);
        foreach ([
            'falta todo' => [],
            'fecha inválida' => ['vence' => '2027-02-30', 'aviso_desde' => '2027-05-01', 'importe' => 1, 'activo' => 1],
            'importe negativo' => ['vence' => '2027-06-01', 'aviso_desde' => '2027-05-01', 'importe' => -1, 'activo' => 1],
            'tres decimales' => ['vence' => '2027-06-01', 'aviso_desde' => '2027-05-01', 'importe' => 1.234, 'activo' => 1],
            'activo raro' => ['vence' => '2027-06-01', 'aviso_desde' => '2027-05-01', 'importe' => 1, 'activo' => 2],
        ] as $nombre => $cuerpo) {
            $r = LicenciaApiReglas::validar($cuerpo);
            $this->assertSame('datos_invalidos', isset($r['error']) ? $r['error'] : null, $nombre);
        }
    }

    public function testRenovarAFuturoReactivaSalvoInactivaExplicita()
    {
        $inactiva = self::fila(1, '2026-12-28', '2026-12-01', 0);
        $renovar = ['fecha_aviso_expiracion' => '2027-11-01', 'fecha_expiracion_licencia' => '2027-12-01', 'importe' => '15000', 'activo' => 0];
        $this->assertSame(1, LicenciaApiReglas::aGuardar($renovar, $inactiva, self::HOY)['activo'], 'RF-30: renovar a futuro la deja activa');

        $activa = self::fila(1, '2027-06-01', '2027-05-01', 1);
        $this->assertSame(0, LicenciaApiReglas::aGuardar($renovar, $activa, self::HOY)['activo'], 'estaba activa y llega inactiva: manda lo explícito');

        $mismaFecha = $renovar + [];
        $mismaFecha['fecha_expiracion_licencia'] = '2026-12-28';
        $this->assertSame(0, LicenciaApiReglas::aGuardar($mismaFecha, $inactiva, self::HOY)['activo'], 'misma fecha: no es renovar');
        $pasada = $renovar;
        $pasada['fecha_expiracion_licencia'] = '2026-12-01';
        $this->assertSame(0, LicenciaApiReglas::aGuardar($pasada, $inactiva, self::HOY)['activo'], 'fecha anterior a hoy: no reactiva');
        $hoy = $renovar;
        $hoy['fecha_expiracion_licencia'] = self::HOY;
        $this->assertSame(0, LicenciaApiReglas::aGuardar($hoy, $inactiva, self::HOY)['activo'], 'hoy no es posterior a hoy');
        $this->assertSame($renovar, LicenciaApiReglas::aGuardar($renovar, null, self::HOY), 'al crear, lo que llega');
    }

    public function testLaFilaAEditarEsLaDeMenorId()
    {
        $this->assertNull(LicenciaApiReglas::filaAEditar([]));
        $this->assertSame(3, LicenciaApiReglas::filaAEditar([self::fila(7, '2027-01-01', '2026-12-01'), self::fila(3, '2027-01-01', '2026-12-01')])->id);
    }
}
