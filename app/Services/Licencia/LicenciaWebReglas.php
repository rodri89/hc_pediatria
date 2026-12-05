<?php

namespace App\Services\Licencia;

/**
 * La licencia del médico en la web (spec 008 de Salud 360, RF-6, RF-14 a RF-16):
 *
 * - con varias filas manda la de menor id; las demás se ignoran;
 * - sin fila, **vencida** (antes daba error 500);
 * - inactiva (`activo` = 0), **vencida siempre**, también dentro de la ventana de aviso;
 * - si hoy está entre la fecha de aviso y la de vencimiento, **por vencer** (entra);
 * - si el vencimiento es anterior a hoy, **vencida**, y la fila se marca inactiva;
 * - si no, **vigente**.
 *
 * «Hoy» es la fecha en Argentina calculada con una zona explícita: nunca `date_default_timezone_set`, que cambiaría las horas
 * de todo lo que la web guarda o muestra. Es la misma tabla de casos que `LicenciaReglas` de la API Salud 360. Pura, sin base
 * de datos. Compatible con PHP 7.2.
 */
class LicenciaWebReglas
{
    const VIGENTE = 'vigente';
    const POR_VENCER = 'por_vencer';
    const VENCIDA = 'vencida';

    const ZONA = 'America/Argentina/Buenos_Aires';

    /** Fecha de hoy en Argentina (`Y-m-d`) para el instante dado (por defecto, ahora). */
    public static function hoyEnArgentina($timestamp = null)
    {
        $d = new \DateTime('@' . ($timestamp === null ? time() : (int) $timestamp));
        $d->setTimezone(new \DateTimeZone(self::ZONA));
        return $d->format('Y-m-d');
    }

    /**
     * @param array $filas filas de `medico_licencias` del médico (objetos o arrays)
     * @param string $hoy fecha de hoy en Argentina, `Y-m-d`
     * @return array `estado`, `motivo` (`sin_fila`, `inactiva`, `vencio` o null), `fila` (objeto o null) y `marcar_inactiva`
     */
    public static function decidir(array $filas, $hoy)
    {
        $primera = null;
        foreach ($filas as $f) {
            $f = (object) $f;
            if ($primera === null || (int) $f->id < (int) $primera->id) {
                $primera = $f;
            }
        }
        $r = ['estado' => self::VENCIDA, 'motivo' => 'sin_fila', 'fila' => $primera, 'marcar_inactiva' => false];
        if ($primera === null) {
            return $r;
        }
        $aviso = self::dia($primera->fecha_aviso_expiracion);
        $vence = self::dia($primera->fecha_expiracion_licencia);

        if ((int) $primera->activo === 0) {
            $r['motivo'] = 'inactiva';
        } elseif ($vence < $hoy) {
            $r['motivo'] = 'vencio';
            $r['marcar_inactiva'] = true;
        } elseif ($aviso <= $hoy) {
            $r['estado'] = self::POR_VENCER;
            $r['motivo'] = null;
        } else {
            $r['estado'] = self::VIGENTE;
            $r['motivo'] = null;
        }
        return $r;
    }

    /** Si el médico puede usar la web con esta licencia. */
    public static function dejaPasar(array $decision)
    {
        return $decision['estado'] !== self::VENCIDA;
    }

    /** RF-17: si [fecha] (`Y-m-d`) es posterior a [hoy]; una fecha que no se entiende, no. */
    public static function esPosteriorAHoy($fecha, $hoy)
    {
        $f = self::dia($fecha);
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $f)) {
            return false;
        }
        return $f > $hoy;
    }

    private static function dia($valor)
    {
        return substr(trim((string) $valor), 0, 10);
    }
}
