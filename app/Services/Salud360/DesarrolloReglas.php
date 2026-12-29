<?php

namespace App\Services\Salud360;

/**
 * El desarrollo madurativo del paciente como lo muestra la web (spec 012 de Salud 360). La web junta los hitos de todas
 * las consultas del paciente; la app los recibe en el bloque `desarrollo_paciente` de `GET consultas/{id}`.
 *
 * Cada fila es una de `desarrollo_madurativo_pacientes` con su consulta (LEFT JOIN), con las claves `id`, `hito`,
 * `checked`, `activo` (de la fila), `consulta_id`, `consulta_existe` (la consulta está y es del mismo paciente),
 * `consulta_activo` y `consulta_fecha` (`created_at`, la fecha clínica). Acepta los valores como texto, como los
 * devuelve la base.
 *
 * Una fila cuenta (D11) si está activa, su `checked` es 0 (no logrado) o 1 (logrado), no es la observación y su
 * consulta existe, no es la 0 y no está dada de baja (D2: abiertas o cerradas, de cualquier médico, anteriores o
 * posteriores).
 *
 * Pura, sin base de datos. Compatible con PHP 7.1.
 */
class DesarrolloReglas
{
    const PREFIJO_HITO = 'dm_';

    /**
     * Por hito, el valor de la consulta más reciente que lo tiene (D1, D8): por día de la consulta y, a igual día, la de
     * id mayor (sin mirar la hora ni el id de la fila). Un «no logrado» más reciente tapa a un logrado más viejo.
     *
     * @param array $filas
     * @param int|string|null $idObservacion el hito «Observacion» del catálogo (null si no lo tiene)
     * @return array `['dm_<hito>' => ['valor' => '0'|'1', 'consulta_id' => '<id>', 'fecha' => 'AAAA-MM-DD']]`, por hito
     */
    public static function valoresDelPaciente(array $filas, $idObservacion)
    {
        $ganadoras = [];
        foreach ($filas as $f) {
            if (!self::cuenta($f, $idObservacion)) {
                continue;
            }
            $hito = (int) $f['hito'];
            $dia = self::dia($f['consulta_fecha']);
            $consulta = (int) $f['consulta_id'];
            if (isset($ganadoras[$hito])) {
                $g = $ganadoras[$hito];
                $masNueva = strcmp($dia, $g['dia']) > 0 || ($dia === $g['dia'] && $consulta > $g['consulta']);
                if (!$masNueva) {
                    continue;
                }
            }
            $ganadoras[$hito] = ['valor' => (int) $f['checked'], 'consulta' => $consulta, 'dia' => $dia];
        }
        ksort($ganadoras);
        $out = [];
        foreach ($ganadoras as $hito => $g) {
            $out[self::PREFIJO_HITO . $hito] = [
                'valor' => (string) $g['valor'],
                'consulta_id' => (string) $g['consulta'],
                'fecha' => $g['dia'],
            ];
        }
        return $out;
    }

    /**
     * Por consulta, el tramo (`mes` del catálogo) del hito de su fila de menor id, contando los «no logrado», como la web
     * (D10). Solo las filas que cuentan; un hito que el catálogo no tiene no da tramo.
     *
     * @param array $filas
     * @param array $mesDeHito `[id del hito => mes]` del catálogo
     * @param int|string|null $idObservacion
     * @return array `['<consulta_id>' => mes]`, por consulta
     */
    public static function tramosPorConsulta(array $filas, array $mesDeHito, $idObservacion = null)
    {
        $primera = [];
        foreach ($filas as $f) {
            $hito = (int) $f['hito'];
            if (!self::cuenta($f, $idObservacion) || !isset($mesDeHito[$hito])) {
                continue;
            }
            $consulta = (int) $f['consulta_id'];
            $id = (int) $f['id'];
            if (!isset($primera[$consulta]) || $id < $primera[$consulta]['id']) {
                $primera[$consulta] = ['id' => $id, 'mes' => (int) $mesDeHito[$hito]];
            }
        }
        ksort($primera);
        $out = [];
        foreach ($primera as $consulta => $p) {
            $out[(string) $consulta] = $p['mes'];
        }
        return $out;
    }

    /** Versión del bloque `desarrollo_paciente`. */
    const VERSION_BLOQUE = 1;

    /**
     * El bloque `desarrollo_paciente` de `GET consultas/{id}` (spec 012, T3): los valores y los tramos de todas las
     * consultas del paciente que cuentan, con la consulta pedida incluida (D13). Cada fila trae además el `mes` del
     * catálogo de su hito (null si el catálogo no lo tiene). `valores` y `tramos` son objetos también vacíos, para que el
     * JSON siempre tenga la misma forma.
     *
     * @return array `['version' => 1, 'valores' => object, 'tramos' => object]`
     */
    public static function bloque(array $filas, $idObservacion)
    {
        $mesDeHito = [];
        foreach ($filas as $f) {
            if (isset($f['mes']) && $f['mes'] !== null && $f['mes'] !== '') {
                $mesDeHito[(int) $f['hito']] = (int) $f['mes'];
            }
        }
        return [
            'version' => self::VERSION_BLOQUE,
            'valores' => (object) self::valoresDelPaciente($filas, $idObservacion),
            'tramos' => (object) self::tramosPorConsulta($filas, $mesDeHito, $idObservacion),
        ];
    }

    /** Si la fila cuenta para el paciente (D2, D11). */
    private static function cuenta(array $f, $idObservacion)
    {
        if (isset($f['activo']) && (int) $f['activo'] !== 1) {
            return false;
        }
        $checked = (string) $f['checked'];
        if ($checked !== '0' && $checked !== '1') {
            return false;
        }
        if ($idObservacion !== null && (int) $f['hito'] === (int) $idObservacion) {
            return false;
        }
        if ((int) $f['consulta_id'] <= 0 || empty($f['consulta_existe'])) {
            return false;
        }
        return (int) $f['consulta_activo'] !== 0;
    }

    /** `AAAA-MM-DD` de la fecha (o fecha y hora) de la consulta. */
    private static function dia($fecha)
    {
        return substr((string) $fecha, 0, 10);
    }
}
