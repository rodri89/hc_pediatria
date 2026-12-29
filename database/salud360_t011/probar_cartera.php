<?php
/**
 * Prueba por HTTP de la cartera del médico, `GET pacientes?desde=&limite=` (la lista de pacientes de la app), contra la base
 * descartable `hc_pediatrica_t011` con `cargar.sql` y `cargar_http.sql`. Suma filas sintéticas (rango 900000–900999) para
 * las asignaciones repetidas, inactivas y el paciente dado de baja, y las borra al final.
 *
 * Uso: T011_URL=http://127.0.0.1:8765 T011_TOKEN=<token> T011_CNF=<cnf> php database/salud360_t011/probar_cartera.php
 */

$url = rtrim((string) getenv('T011_URL'), '/');
$token = (string) getenv('T011_TOKEN');
$cnf = (string) getenv('T011_CNF');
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
    $texto = curl_exec($h);
    $status = curl_getinfo($h, CURLINFO_HTTP_CODE);
    curl_close($h);
    return [$status, json_decode((string) $texto, true)];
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
function ids($r)
{
    return array_map(function ($p) { return $p['id']; }, isset($r['pacientes']) ? $r['pacientes'] : []);
}

// Filas extra: una asignación repetida y activa (900002), una inactiva (900004, fuera de la cartera) y un paciente dado de
// baja con asignación activa (900005).
$pdo->exec("INSERT INTO medico_pacientes (id, medico_user_id, paciente_id, activo, created_at, updated_at) VALUES
    (900705, 900900, 900002, 1, NOW(), NOW()), (900706, 900900, 900004, 0, NOW(), NOW())");
$pdo->exec("INSERT INTO pacientes (id, paciente_id_tobb, nombre, apellido, dni, telefono, domicilio, mail, fecha_nacimiento, obra_social,
    numero_afiliado, obra_social_plan, obra_social_foto, sexo, nombre_padre, nombre_madre, cantidad_hermanos, localidad, activo, created_at, updated_at)
    VALUES (900005, 0, 'Prueba', 'T011 Dado De Baja', 99011005, '', '', '', '2022-01-01', '', '', '', '', 'F', '', '', 0, '', 0, NOW(), NOW())");
$pdo->exec("INSERT INTO medico_pacientes (id, medico_user_id, paciente_id, activo, created_at, updated_at) VALUES (900707, 900900, 900005, 1, NOW(), NOW())");

try {
    list($s) = pedir('pacientes', false);
    caso('401 sin token', $s === 401, "status $s");

    list($s, $r) = pedir('pacientes');
    caso('200 con la página por defecto', $s === 200 && $r['ok'] === true, "status $s");
    $todos = ids($r);
    sort($todos);
    caso('solo pacientes activos de la cartera del médico (ni el de asignación inactiva ni el dado de baja)', $todos === [900001, 900002, 900003], json_encode($todos));
    caso('sin repetidos aunque haya dos asignaciones activas', count($todos) === count(array_unique($todos)));
    caso('total, desde y hay_mas', $r['total'] === 3 && $r['desde'] === 0 && $r['hay_mas'] === 0, json_encode([$r['total'], $r['desde'], $r['hay_mas']]));
    caso('ordenado por apellido, nombre e id', ids($r) === [900002, 900001, 900003], json_encode(ids($r)));

    list($s, $p1) = pedir('pacientes?desde=0&limite=2');
    list($s2, $p2) = pedir('pacientes?desde=2&limite=2');
    caso('primera página de 2 con hay_mas=1', count($p1['pacientes']) === 2 && $p1['hay_mas'] === 1 && $p1['total'] === 3, json_encode([$p1['hay_mas'], $p1['total']]));
    caso('segunda página con el que falta y hay_mas=0', count($p2['pacientes']) === 1 && $p2['hay_mas'] === 0 && $p2['desde'] === 2);
    $juntas = array_merge(ids($p1), ids($p2));
    caso('las páginas juntas son la cartera, sin repetir', count($juntas) === 3 && count(array_unique($juntas)) === 3, json_encode($juntas));
    list($s3, $p3) = pedir('pacientes?desde=900&limite=2');
    caso('pidiendo de más: vacía y hay_mas=0', $s3 === 200 && $p3['pacientes'] === [] && $p3['hay_mas'] === 0);
    list($s4, $p4) = pedir('pacientes?desde=-3&limite=99999');
    caso('valores raros: desde 0 y tope 300', $s4 === 200 && $p4['desde'] === 0 && count($p4['pacientes']) === 3);

    list($s5, $uno) = pedir('pacientes/900002');
    $enCartera = null;
    foreach ($r['pacientes'] as $p) {
        if ($p['id'] === 900002) {
            $enCartera = $p;
        }
    }
    caso('pacientes/{id} sigue respondiendo (la ruta nueva no lo tapa)', $s5 === 200 && $uno['paciente']['id'] === 900002, "status $s5");
    caso('la ficha tiene la misma forma que en pacientes/{id}', $enCartera === $uno['paciente'], json_encode($enCartera));
    $claves = ['id', 'paciente_id_tobb', 'nombre', 'apellido', 'dni', 'sexo', 'fecha_nacimiento', 'telefono', 'mail', 'domicilio',
        'localidad', 'obra_social', 'numero_afiliado', 'obra_social_plan', 'nombre_padre', 'nombre_madre', 'cantidad_hermanos'];
    caso('trae las claves que lee la app (HcPacienteFicha)', count(array_diff($claves, array_keys($enCartera))) === 0,
        json_encode(array_values(array_diff($claves, array_keys($enCartera)))));
    caso('dni como texto, como lo lee la app', is_string($enCartera['dni']));
} finally {
    $pdo->exec('DELETE FROM medico_pacientes WHERE id IN (900705, 900706, 900707)');
    $pdo->exec('DELETE FROM pacientes WHERE id = 900005');
}

echo "\n$casos casos, $fallas con fallas.\n";
exit($fallas === 0 ? 0 : 1);
