<?php
/**
 * Ayudantes comunes de las pruebas por HTTP de la spec 011 (`probar_t4.php`, `probar_t5.php`): leen T011_URL,
 * T011_TOKEN, T011_CNF y el modo (sin_version | con_version), abren la base descartable `hc_pediatrica_t011` y
 * ofrecen `pedir`, `fila`, `valor`, `foto`, `caso` e `igual`. Nunca apuntan a la base real.
 */

$url = rtrim((string) getenv('T011_URL'), '/');
$token = (string) getenv('T011_TOKEN');
$cnf = (string) getenv('T011_CNF');
$modo = isset($argv[1]) ? $argv[1] : '';
if ($url === '' || $token === '' || $cnf === '' || !in_array($modo, ['sin_version', 'con_version'], true)) {
    fwrite(STDERR, "Faltan T011_URL, T011_TOKEN, T011_CNF o el modo (sin_version | con_version).\n");
    exit(2);
}
$ini = parse_ini_file($cnf, true);
$c = $ini['client'];
$pdo = new PDO(sprintf('mysql:host=%s;port=%s;dbname=hc_pediatrica_t011;charset=utf8mb4', $c['host'], $c['port']), $c['user'], $c['password']);
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

$fallas = 0;
$casos = 0;

/** Las 14 casillas de familiares. */
define('R_CASILLAS', ['hta', 'dbt', 'asma', 'alergia', 'enf_cv', 'muerte_subita', 'enf_celiaca', 'enf_tiroideas',
    'enf_neurologicas', 'convulsion_febril', 'enf_psiquiatrica', 'enf_oh', 'tabaquismo', 'otro']);

function pedir($metodo, $ruta, $cuerpo = null, $conToken = true)
{
    global $url, $token;
    $h = curl_init($url . '/api/salud360/' . $ruta);
    $cabeceras = ['Accept: application/json', 'Content-Type: application/json'];
    if ($conToken) {
        $cabeceras[] = 'Authorization: Bearer ' . $token;
    }
    curl_setopt_array($h, [
        CURLOPT_CUSTOMREQUEST => $metodo,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER => $cabeceras,
        CURLOPT_TIMEOUT => 30,
    ]);
    if ($cuerpo !== null) {
        curl_setopt($h, CURLOPT_POSTFIELDS, is_string($cuerpo) ? $cuerpo : json_encode($cuerpo));
    }
    $texto = curl_exec($h);
    $status = curl_getinfo($h, CURLINFO_HTTP_CODE);
    curl_close($h);
    return [$status, json_decode((string) $texto, true), $texto];
}

function fila($tabla, $id)
{
    global $pdo;
    $s = $pdo->prepare("SELECT * FROM `$tabla` WHERE id = ?");
    $s->execute([$id]);
    return $s->fetch(PDO::FETCH_ASSOC);
}

function valor($sql, array $p = [])
{
    global $pdo;
    $s = $pdo->prepare($sql);
    $s->execute($p);
    return $s->fetchColumn();
}

function foto(array $tablas = ['consultas', 'antecedentes_personales', 'antecedentes_familiares', 'internaciones'])
{
    global $pdo;
    $out = [];
    foreach ($tablas as $t) {
        $out[$t] = $pdo->query("CHECKSUM TABLE `$t`")->fetch(PDO::FETCH_NUM)[1];
    }
    return $out;
}

function caso($nombre, callable $f)
{
    global $fallas, $casos;
    $casos++;
    $errores = [];
    $f(function ($condicion, $detalle) use (&$errores) {
        if (!$condicion) {
            $errores[] = $detalle;
        }
    });
    if (count($errores) === 0) {
        echo "OK    $nombre\n";
    } else {
        $fallas++;
        echo "FALLA $nombre\n";
        foreach ($errores as $e) {
            echo "      - $e\n";
        }
    }
}

function igual($a, $b)
{
    return $a === $b ? '' : ' (esperado ' . var_export($b, true) . ', vino ' . var_export($a, true) . ')';
}

