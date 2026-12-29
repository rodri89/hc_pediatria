<?php

namespace App\Services\Salud360;

use App\Services\Licencia\LicenciaWebReglas;

/**
 * La licencia del médico en la API Salud 360 de pediatría, con la regla de la spec 008 de Salud 360. La decisión es la
 * **misma** que aplica la web ([LicenciaWebReglas]), así la web y la app nunca deciden distinto:
 *
 * - con varias filas manda la de menor id; sin fila, vencida;
 * - inactiva es vencida siempre, también dentro de la ventana de aviso (RF-15);
 * - si hoy (Argentina) está entre el aviso y el vencimiento, por vencer (entra); vencida por fecha, se marca inactiva.
 *
 * Además, lo que viaja hacia la app: la licencia en `auth/perfil` y en el rechazo `403 licencia_vencida` (spec 004), y el
 * panel de licencias del administrador (`GET licencias`, `PUT licencias/{medicoIdTobb}`), donde renovar a futuro reactiva
 * (RF-30). Mismo contrato que la API de odontología. Pura, sin base de datos. Compatible con PHP 7.1.
 */
class LicenciaApiReglas
{
    const TIPO_ADMIN = 1;
    const TIPO_MEDICO = 2;

    /** La decisión de la web, tal cual (`estado`, `motivo`, `fila`, `marcar_inactiva`). */
    public static function decidir(array $filas, $hoy)
    {
        return LicenciaWebReglas::decidir($filas, $hoy);
    }

    public static function dejaPasar(array $decision)
    {
        return LicenciaWebReglas::dejaPasar($decision);
    }

    /** `licencia` de `GET auth/perfil` para el médico que entró (vigente o por vencer). */
    public static function paraElPerfil(array $decision)
    {
        $f = $decision['fila'];
        return [
            'vence' => self::dia($f->fecha_expiracion_licencia),
            'aviso_desde' => self::dia($f->fecha_aviso_expiracion),
            'por_vencer' => $decision['estado'] === LicenciaWebReglas::POR_VENCER,
        ];
    }

    /** `licencia` del rechazo `403 licencia_vencida`: la fecha, o null si el médico no tiene ninguna fila. */
    public static function paraElRechazo(array $decision)
    {
        if ($decision['fila'] === null) {
            return null;
        }
        return ['vence' => self::dia($decision['fila']->fecha_expiracion_licencia), 'vencida' => true];
    }

    /**
     * `GET licencias`: una por médico vinculado (usuario médico activo con número de turnos > 0), con la licencia que manda
     * (la de menor id) y cuántas filas tiene; aparte, los vinculados sin fila y los números repetidos en más de un usuario
     * (a esos no se les informa ni se les guarda licencia). Ordenado por número de médico.
     *
     * @param array $usuarios filas de `users` (`id`, `medico_id_tobb`, `usuario_tipo`, `activo`)
     * @param array $licencias filas de `medico_licencias`
     */
    public static function listar(array $usuarios, array $licencias, $hoy)
    {
        $porNumero = [];
        foreach ($usuarios as $u) {
            $u = (object) $u;
            $numero = (int) $u->medico_id_tobb;
            if ($numero > 0 && (int) $u->usuario_tipo === self::TIPO_MEDICO && (int) $u->activo === 1) {
                $porNumero[$numero][] = (int) $u->id;
            }
        }
        ksort($porNumero);
        $filasPorUsuario = [];
        foreach ($licencias as $l) {
            $l = (object) $l;
            $filasPorUsuario[(int) $l->medico_user_id][] = $l;
        }
        $r = ['licencias' => [], 'medicos_sin_licencia' => [], 'medicos_duplicados' => []];
        foreach ($porNumero as $numero => $ids) {
            if (count($ids) > 1) {
                $r['medicos_duplicados'][] = $numero;
                continue;
            }
            $filas = isset($filasPorUsuario[$ids[0]]) ? $filasPorUsuario[$ids[0]] : [];
            if (count($filas) === 0) {
                $r['medicos_sin_licencia'][] = $numero;
                continue;
            }
            $r['licencias'][] = self::paraLaApp($numero, self::filaAEditar($filas), count($filas), $hoy);
        }
        return $r;
    }

    /** La licencia como la lee la app (`HcLicenciaRemota`), con `vencida` y `por_vencer` por la regla de la web, más `filas`. */
    public static function paraLaApp($medicoIdTobb, $fila, $cantidadDeFilas, $hoy)
    {
        $fila = (object) $fila;
        $estado = self::decidir([$fila], $hoy)['estado'];
        $importe = trim((string) $fila->importe);
        return [
            'medico_id_tobb' => (int) $medicoIdTobb,
            'vence' => self::dia($fila->fecha_expiracion_licencia),
            'aviso_desde' => self::dia($fila->fecha_aviso_expiracion),
            'importe' => is_numeric($importe) ? (float) $importe : 0.0,
            'activo' => (int) $fila->activo === 0 ? 0 : 1,
            'vencida' => $estado === LicenciaWebReglas::VENCIDA ? 1 : 0,
            'por_vencer' => $estado === LicenciaWebReglas::POR_VENCER ? 1 : 0,
            'filas' => (int) $cantidadDeFilas,
        ];
    }

    /**
     * Cuerpo de `PUT licencias/{medicoIdTobb}` (`HcLicenciaRequest` de la app): `vence` y `aviso_desde` (`Y-m-d`), `importe`
     * (≥ 0, hasta dos decimales) y `activo` (0 o 1). `['datos' => columnas]` o `['error' => 'datos_invalidos', 'mensaje']`.
     */
    public static function validar(array $cuerpo)
    {
        $faltan = [];
        $vence = self::fecha(isset($cuerpo['vence']) ? $cuerpo['vence'] : null);
        if ($vence === null) {
            $faltan[] = '«vence» (fecha aaaa-mm-dd)';
        }
        $aviso = self::fecha(isset($cuerpo['aviso_desde']) ? $cuerpo['aviso_desde'] : null);
        if ($aviso === null) {
            $faltan[] = '«aviso_desde» (fecha aaaa-mm-dd)';
        }
        $importe = self::importe(array_key_exists('importe', $cuerpo) ? $cuerpo['importe'] : null);
        if ($importe === null) {
            $faltan[] = '«importe» (número mayor o igual a 0, hasta dos decimales)';
        }
        $activo = self::activo(array_key_exists('activo', $cuerpo) ? $cuerpo['activo'] : null);
        if ($activo === null) {
            $faltan[] = '«activo» (0 o 1)';
        }
        if (count($faltan) > 0) {
            return ['error' => 'datos_invalidos', 'mensaje' => 'Datos de la licencia inválidos: ' . implode(', ', $faltan) . '.'];
        }
        return ['datos' => [
            'fecha_aviso_expiracion' => $aviso,
            'fecha_expiracion_licencia' => $vence,
            'importe' => $importe,
            'activo' => $activo,
        ]];
    }

    /**
     * Spec 008 (RF-30): las columnas a guardar. Renovar —un vencimiento posterior a hoy y distinto del anterior— deja la
     * licencia activa, salvo que en ese mismo guardado se la marque inactiva (estaba activa y llega `activo` = 0: manda lo
     * explícito). Al crear, lo que llega.
     */
    public static function aGuardar(array $datos, $anterior, $hoy)
    {
        if ($anterior === null) {
            return $datos;
        }
        $anterior = (object) $anterior;
        $estabaActiva = (int) $anterior->activo !== 0;
        $vence = $datos['fecha_expiracion_licencia'];
        $renueva = $vence > $hoy && $vence !== self::dia($anterior->fecha_expiracion_licencia);
        if ($renueva && !$estabaActiva) {
            $datos['activo'] = 1;
        }
        return $datos;
    }

    /** La fila que se edita y que manda: la de menor id, o null si hay que crear una (nunca una segunda). */
    public static function filaAEditar(array $filas)
    {
        $primera = null;
        foreach ($filas as $f) {
            $f = (object) $f;
            if ($primera === null || (int) $f->id < (int) $primera->id) {
                $primera = $f;
            }
        }
        return $primera;
    }

    private static function dia($valor)
    {
        return substr(trim((string) $valor), 0, 10);
    }

    private static function fecha($valor)
    {
        if (!is_string($valor) || !preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $valor, $m)) {
            return null;
        }
        return checkdate((int) $m[2], (int) $m[3], (int) $m[1]) ? $valor : null;
    }

    /** El importe como lo guarda la columna de texto: «15000» o «1500.50». */
    private static function importe($valor)
    {
        if (is_int($valor)) {
            $centavos = $valor * 100;
        } elseif (is_float($valor)) {
            if (abs(round($valor, 2) - $valor) > 1e-9) {
                return null;
            }
            $centavos = (int) round($valor * 100);
        } elseif (is_string($valor) && preg_match('/^(\d+)(?:\.(\d{1,2}))?$/', trim($valor), $m)) {
            $centavos = (int) $m[1] * 100 + (int) str_pad(isset($m[2]) ? $m[2] : '', 2, '0');
        } else {
            return null;
        }
        if ($centavos < 0) {
            return null;
        }
        if ($centavos % 100 === 0) {
            return (string) intdiv($centavos, 100);
        }
        return intdiv($centavos, 100) . '.' . str_pad((string) ($centavos % 100), 2, '0', STR_PAD_LEFT);
    }

    private static function activo($valor)
    {
        if ($valor === true || $valor === 1 || $valor === '1') {
            return 1;
        }
        if ($valor === false || $valor === 0 || $valor === '0') {
            return 0;
        }
        return null;
    }
}
