<?php

namespace App\Services\Salud360;

/**
 * La cartera del médico en `GET pacientes?desde=&limite=`: qué página se pide y si quedan más. La app la pide de a 300
 * (`PacientesHcRepository.PAGINA_PACIENTES`) y lee `hay_mas` como número (`HcCarteraPagina`).
 *
 * Pura, sin base de datos. Compatible con PHP 7.1.
 */
class CarteraReglas
{
    const LIMITE = 300;

    /** `desde` (0 si no es un entero ≥ 0) y `limite` (300 si no es un entero > 0; nunca más de 300). */
    public static function pagina($desde, $limite)
    {
        $d = self::entero($desde);
        $l = self::entero($limite);
        return [
            'desde' => $d === null || $d < 0 ? 0 : $d,
            'limite' => $l === null || $l <= 0 ? self::LIMITE : min($l, self::LIMITE),
        ];
    }

    /** `hay_mas` como número (0 o 1). */
    public static function hayMas($desde, $cantidad, $total)
    {
        return $desde + $cantidad < $total ? 1 : 0;
    }

    private static function entero($valor)
    {
        if (is_int($valor)) {
            return $valor;
        }
        if (is_string($valor) && preg_match('/^-?\d+$/', $valor)) {
            return (int) $valor;
        }
        return null;
    }
}
