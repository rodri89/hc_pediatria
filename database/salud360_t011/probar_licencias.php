<?php
/**
 * Prueba por HTTP de la licencia del médico en la API Salud 360 de pediatría (spec 004 y 008 de Salud 360) contra la base
 * descartable `hc_pediatrica_t011` con `cargar.sql`, `cargar_http.sql` y `cargar_t012.sql` cargados (el médico 900900, con
 * licencia vigente, es el de T011_TOKEN). Nunca contra la base real ni producción.
 *
 * Suma sus propios médicos y licencias sintéticos (ids 900910 a 900939, licencias 900950 a 900969), un administrador
 * (900920) y una sesión en `salud360_token_cache` por cada uno con un token al azar que no sale de este proceso; al
 * terminar los borra, también lo que hayan creado los `PUT`. Comprueba: perfil con y sin licencia, `403 licencia_vencida`
 * (vencida por fecha y marcada inactiva, sin fila con `licencia: null`, desactivada, inactiva dentro de la ventana, varias
 * filas), `GET`/`PUT licencias` solo para el administrador, la reactivación al renovar (RF-30) y que el médico vigente
 * sigue leyendo su cartera y la consulta.
 *
 * Dos caminos, con el servidor apuntando a un turnosonlinebb que NO responde (`SALUD360_TOBB_URL=http://127.0.0.1:9`):
 * - `cache`: las sesiones vencen en dos horas (en UTC, como las compara la API): se valida con la caché;
 * - `gracia`: las sesiones vencieron hace una hora: turnos no responde y entra por la ventana de gracia.
 * La sesión de 900900 se ajusta al camino y se deja como estaba.
 *
 * Uso: T011_URL=http://127.0.0.1:8765 T011_TOKEN=<token de 900900> T011_CNF=<cnf> \
 *        php database/salud360_t011/probar_licencias.php cache|gracia
 */

$url = rtrim((string) getenv('T011_URL'), '/');
$tokenVigente = (string) getenv('T011_TOKEN');
$cnf = (string) getenv('T011_CNF');
$camino = isset($argv[1]) ? $argv[1] : '';
if ($url === '' || $tokenVigente === '' || $cnf === '' || !in_array($camino, ['cache', 'gracia'], true)) {
    fwrite(STDERR, "Faltan T011_URL, T011_TOKEN, T011_CNF o el camino (cache | gracia).\n");
    exit(2);
}
$c = parse_ini_file($cnf, true)['client'];
$pdo = new PDO(sprintf('mysql:host=%s;port=%s;dbname=hc_pediatrica_t011;charset=utf8mb4', $c['host'], $c['port']), $c['user'], $c['password']);
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
if ($pdo->query('SELECT DATABASE()')->fetchColumn() !== 'hc_pediatrica_t011') {
    exit(2);
}

$tz = new DateTimeZone('America/Argentina/Buenos_Aires');
function dia($desplazamiento)
{
    global $tz;
    return (new DateTime('now', $tz))->modify(sprintf('%+d day', $desplazamiento))->format('Y-m-d');
}

function pedir($metodo, $ruta, $token, $cuerpo = null)
{
    global $url;
    $h = curl_init($url . '/api/salud360/' . $ruta);
    $cab = ['Accept: application/json', 'Content-Type: application/json'];
    if ($token !== null) {
        $cab[] = 'Authorization: Bearer ' . $token;
    }
    curl_setopt_array($h, [CURLOPT_CUSTOMREQUEST => $metodo, CURLOPT_RETURNTRANSFER => true, CURLOPT_HTTPHEADER => $cab, CURLOPT_TIMEOUT => 30]);
    if ($cuerpo !== null) {
        curl_setopt($h, CURLOPT_POSTFIELDS, json_encode($cuerpo));
    }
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
    echo ($ok ? 'OK    ' : 'FALLA ') . $nombre . ($ok || $detalle === '' ? '' : " — " . substr($detalle, 0, 300)) . "\n";
}

function filas($userId)
{
    global $pdo;
    $s = $pdo->prepare('SELECT * FROM medico_licencias WHERE medico_user_id = ? ORDER BY id');
    $s->execute([$userId]);
    return $s->fetchAll(PDO::FETCH_ASSOC);
}

function limpiar()
{
    global $pdo;
    $pdo->exec('DELETE FROM salud360_token_cache WHERE user_id BETWEEN 900910 AND 900939');
    $pdo->exec('DELETE FROM medico_licencias WHERE id BETWEEN 900950 AND 900969 OR medico_user_id BETWEEN 900910 AND 900939');
    $pdo->exec('DELETE FROM users WHERE id BETWEEN 900910 AND 900939');
    $pdo->exec("DELETE FROM usuario_tipo WHERE id = 1 AND tipo = 'Administrador (prueba licencias)'");
}

// ------------------------------------------------------------------ datos sintéticos
limpiar();
$licencia900900Antes = filas(900900);
$pdo->exec("INSERT INTO usuario_tipo (id, tipo, activo, created_at, updated_at) VALUES (1, 'Administrador (prueba licencias)', 1, NOW(), NOW())");

// user id => [tipo, número de turnos, activo, rol de la sesión]
$usuarios = [
    900910 => [2, 900910, 1, 'medico'],  // por vencer
    900911 => [2, 900911, 1, 'medico'],  // vencida por fecha, todavía activa
    900912 => [2, 900912, 1, 'medico'],  // sin fila
    900913 => [2, 900913, 1, 'medico'],  // desactivada, fecha lejana
    900914 => [2, 900914, 1, 'medico'],  // inactiva dentro de la ventana de aviso
    900915 => [2, 900915, 1, 'medico'],  // dos filas: manda la de menor id (vencida)
    900916 => [2, 900916, 0, 'medico'],  // usuario dado de baja, licencia vigente
    900920 => [1, 0, 1, 'admin'],
    900930 => [2, 900930, 1, 'medico'],  // número de turnos repetido
    900931 => [2, 900930, 1, 'medico'],
];
$insUser = $pdo->prepare("INSERT INTO users (id, name, email, email_verified_at, password, usuario_tipo, perfil, foto, medico_id_tobb, activo, remember_token, created_at, updated_at)
    VALUES (?, ?, ?, NULL, '', ?, 0, '', ?, ?, NULL, NOW(), NOW())");
$expira = $camino === 'cache' ? 'UTC_TIMESTAMP() + INTERVAL 2 HOUR' : 'UTC_TIMESTAMP() - INTERVAL 1 HOUR';
$expira900900 = $pdo->query('SELECT expira_en FROM salud360_token_cache WHERE user_id = 900900')->fetchColumn();
$pdo->exec("UPDATE salud360_token_cache SET expira_en = $expira WHERE user_id = 900900");
$insCache = $pdo->prepare("INSERT INTO salud360_token_cache (token_hash, user_id, medico_id_tobb, perfil_json, expira_en, ultimo_uso_en, created_at, updated_at)
    VALUES (?, ?, ?, ?, $expira, NOW(), NOW(), NOW())");
$tokens = [];
foreach ($usuarios as $id => $u) {
    $insUser->execute([$id, "Usuario licencias $id", "licencias.$id@ejemplo.invalid", $u[0], $u[1], $u[2]]);
    $tokens[$id] = bin2hex(random_bytes(24));
    $perfil = $u[3] === 'admin' ? ['rol' => 'admin'] : ['rol' => 'medico', 'medico' => ['id' => $u[1]]];
    $insCache->execute([hash('sha256', $tokens[$id]), $id, $u[1], json_encode($perfil)]);
}
$insLic = $pdo->prepare('INSERT INTO medico_licencias (id, medico_user_id, fecha_aviso_expiracion, fecha_expiracion_licencia, importe, activo, created_at, updated_at)
    VALUES (?, ?, ?, ?, ?, ?, NOW(), NOW())');
foreach ([
    [900950, 900910, dia(-5), dia(10), '15000', 1],
    [900951, 900911, dia(-30), dia(-3), '15000', 1],
    [900952, 900913, dia(30), dia(60), '15000', 0],
    [900953, 900914, dia(-5), dia(10), '15000', 0],
    [900954, 900915, dia(-30), dia(-3), '15000', 0],
    [900955, 900915, dia(30), dia(60), '1500.50', 1],
    [900956, 900916, dia(30), dia(60), '15000', 1],
    [900957, 900930, dia(30), dia(60), '15000', 1],
] as $l) {
    $insLic->execute($l);
}

try {
    // -------------------------------------------------------------- sin token
    list($s) = pedir('GET', 'auth/perfil', null);
    caso('401 sin token', $s === 401, "status $s");

    // -------------------------------------------------------------- médico vigente: perfil, cartera y consulta
    list($s, $r) = pedir('GET', 'auth/perfil', $tokenVigente);
    $f = $licencia900900Antes[0];
    caso('vigente: perfil 200 con la licencia (por_vencer false)', $s === 200
        && $r['perfil']['licencia'] === ['vence' => substr($f['fecha_expiracion_licencia'], 0, 10), 'aviso_desde' => substr($f['fecha_aviso_expiracion'], 0, 10), 'por_vencer' => false],
        "status $s, " . json_encode(isset($r['perfil']) ? $r['perfil'] : $r));
    caso('vigente: el perfil sigue informando usuario, rol y médico', $s === 200 && $r['perfil']['rol'] === 'medico'
        && $r['perfil']['medico_id_tobb'] === 900900 && (int) $r['perfil']['usuario']['id'] === 900900);
    list($s, $r) = pedir('GET', 'pacientes', $tokenVigente);
    caso('vigente: la cartera (GET pacientes) sigue andando', $s === 200 && isset($r['pacientes']) && count($r['pacientes']) > 0, "status $s");
    list($s, $r) = pedir('GET', 'consultas/900801', $tokenVigente);
    caso('vigente: la consulta (GET consultas/900801) sigue andando', $s === 200 && isset($r['desarrollo_paciente']), "status $s");

    // -------------------------------------------------------------- por vencer
    list($s, $r) = pedir('GET', 'auth/perfil', $tokens[900910]);
    caso('por vencer: perfil 200 con por_vencer true', $s === 200
        && $r['perfil']['licencia'] === ['vence' => dia(10), 'aviso_desde' => dia(-5), 'por_vencer' => true], "status $s, " . json_encode($r));

    // -------------------------------------------------------------- rechazos
    list($s, $r) = pedir('GET', 'auth/perfil', $tokens[900911]);
    caso('vencida por fecha: 403 licencia_vencida con la fecha', $s === 403 && $r['codigo'] === 'licencia_vencida'
        && $r['licencia'] === ['vence' => dia(-3), 'vencida' => true], "status $s, " . json_encode($r));
    caso('vencida por fecha: la fila quedó inactiva, como en la web', (int) filas(900911)[0]['activo'] === 0);
    list($s, $r) = pedir('GET', 'pacientes', $tokens[900911]);
    caso('vencida: tampoco lee la cartera', $s === 403 && $r['codigo'] === 'licencia_vencida', "status $s");

    list($s, $r, $t) = pedir('GET', 'auth/perfil', $tokens[900912]);
    caso('sin fila: 403 licencia_vencida con licencia null', $s === 403 && $r['codigo'] === 'licencia_vencida'
        && array_key_exists('licencia', $r) && $r['licencia'] === null, "status $s, $t");
    list($s, $r) = pedir('GET', 'auth/perfil', $tokens[900913]);
    caso('desactivada con fecha lejana: 403', $s === 403 && $r['codigo'] === 'licencia_vencida' && $r['licencia']['vence'] === dia(60), "status $s, " . json_encode($r));
    list($s, $r) = pedir('GET', 'auth/perfil', $tokens[900914]);
    caso('inactiva dentro de la ventana de aviso: 403 (RF-15)', $s === 403 && $r['codigo'] === 'licencia_vencida', "status $s, " . json_encode($r));
    list($s, $r) = pedir('GET', 'auth/perfil', $tokens[900915]);
    caso('dos filas: manda la de menor id (vencida) → 403', $s === 403 && $r['licencia']['vence'] === dia(-3), "status $s, " . json_encode($r));
    list($s, $r) = pedir('GET', 'auth/perfil', $tokens[900916]);
    if ($camino === 'cache') {
        caso('usuario dado de baja con licencia vigente: 401 (no entra)', $s === 401, "status $s");
    } else {
        caso('usuario dado de baja, turnos caído: 503 tobb_caido (no entra; igual que antes)', $s === 503 && $r['codigo'] === 'tobb_caido', "status $s");
    }

    // -------------------------------------------------------------- administrador
    list($s, $r) = pedir('GET', 'auth/perfil', $tokens[900920]);
    caso('admin: perfil 200 con licencia null', $s === 200 && $r['perfil']['rol'] === 'admin' && array_key_exists('licencia', $r['perfil'])
        && $r['perfil']['licencia'] === null, "status $s, " . json_encode($r));
    list($s, $r) = pedir('GET', 'pacientes', $tokens[900920]);
    caso('admin: las rutas clínicas le dan 403 sin_permiso', $s === 403 && $r['codigo'] === 'sin_permiso', "status $s");
    list($s, $r) = pedir('GET', 'consultas/900801', $tokens[900920]);
    caso('admin: GET consultas/{id} también 403', $s === 403, "status $s");

    // -------------------------------------------------------------- GET licencias
    list($s, $r) = pedir('GET', 'licencias', $tokenVigente);
    caso('médico: GET licencias 403 sin_permiso', $s === 403 && $r['codigo'] === 'sin_permiso', "status $s");
    list($s, $r) = pedir('GET', 'licencias', $tokens[900920]);
    $por = [];
    foreach (isset($r['licencias']) ? $r['licencias'] : [] as $l) {
        $por[$l['medico_id_tobb']] = $l;
    }
    caso('admin: GET licencias 200', $s === 200, "status $s");
    caso('listado: por vencer', isset($por[900910]) && $por[900910]['por_vencer'] === 1 && $por[900910]['vencida'] === 0 && (float) $por[900910]['importe'] === 15000.0);
    caso('listado: vencida y ya inactiva', isset($por[900911]) && $por[900911]['vencida'] === 1 && $por[900911]['activo'] === 0);
    caso('listado: desactivada e inactiva en la ventana, vencidas', isset($por[900913], $por[900914]) && $por[900913]['vencida'] === 1
        && $por[900914]['vencida'] === 1 && $por[900914]['por_vencer'] === 0);
    caso('listado: dos filas, manda la de menor id', isset($por[900915]) && $por[900915]['filas'] === 2 && $por[900915]['vence'] === dia(-3));
    caso('listado: vigente', isset($por[900900]) && $por[900900]['vencida'] === 0 && $por[900900]['por_vencer'] === 0);
    caso('listado: sin fila, repetidos, dados de baja y admin aparte', in_array(900912, $r['medicos_sin_licencia'], true)
        && in_array(900930, $r['medicos_duplicados'], true) && !isset($por[900916]) && !isset($por[900930]) && !isset($por[0]),
        json_encode([$r['medicos_sin_licencia'], $r['medicos_duplicados']]));

    // -------------------------------------------------------------- PUT licencias
    $renovar = ['vence' => dia(200), 'aviso_desde' => dia(170), 'importe' => 18000, 'activo' => 0];
    $antes = filas(900912);
    list($s, $r) = pedir('PUT', 'licencias/900912', $tokenVigente, $renovar);
    caso('médico: PUT licencias 403 y no escribe nada', $s === 403 && $r['codigo'] === 'sin_permiso' && filas(900912) === $antes, "status $s");

    list($s, $r) = pedir('PUT', 'licencias/900911', $tokens[900920], $renovar);
    $f = filas(900911);
    caso('renovar a futuro una inactiva la reactiva (RF-30), aunque llegue activo 0', $s === 200 && $r['licencia']['activo'] === 1
        && $r['licencia']['vencida'] === 0 && $r['licencia']['vence'] === dia(200) && count($f) === 1 && (int) $f[0]['activo'] === 1
        && $f[0]['importe'] === '18000', "status $s, " . json_encode($r));
    list($s, $r) = pedir('GET', 'auth/perfil', $tokens[900911]);
    caso('renovada: el mismo médico vuelve a entrar', $s === 200 && $r['perfil']['licencia']['vence'] === dia(200), "status $s");

    list($s, $r) = pedir('PUT', 'licencias/900910', $tokens[900920], ['vence' => dia(10), 'aviso_desde' => dia(-5), 'importe' => '15000', 'activo' => 0]);
    caso('desactivar a mano una activa (misma fecha): queda inactiva', $s === 200 && $r['licencia']['activo'] === 0 && $r['licencia']['vencida'] === 1, "status $s, " . json_encode($r));
    list($s, $r) = pedir('GET', 'auth/perfil', $tokens[900910]);
    caso('desactivada: el médico ya no entra', $s === 403 && $r['codigo'] === 'licencia_vencida', "status $s");

    list($s, $r) = pedir('PUT', 'licencias/900912', $tokens[900920], ['vence' => dia(90), 'aviso_desde' => dia(60), 'importe' => 1500.5, 'activo' => 1]);
    caso('sin fila: el PUT crea una', $s === 200 && $r['licencia']['filas'] === 1 && count(filas(900912)) === 1 && filas(900912)[0]['importe'] === '1500.50', "status $s, " . json_encode($r));
    list($s, $r) = pedir('PUT', 'licencias/900912', $tokens[900920], ['vence' => dia(91), 'aviso_desde' => dia(60), 'importe' => 1500.5, 'activo' => 1]);
    caso('otro PUT edita la misma, nunca una segunda', $s === 200 && count(filas(900912)) === 1 && $r['licencia']['vence'] === dia(91), "status $s");
    list($s) = pedir('GET', 'auth/perfil', $tokens[900912]);
    caso('con su fila nueva, el médico entra', $s === 200, "status $s");

    list($s, $r) = pedir('PUT', 'licencias/900915', $tokens[900920], $renovar);
    $f = filas(900915);
    caso('dos filas: el PUT edita la de menor id y la reactiva', $s === 200 && (int) $f[0]['id'] === 900954 && (int) $f[0]['activo'] === 1
        && substr($f[0]['fecha_expiracion_licencia'], 0, 10) === dia(200) && $f[1]['importe'] === '1500.50', "status $s");

    list($s, $r) = pedir('PUT', 'licencias/900913', $tokens[900920], ['vence' => '2027-02-30', 'aviso_desde' => dia(1), 'importe' => -1, 'activo' => 3]);
    caso('cuerpo inválido: 422 datos_invalidos', $s === 422 && $r['codigo'] === 'datos_invalidos', "status $s");
    list($s, $r) = pedir('PUT', 'licencias/900930', $tokens[900920], $renovar);
    caso('número repetido: 409 medico_duplicado', $s === 409 && $r['codigo'] === 'medico_duplicado', "status $s");
    list($s, $r) = pedir('PUT', 'licencias/900999', $tokens[900920], $renovar);
    caso('número sin médico: 404 medico_no_vinculado', $s === 404 && $r['codigo'] === 'medico_no_vinculado', "status $s");
    caso('la licencia del médico vigente no cambió', filas(900900) === $licencia900900Antes);
} finally {
    limpiar();
    $s = $pdo->prepare('UPDATE salud360_token_cache SET expira_en = ? WHERE user_id = 900900');
    $s->execute([$expira900900]);
}

$quedan = (int) $pdo->query('SELECT (SELECT COUNT(*) FROM users WHERE id BETWEEN 900910 AND 900939)
    + (SELECT COUNT(*) FROM medico_licencias WHERE medico_user_id BETWEEN 900910 AND 900939)
    + (SELECT COUNT(*) FROM salud360_token_cache WHERE user_id BETWEEN 900910 AND 900939)')->fetchColumn();
caso('limpieza: no quedan usuarios, licencias ni sesiones de esta prueba', $quedan === 0, "quedan $quedan");

echo "\n[$camino] $casos casos, $fallas con fallas.\n";
exit($fallas === 0 ? 0 : 1);
