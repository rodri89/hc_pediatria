<?php
/**
 * Prueba por HTTP del bloque `desarrollo_paciente` de `GET consultas/{id}` (spec 012 de Salud 360, T3) contra la base
 * descartable `hc_pediatrica_t011` con el catálogo (`catalogo_t012.sh`) y `cargar.sql`, `cargar_http.sql` y
 * `cargar_t012.sql` recién cargados. Solo lee. Nunca contra la base real ni producción.
 *
 * Uso: T011_URL=http://127.0.0.1:8765 T011_TOKEN=<token> T011_CNF=<cnf> [T012_ANTES=<carpeta>] \
 *        php database/salud360_t011/probar_t012.php
 * T012_ANTES: carpeta con las respuestas de `GET consultas/<id>` guardadas con el código de antes de T3 (`<id>.json` y
 * `status.txt` con «<id> <código>» por renglón): se comprueba que lo demás de la respuesta no cambió.
 */

$url = rtrim((string) getenv('T011_URL'), '/');
$token = (string) getenv('T011_TOKEN');
$cnf = (string) getenv('T011_CNF');
$antes = rtrim((string) getenv('T012_ANTES'), '/');
if ($url === '' || $token === '' || $cnf === '') {
    fwrite(STDERR, "Faltan T011_URL, T011_TOKEN o T011_CNF.\n");
    exit(2);
}
$c = parse_ini_file($cnf, true)['client'];
$pdo = new PDO(sprintf('mysql:host=%s;port=%s;dbname=hc_pediatrica_t011;charset=utf8mb4', $c['host'], $c['port']), $c['user'], $c['password']);
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

function pedir($ruta, $conToken = true)
{
    global $url, $token;
    $h = curl_init($url . '/api/salud360/' . $ruta);
    $cab = ['Accept: application/json'];
    if ($conToken) {
        $cab[] = 'Authorization: Bearer ' . $token;
    }
    curl_setopt_array($h, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HTTPHEADER => $cab, CURLOPT_TIMEOUT => 30]);
    $texto = (string) curl_exec($h);
    $status = curl_getinfo($h, CURLINFO_HTTP_CODE);
    curl_close($h);
    return [$status, json_decode($texto, true), $texto];
}

$fallas = 0;
$casos = 0;
function caso($nombre, $ok, $detalle = '')
{
    global $fallas, $casos;
    $casos++;
    if (!$ok) {
        $fallas++;
    }
    echo ($ok ? 'OK    ' : 'FALLA ') . $nombre . ($ok || $detalle === '' ? '' : " — $detalle") . "\n";
}

function foto()
{
    global $pdo;
    $out = [];
    foreach (['consultas', 'desarrollo_madurativo_pacientes', 'desarrollo_madurativos', 'pacientes', 'medico_pacientes'] as $t) {
        $out[$t] = $pdo->query("CHECKSUM TABLE `$t`")->fetch(PDO::FETCH_NUM)[1];
    }
    return $out;
}

$esperado = '{"version":1,"valores":{"dm_70":{"valor":"0","consulta_id":"900801","fecha":"2025-12-20"},'
    . '"dm_71":{"valor":"1","consulta_id":"900801","fecha":"2025-12-20"},'
    . '"dm_75":{"valor":"0","consulta_id":"900802","fecha":"2026-03-20"},'
    . '"dm_93":{"valor":"1","consulta_id":"900802","fecha":"2026-03-20"},'
    . '"dm_105":{"valor":"0","consulta_id":"900804","fecha":"2026-06-20"},'
    . '"dm_107":{"valor":"1","consulta_id":"900805","fecha":"2026-09-20"}},'
    . '"tramos":{"900801":6,"900802":9,"900803":12,"900804":12,"900805":12}}';

$antesDeLeer = foto();

list($s) = pedir('consultas/900801', false);
caso('401 sin token', $s === 401, "status $s");

// El mismo bloque desde cualquier consulta del paciente (D13), también la abierta de otro médico y la propia sin hitos.
foreach ([900801, 900802, 900804, 900805, 900807] as $id) {
    list($s, $r) = pedir("consultas/$id");
    caso("consultas/$id: 200 con el bloque esperado", $s === 200 && json_encode($r['desarrollo_paciente']) === $esperado,
        "status $s, " . json_encode(isset($r['desarrollo_paciente']) ? $r['desarrollo_paciente'] : null));
}
list($s, $r) = pedir('consultas/900805');
caso('la abierta de otro médico se lee (la cartera la habilita) y es de 900901', $s === 200 && $r['consulta']['medico_id'] === 900901 && $r['consulta']['estado'] === 'ABIERTA');
caso('`edad_meses` sigue en `consulta` (D14) y no se repite en el bloque', $r['consulta']['edad_meses'] === 15 && !isset($r['desarrollo_paciente']['edad_meses']));

// Paciente sin hitos: objetos vacíos en el JSON crudo, no listas.
list($s, $r, $crudo) = pedir('consultas/900810');
caso('paciente sin hitos: bloque con objetos vacíos', $s === 200 && strpos($crudo, '"desarrollo_paciente":{"version":1,"valores":{},"tramos":{}}') !== false,
    substr($crudo, strpos($crudo, 'desarrollo_paciente') ?: 0, 80));

// Paciente de la 011 con hitos solo en otras tablas: también sale el bloque, vacío.
list($s, $r, $crudo) = pedir('consultas/900101');
caso('paciente sin hitos de desarrollo (900001): bloque vacío', $s === 200 && strpos($crudo, '"desarrollo_paciente":{"version":1,"valores":{},"tramos":{}}') !== false);

// Errores de siempre, sin bloque.
list($s, $r) = pedir('consultas/900806');
caso('consulta dada de baja: 404 sin bloque', $s === 404 && !isset($r['desarrollo_paciente']), "status $s");
list($s, $r) = pedir('consultas/900401');
caso('paciente fuera de la cartera: 403 sin bloque', $s === 403 && !isset($r['desarrollo_paciente']), "status $s");

// Lo demás de la respuesta, igual que antes del cambio.
if ($antes !== '') {
    $iguales = 0;
    $distintas = [];
    foreach (file("$antes/status.txt", FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $renglon) {
        list($id, $statusAntes) = explode(' ', $renglon);
        list($s, $r) = pedir("consultas/$id");
        $viejo = json_decode(file_get_contents("$antes/$id.json"), true);
        $nuevo = $r;
        if (is_array($nuevo)) {
            unset($nuevo['desarrollo_paciente']);
        }
        if ((string) $s === $statusAntes && $nuevo === $viejo) {
            $iguales++;
        } else {
            $distintas[] = "$id ($statusAntes → $s)";
        }
    }
    caso("sin el bloque, las respuestas son idénticas a las de antes ($iguales iguales)", count($distintas) === 0, implode(', ', $distintas));
}

caso('leer no escribe nada', foto() === $antesDeLeer);

echo "\n$casos casos, $fallas con fallas.\n";
exit($fallas === 0 ? 0 : 1);
