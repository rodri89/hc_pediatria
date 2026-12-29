<?php
/**
 * Pruebas por HTTP de la marca de versión (spec 011 de Salud 360, T7) contra la base descartable `hc_pediatrica_t011`,
 * recién cargada. Tres situaciones de la subida por FTP (§1.4 del plan):
 *
 *   con_version  todo subido, marca incluida: `show`, `guardarSecciones` y el endpoint nuevo informan la versión 2;
 *   sin_version  subida a medio hacer, sin la marca (`VersionAntecedentes.php` apartado a mano): servidor viejo, el
 *                endpoint nuevo responde 503 sin escribir;
 *   sin_ruta     la marca subida antes que `routes/api.php` (la ruta nueva comentada a mano): tampoco hay versión, aunque
 *                el archivo esté.
 *
 * Uso: T011_URL=... T011_TOKEN=... T011_CNF=... php database/salud360_t011/probar_t7.php <modo>   (ver §8 de la nota)
 */

$modoT7 = isset($argv[1]) ? $argv[1] : '';
if (!in_array($modoT7, ['con_version', 'sin_version', 'sin_ruta'], true)) {
    fwrite(STDERR, "Modo: con_version | sin_version | sin_ruta\n");
    exit(2);
}
// `comun.php` acepta solo con_version | sin_version.
$argv[1] = $modoT7 === 'con_version' ? 'con_version' : 'sin_version';
require __DIR__ . '/comun.php';

$cuerpoSecciones = ['secciones' => ['observaciones' => ['texto' => "Observación T7 ($modoT7, prueba)"]]];

if ($modoT7 === 'con_version') {
    caso('show informa version_antecedentes: 2 y trae el bloque', function ($ok) {
        list($s, $j) = pedir('GET', 'consultas/900109');
        $ok($s === 200 && $j['version_antecedentes'] === 2 && $j['antecedentes']['version'] === 2, "status $s");
    });
    caso('guardarSecciones informa version_antecedentes: 2 (además de lo de siempre)', function ($ok) use ($cuerpoSecciones) {
        list($s, $j) = pedir('PUT', 'consultas/900109/secciones', $cuerpoSecciones);
        $ok($s === 200 && array_keys($j) === ['ok', 'guardadas', 'desconocidas', 'updated_at', 'version_antecedentes'], 'claves ' . json_encode(array_keys($j)));
        $ok($j['version_antecedentes'] === 2 && $j['guardadas'] === ['observaciones'], 'respuesta ' . json_encode($j));
    });
    caso('el endpoint nuevo informa version_antecedentes: 2', function ($ok) {
        list($s, $j) = pedir('PUT', 'consultas/900109/antecedentes', ['familiares' => ['campos' => ['otro' => ['estado' => 'si', 'detalle' => 'T7 (prueba)']]]]);
        $ok($s === 200 && $j['version_antecedentes'] === 2, 'respuesta ' . json_encode($j));
    });
} else {
    $nombre = $modoT7 === 'sin_version' ? 'sin la marca' : 'con la marca pero sin la ruta nueva';
    caso("$nombre: show como siempre, sin bloque, sin marca y sin item_id", function ($ok) {
        list($s, $j) = pedir('GET', 'consultas/900103');
        $ok($s === 200 && !array_key_exists('antecedentes', $j) && !array_key_exists('version_antecedentes', $j), "status $s");
        foreach ($j['registros'] as $r) {
            $ok(!array_key_exists('item_id', $r), 'item_id');
        }
    });
    caso("$nombre: guardarSecciones con las claves de siempre, sin version_antecedentes", function ($ok) use ($cuerpoSecciones) {
        list($s, $j) = pedir('PUT', 'consultas/900109/secciones', $cuerpoSecciones);
        $ok($s === 200 && array_keys($j) === ['ok', 'guardadas', 'desconocidas', 'updated_at'], 'claves ' . json_encode(array_keys($j)));
    });
    $esperado = $modoT7 === 'sin_version' ? 503 : 404;
    caso("$nombre: el endpoint nuevo responde $esperado y no escribe nada", function ($ok) use ($esperado, $modoT7) {
        $antes = foto();
        list($s, $j) = pedir('PUT', 'consultas/900109/antecedentes', ['familiares' => ['nota' => ['texto' => 'No tiene que llegar']]]);
        $ok($s === $esperado, "status $s");
        if ($modoT7 === 'sin_version') {
            $ok(isset($j['codigo']) && $j['codigo'] === 'antecedentes_no_disponibles', 'codigo');
        }
        $ok(foto() === $antes, 'escribió');
    });
}

echo "\n$casos casos, $fallas con fallas\n";
exit($fallas === 0 ? 0 : 1);
