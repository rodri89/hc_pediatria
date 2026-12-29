<?php
/**
 * Pruebas por HTTP del bloque `antecedentes` de `GET consultas/{id}` (spec 011 de Salud 360, T5) contra la base
 * descartable `hc_pediatrica_t011` con los datos de `cargar.sql` y `cargar_http.sql`, recién cargados. Solo lee.
 *
 * Uso (ver md/SALUD360_011_VERIFICACIONES.md §6):
 *   T011_URL=... T011_TOKEN=... T011_CNF=... [T011_ANTES=<carpeta>] php database/salud360_t011/probar_t5.php sin_version
 *   T011_URL=... T011_TOKEN=... T011_CNF=... [T011_ANTES=<carpeta>] php database/salud360_t011/probar_t5.php con_version
 *
 * T011_ANTES: carpeta con las respuestas de `GET consultas/<id>` guardadas con el código de antes de T5 (`<id>.json`,
 * cuerpo y en la última línea el status). Sin la marca, la respuesta tiene que ser idéntica byte a byte; con la marca,
 * idéntica salvo lo que se suma (`version_antecedentes`, `antecedentes` e `item_id` en las internaciones).
 */

require __DIR__ . '/comun.php';

const CONSULTAS = [900101, 900103, 900105, 900109, 900110, 900111, 900301, 900201];

function antes($consulta)
{
    $dir = (string) getenv('T011_ANTES');
    if ($dir === '' || !is_file("$dir/$consulta.json")) {
        return null;
    }
    $texto = file_get_contents("$dir/$consulta.json");
    $corte = strrpos($texto, "\n");
    return [(int) substr($texto, $corte + 1), substr($texto, 0, $corte)];
}

/** La respuesta sin lo que suma T5, para compararla con la de antes. */
function sinLoNuevo(array $j)
{
    unset($j['version_antecedentes'], $j['antecedentes']);
    if (isset($j['registros'])) {
        foreach ($j['registros'] as $k => $r) {
            unset($j['registros'][$k]['item_id']);
        }
    }
    return $j;
}

$fotoInicial = foto();

if ($modo === 'sin_version') {
    foreach (CONSULTAS as $consulta) {
        caso("sin la marca, consulta $consulta: ni bloque, ni marca, ni item_id; igual a la de antes", function ($ok) use ($consulta) {
            list($s, $j, $texto) = pedir('GET', "consultas/$consulta");
            if ($s === 200) {
                $ok(!array_key_exists('antecedentes', $j) && !array_key_exists('version_antecedentes', $j), 'trae lo nuevo');
                foreach ($j['registros'] as $r) {
                    $ok(!array_key_exists('item_id', $r), 'item_id en ' . $r['tipo']);
                }
            }
            $a = antes($consulta);
            if ($a !== null) {
                $ok($a[0] === $s && $a[1] === $texto, 'distinta de la de antes');
            }
        });
    }
} else {
    $leer = function ($consulta) {
        list($s, $j) = pedir('GET', "consultas/$consulta");
        return [$s, $j, isset($j['antecedentes']) ? $j['antecedentes'] : null];
    };

    foreach (CONSULTAS as $consulta) {
        caso("con la marca, consulta $consulta: lo de antes sigue igual y solo se suma", function ($ok) use ($consulta) {
            list($s, $j) = pedir('GET', "consultas/$consulta");
            $a = antes($consulta);
            if ($a !== null) {
                $ok($a[0] === $s, 'status');
                if ($s === 200) {
                    $ok(sinLoNuevo($j) === json_decode($a[1], true), 'cambió algo que ya estaba');
                }
            }
            if ($s === 200) {
                $ok($j['version_antecedentes'] === 2 && $j['antecedentes']['version'] === 2, 'marca');
            }
        });
    }

    caso('consulta abierta 900109: los ítems de la web más el propio en 0, en orden número e id', function ($ok) use ($leer) {
        list(, , $b) = $leer(900109);
        $ids = array_column($b['personales'], 'id');
        $ok($ids === ['900409', '900401', '900402', '900403', '900404', '900405', '900406', '900407', '900408'], 'ids ' . json_encode($ids));
        $ok(array_column($b['personales'], 'numero') === [0, 1, 2, 3, 4, 5, 6, 7, 8], 'números');
        $deEsta = array_column($b['personales'], 'de_esta_consulta');
        $ok($deEsta === [true, false, false, false, false, false, false, false, false], 'de_esta_consulta ' . json_encode($deEsta));
        $ok(!in_array('900410', $ids, true), 'trae el de la consulta borrada');
        $ok($b['personales'][1]['fecha'] === '2026-01-05' && $b['personales'][1]['consulta_id'] === '900101', 'fecha o consulta');
    });

    caso('cada ítem exactamente como está en su fila (tres estados, detalle con | y salto de línea)', function ($ok) use ($leer) {
        list(, , $b) = $leer(900109);
        $item = $b['personales'][3];
        $ok($item['id'] === '900403', 'orden');
        $ok($item['campos'] === [
            'enfermedad_actual' => ['texto' => ''],
            'internaciones' => ['estado' => 'si'],
            'alergias' => ['estado' => 'sin_cargar', 'detalle' => ''],
            'qx' => ['estado' => 'sin_cargar', 'detalle' => ''],
            'traumatismos' => ['estado' => 'si', 'detalle' => "Fractura de prueba | con barra\ny salto de línea"],
            'transfusiones' => ['estado' => 'sin_cargar', 'detalle' => ''],
            'otro' => ['estado' => 'sin_cargar', 'detalle' => ''],
        ], 'campos ' . json_encode($item['campos'], JSON_UNESCAPED_UNICODE));
        $ok($b['personales'][2]['campos']['alergias'] === ['estado' => 'no', 'detalle' => ''], 'el «no» del ítem 2');
    });

    caso('consulta cerrada 900105: el ítem de una consulta abierta ajena no entra y marca el propio', function ($ok) use ($leer) {
        list(, , $b) = $leer(900105);
        $ids = array_column($b['personales'], 'id');
        $ok($ids === ['900401', '900402', '900403', '900404', '900405', '900406', '900407', '900408'], 'ids ' . json_encode($ids));
        $ok($b['personales'][4]['de_esta_consulta'] === true && count(array_filter(array_column($b['personales'], 'de_esta_consulta'))) === 1, 'de_esta_consulta');
    });

    caso('familiares: vigente = activa de mayor id sin mirar la consulta; propia = la de la consulta', function ($ok) use ($leer) {
        list(, , $b) = $leer(900105);
        $ok($b['familiares']['vigente']['id'] === '900603' && $b['familiares']['vigente']['consulta_id'] === '900109', 'vigente');
        $ok($b['familiares']['propia']['id'] === '900602', 'propia');
        $ok($b['familiares']['propia']['nota'] === ['texto' => "Nota vigente de prueba:\nsegunda línea | con barra"], 'nota de la propia');
        $ok($b['familiares']['propia']['campos']['dbt'] === ['estado' => 'si', 'detalle' => 'Tío materno (prueba)'], 'dbt');
        $ok($b['familiares']['propia']['campos']['asma'] === ['estado' => 'no', 'detalle' => ''], 'asma');
        $ok(count($b['familiares']['vigente']['campos']) === 14, '14 casillas');
        list(, , $b) = $leer(900109);
        $ok($b['familiares']['propia']['id'] === '900603' && $b['familiares']['vigente']['id'] === '900603', 'la propia que es la vigente');
        list(, , $b) = $leer(900106);
        $ok($b['familiares']['propia'] === null && $b['familiares']['vigente']['id'] === '900603', 'sin propia');
    });

    caso('paciente sin antecedentes (900301): lista vacía y sin fichas', function ($ok) use ($leer) {
        list($s, , $b) = $leer(900301);
        $ok($s === 200 && $b['personales'] === [] && $b['familiares'] === ['vigente' => null, 'propia' => null], json_encode($b['familiares']));
    });

    caso('numeración rota (900201): 1, 2, 2, 5 en orden número e id', function ($ok) use ($leer) {
        list(, , $b) = $leer(900201);
        $ok(array_column($b['personales'], 'id') === ['900411', '900412', '900413', '900414'], 'ids');
        $ok(array_column($b['personales'], 'numero') === [1, 2, 2, 5], 'números');
    });

    caso('consulta de otro médico (900111): se lee igual, sin ítem propio', function ($ok) use ($leer) {
        list($s, , $b) = $leer(900111);
        $ok($s === 200 && count($b['personales']) === 8 && !in_array(true, array_column($b['personales'], 'de_esta_consulta'), true), 'ítems');
    });

    caso('topes: las 25 claves de texto, 16383 en esta base (columnas text utf8mb4)', function ($ok) use ($leer) {
        list(, , $b) = $leer(900109);
        $ok(count($b['topes']) === 25, 'cantidad ' . count($b['topes']));
        $ok(array_unique(array_values($b['topes'])) === [16383], 'valores ' . json_encode(array_unique(array_values($b['topes']))));
        foreach (['personales.enfermedad_actual', 'personales.alergias.detalle', 'familiares.nota', 'familiares.enf_oh.detalle', 'internacion.motivo', 'internacion.indicacion_alta'] as $k) {
            $ok(isset($b['topes'][$k]), "falta $k");
        }
    });

    caso('internaciones: cada una con el ítem del que cuelga; las demás listas sin item_id', function ($ok) {
        list(, $j) = pedir('GET', 'consultas/900103');
        $internaciones = array_values(array_filter($j['registros'], function ($r) {
            return $r['tipo'] === 'internacion';
        }));
        $ok(count($internaciones) === 2, 'cantidad');
        $ok(array_column($internaciones, 'item_id') === ['900403', '900403'], 'item_id ' . json_encode(array_column($internaciones, 'item_id')));
        foreach ($j['registros'] as $r) {
            if ($r['tipo'] !== 'internacion') {
                $ok(!array_key_exists('item_id', $r), 'item_id en ' . $r['tipo']);
            }
        }
    });

    caso('404 en una consulta borrada (900110), sin bloque', function ($ok) {
        list($s, $j) = pedir('GET', 'consultas/900110');
        $ok($s === 404 && !isset($j['antecedentes']), "status $s");
    });
}

caso('leer no escribe nada', function ($ok) use ($fotoInicial) {
    $ok(foto() === $fotoInicial, 'las tablas cambiaron');
});

echo "\n$casos casos, $fallas con fallas\n";
exit($fallas === 0 ? 0 : 1);
