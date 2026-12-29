<?php
/**
 * Pruebas de los comandos de reparación (spec 011 de Salud 360, T8) contra la base descartable `hc_pediatrica_t011`,
 * recién cargada con `cargar.sql` y `cargar_t8.sql`. Cada comando corre con `DB_DATABASE=hc_pediatrica_t011` forzado
 * en su entorno: nunca contra la base real.
 *
 * Uso: T011_CNF=<archivo de opciones mysql> php database/salud360_t011/probar_t8.php      (ver §9 de la nota)
 */

$cnf = (string) getenv('T011_CNF');
if ($cnf === '') {
    fwrite(STDERR, "Falta T011_CNF.\n");
    exit(2);
}
$c = parse_ini_file($cnf, true)['client'];
$pdo = new PDO(sprintf('mysql:host=%s;port=%s;dbname=hc_pediatrica_t011;charset=utf8mb4', $c['host'], $c['port']), $c['user'], $c['password']);
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
$raiz = realpath(__DIR__ . '/../..');
$fallas = 0;
$casos = 0;

/** Corre un comando artisan contra la base descartable. Devuelve [código de salida, salida]. */
function artisan($args)
{
    global $raiz;
    $salida = [];
    exec('cd ' . escapeshellarg($raiz) . ' && DB_DATABASE=hc_pediatrica_t011 php artisan ' . $args . ' 2>&1', $salida, $codigo);
    return [$codigo, implode("\n", $salida)];
}

function foto()
{
    global $pdo;
    $out = [];
    foreach (['consultas', 'antecedentes_personales', 'antecedentes_familiares', 'internaciones'] as $t) {
        $out[$t] = $pdo->query("CHECKSUM TABLE `$t`")->fetch(PDO::FETCH_NUM)[1];
    }
    return $out;
}

function fila($tabla, $id)
{
    global $pdo;
    $s = $pdo->prepare("SELECT * FROM `$tabla` WHERE id = ?");
    $s->execute([$id]);
    return $s->fetch(PDO::FETCH_ASSOC);
}

/** Las sentencias de reversión de una salida (las líneas que empiezan con UPDATE). */
function reversion($salida)
{
    return array_values(array_filter(explode("\n", $salida), function ($l) {
        return strpos($l, 'UPDATE ') === 0;
    }));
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
    echo (count($errores) === 0 ? 'OK    ' : 'FALLA ') . $nombre . "\n";
    foreach ($errores as $e) {
        echo "      - $e\n";
    }
    if (count($errores) > 0) {
        $fallas++;
    }
}

$foto0 = foto();
$personales0 = [];
foreach ($pdo->query('SELECT * FROM antecedentes_personales') as $f) {
    $personales0[$f['id']] = $f;
}
$familiares0 = [];
foreach ($pdo->query('SELECT * FROM antecedentes_familiares') as $f) {
    $familiares0[$f['id']] = $f;
}

caso('los comandos corren contra la base descartable', function ($ok) {
    list($cod, $out) = artisan('salud360:reparar-numeracion-antecedentes');
    $ok(strpos($out, 'base hc_pediatrica_t011') !== false, 'no dice la base: ' . $out);
});

caso('numeración, simulación: lista los pacientes rotos, imprime la reversión y no escribe nada', function ($ok) use ($foto0) {
    list($cod, $out) = artisan('salud360:reparar-numeracion-antecedentes');
    $ok($cod === 0, "salida $cod");
    $ok(strpos($out, 'SIMULA') !== false, 'no dice que simula');
    $ok(strpos($out, 'paciente 900002:') !== false && strpos($out, 'paciente 900005:') !== false, 'faltan pacientes');
    $ok(strpos($out, 'paciente 900001:') === false && strpos($out, 'paciente 900006:') === false, 'toca pacientes bien numerados');
    $ok(strpos($out, 'Pacientes a reparar: 2') !== false, 'cantidad');
    $ok(count(reversion($out)) === 7, 'reversión: ' . count(reversion($out)) . ' sentencias');
    $ok(foto() === $foto0, 'escribió');
});

caso('fichas, simulación: lista las parciales anteriores a la fecha y no escribe nada', function ($ok) use ($foto0) {
    list($cod, $out) = artisan('salud360:completar-familiares-parciales --hasta=2026-12-28');
    $ok($cod === 0 && strpos($out, 'SIMULA') !== false, "salida $cod");
    $ok(strpos($out, 'ficha 900603 (desde la ficha 900602)') !== false && strpos($out, 'ficha 900612 (desde la ficha 900611)') !== false, 'faltan fichas: ' . $out);
    $ok(strpos($out, 'ficha 900613') === false, 'toca la creada después del despliegue');
    $ok(strpos($out, 'Fichas a completar: 2') !== false, 'cantidad');
    $ok(foto() === $foto0, 'escribió');
    list(, $out) = artisan('salud360:completar-familiares-parciales --hasta=2026-09-01');
    $ok(strpos($out, 'Fichas a completar: 0') !== false, 'con una fecha anterior encontró fichas');
});

caso('fichas sin --hasta o con una fecha mal escrita: no corre', function ($ok) use ($foto0) {
    list($cod) = artisan('salud360:completar-familiares-parciales --aplicar');
    $ok($cod === 2, "sin fecha: salida $cod");
    list($cod) = artisan('salud360:completar-familiares-parciales --hasta=28/12/2026 --aplicar');
    $ok($cod === 2, "fecha mal: salida $cod");
    $ok(foto() === $foto0, 'escribió');
});

caso('con el bloqueo del paciente tomado: no lo toca, lo informa y sale con 1', function ($ok) use ($foto0) {
    global $pdo;
    $pdo->query("SELECT GET_LOCK('salud360_ant_900002', 0)");
    list($cod, $out) = artisan('salud360:reparar-numeracion-antecedentes --aplicar --paciente=900002');
    $pdo->query("SELECT RELEASE_LOCK('salud360_ant_900002')");
    $ok($cod === 1 && strpos($out, 'paciente 900002: ocupado') !== false, "salida $cod: $out");
    $ok(foto() === $foto0, 'escribió');
});

$reversionNumeracion = [];
caso('numeración, aplicación: números libres por orden de creación e internaciones solo en los reparados', function ($ok) use (&$reversionNumeracion, $personales0) {
    list($cod, $out) = artisan('salud360:reparar-numeracion-antecedentes --aplicar');
    $ok($cod === 0 && strpos($out, 'Pacientes reparados: 2') !== false, "salida $cod");
    $reversionNumeracion = reversion($out);
    $esperado = [
        900411 => [1, 2], 900412 => [2, 2], 900413 => [3, 2], 900414 => [4, 2],    // 1, 2, 2, 5 → 1, 2, 3, 4
        900431 => [1, 1], 900432 => [2, 1], 900433 => [3, 2], 900434 => [4, 2],    // 1, 0, 1, 7 → 1, 2, 3, 4 y marcas
        900435 => [0, 2],                                                         // consulta abierta: no se toca
        900436 => [1, 0],                                                         // bien numerado: no se marca (D6)
    ];
    foreach ($esperado as $id => list($numero, $internaciones)) {
        $f = fila('antecedentes_personales', $id);
        $ok((int) $f['numero'] === $numero && (int) $f['internaciones'] === $internaciones,
            "ítem $id: número {$f['numero']} internaciones {$f['internaciones']} (esperado $numero, $internaciones)");
        $ok($f['updated_at'] === $personales0[$id]['updated_at'], "ítem $id: tocó updated_at");
    }
    foreach ([900401, 900402, 900403, 900404, 900405, 900406, 900407, 900408, 900409, 900410] as $id) {
        $ok(fila('antecedentes_personales', $id) === $personales0[$id], "tocó el ítem $id del paciente 900001");
    }
});

$reversionFichas = [];
caso('fichas, aplicación: completa solo lo «sin cargar» o vacío desde la anterior, sin pisar nada', function ($ok) use (&$reversionFichas, $familiares0) {
    list($cod, $out) = artisan('salud360:completar-familiares-parciales --hasta=2026-12-28 --aplicar');
    $ok($cod === 0 && strpos($out, 'Fichas completadas: 2') !== false, "salida $cod");
    $reversionFichas = reversion($out);

    $f = fila('antecedentes_familiares', 900603);
    $ok((int) $f['hta'] === 1 && $f['hta_detalle'] === 'Abuela (prueba)', '603 hta');
    $ok((int) $f['dbt'] === 1 && $f['dbt_detalle'] === 'Tío materno (prueba)', '603 dbt');
    $ok((int) $f['asma'] === 1 && $f['asma_detalle'] === 'Hermano (prueba)', '603 pisó asma');
    $ok($f['nota'] === $familiares0[900602]['nota'], '603 nota');
    $ok((int) $f['tabaquismo'] === 2, '603 completó algo que la anterior tampoco tenía');

    $f = fila('antecedentes_familiares', 900612);
    $ok((int) $f['dbt'] === 1 && $f['dbt_detalle'] === 'Abuelo (prueba)', '612 pisó dbt');
    $ok((int) $f['hta'] === 1 && $f['hta_detalle'] === 'Madre (prueba)', '612 hta');
    $ok((int) $f['asma'] === 0 && $f['asma_detalle'] === '', '612 asma');
    $ok((int) $f['otro'] === 1 && $f['otro_detalle'] === "Primo 'segundo' (prueba)", '612 otro');
    $ok($f['nota'] === 'Nota de la ficha completa (prueba)', '612 nota');
    $ok($f['updated_at'] === $familiares0[900612]['updated_at'], '612 tocó updated_at');

    foreach ([900601, 900602, 900611, 900613] as $id) {
        $ok(fila('antecedentes_familiares', $id) === $familiares0[$id], "tocó la ficha $id");
    }
});

caso('una segunda corrida no cambia nada', function ($ok) {
    $antes = foto();
    list($cod1, $out1) = artisan('salud360:reparar-numeracion-antecedentes --aplicar');
    list($cod2, $out2) = artisan('salud360:completar-familiares-parciales --hasta=2026-12-28 --aplicar');
    $ok($cod1 === 0 && strpos($out1, 'Pacientes reparados: 0') !== false, 'numeración: ' . $out1);
    $ok($cod2 === 0 && strpos($out2, 'Fichas completadas: 0') !== false, 'fichas: ' . $out2);
    $ok(count(reversion($out1)) === 0 && count(reversion($out2)) === 0, 'imprimió reversión');
    $ok(foto() === $antes, 'cambió algo');
});

caso('la reversión impresa (fichas y después numeración) deja todo como estaba: CHECKSUM igual al inicial', function ($ok) use (&$reversionNumeracion, &$reversionFichas, $foto0) {
    global $pdo;
    $ok(count($reversionNumeracion) === 7 && count($reversionFichas) === 2, 'sentencias: ' . count($reversionNumeracion) . ' y ' . count($reversionFichas));
    foreach (array_merge($reversionFichas, $reversionNumeracion) as $sql) {
        $pdo->exec($sql);
    }
    $ok(foto() === $foto0, 'no volvió a la foto inicial: ' . json_encode(foto()) . ' vs ' . json_encode($foto0));
});

echo "\n$casos casos, $fallas con fallas\n";
exit($fallas === 0 ? 0 : 1);
