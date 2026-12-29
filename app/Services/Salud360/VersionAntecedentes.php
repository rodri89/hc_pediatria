<?php

namespace App\Services\Salud360;

/**
 * Marca de versión de los antecedentes de pediatría como en la web (spec 011 de Salud 360, §1.4 del plan).
 *
 * **Es el último archivo que se sube por FTP.** Mientras no está, la API responde como siempre: `GET consultas/{id}` sin
 * el bloque `antecedentes` ni `version_antecedentes`, y `PUT consultas/{id}/antecedentes` con
 * `503 antecedentes_no_disponibles` sin escribir nada; la app trata al servidor como viejo (RF-56). Así los servicios,
 * el controlador y las rutas se pueden subir antes, en cualquier orden, sin que la app nueva use algo a medio subir.
 *
 * Aunque el archivo esté, [disponible] devuelve null si falta alguna de las piezas de las que depende (por ejemplo, si
 * se subió la marca antes que un servicio): la app ve un servidor viejo en lugar de un error.
 *
 * Vive acá y no en `config/`: la configuración cacheada no ve archivos nuevos (trampa conocida del hosting).
 * Compatible con PHP 7.1.
 */
class VersionAntecedentes
{
    /** La versión que informa la API a la app (`version_antecedentes`). */
    const VERSION = 2;

    /** Lo que suben los pasos anteriores: clase, método y cantidad mínima de parámetros. */
    const DEPENDENCIAS = [
        [AntecedentesService::class, 'guardar', 2],
        [AntecedentesService::class, 'leer', 2],
        [AntecedentesService::class, 'escribirColumnas', 3],
        [AntecedentesReglas::class, 'traducir', 2],
        [AntecedentesReglas::class, 'convertirFormatoViejo', 2],
        [AntecedentesReglas::class, 'itemsALeer', 2],
        [ColumnasLegacy::class, 'topes', 1],
        [RegistrosService::class, 'leer', 3],
        [SeccionesService::class, 'guardar', 3],
        [\App\Http\Controllers\Api\Salud360\ConsultaController::class, 'guardarAntecedentes', 2],
    ];

    /**
     * La versión si todo lo que depende de ella está subido; null si falta algo.
     *
     * @param callable|null $hayRuta dice si está registrada `PUT consultas/{id}/antecedentes` (el controlador la pasa;
     *                               sin ella no se mira la ruta)
     * @return int|null
     */
    public static function disponible(callable $hayRuta = null)
    {
        return count(self::faltantes($hayRuta)) === 0 ? self::VERSION : null;
    }

    /** Lo que falta para que la versión esté disponible, con el nombre de cada pieza. */
    public static function faltantes(callable $hayRuta = null)
    {
        $out = [];
        foreach (self::DEPENDENCIAS as $d) {
            list($clase, $metodo, $parametros) = $d;
            if (!class_exists($clase) || !method_exists($clase, $metodo)
                || (new \ReflectionMethod($clase, $metodo))->getNumberOfParameters() < $parametros) {
                $out[] = self::nombre($d);
            }
        }
        if ($hayRuta !== null && !$hayRuta()) {
            $out[] = 'ruta PUT consultas/{id}/antecedentes';
        }
        return $out;
    }

    /** Los nombres de las dependencias (`AntecedentesService::guardar`, ...), para la documentación y los tests. */
    public static function nombresDeDependencias()
    {
        return array_map([self::class, 'nombre'], self::DEPENDENCIAS);
    }

    private static function nombre(array $d)
    {
        $partes = explode('\\', $d[0]);
        return end($partes) . '::' . $d[1];
    }
}
