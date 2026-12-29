<?php
/**
 * Pruebas por HTTP de `PUT consultas/{id}/antecedentes` (spec 011 de Salud 360, T4) contra la base descartable
 * `hc_pediatrica_t011` con los datos de `cargar.sql` y `cargar_http.sql`. Nunca contra la base real ni producción.
 *
 * Uso (ver md/SALUD360_011_VERIFICACIONES.md §5):
 *   T011_URL=http://127.0.0.1:8765 T011_TOKEN=<token de prueba> T011_CNF=<archivo de opciones mysql> \
 *     php database/salud360_t011/probar_t4.php sin_version   # antes de crear VersionAntecedentes: solo el 503
 *     php database/salud360_t011/probar_t4.php con_version   # con VersionAntecedentes: el resto
 *
 * Sale con código 1 si algo falla. Escribe en la base descartable; se deshace con `limpiar.sql`.
 */

require __DIR__ . '/comun.php';

// ----------------------------------------------------------------------------------------------------------------
if ($modo === 'sin_version') {
    caso('503 antecedentes_no_disponibles sin la marca de versión, sin escribir nada', function ($ok) {
        $antes = foto();
        list($s, $j) = pedir('PUT', 'consultas/900109/antecedentes', ['familiares' => ['nota' => ['texto' => 'No tiene que llegar']]]);
        $ok($s === 503, 'status' . igual($s, 503));
        $ok(isset($j['codigo']) && $j['codigo'] === 'antecedentes_no_disponibles', 'codigo' . igual(isset($j['codigo']) ? $j['codigo'] : null, 'antecedentes_no_disponibles'));
        $ok(foto() === $antes, 'las tablas cambiaron');
    });
    echo "\n$casos casos, $fallas con fallas\n";
    exit($fallas === 0 ? 0 : 1);
}

// ----------------------------------------------------------------------------------------------------------------
// Errores de acceso y de forma: nunca escriben.

caso('401 sin token', function ($ok) {
    list($s, $j) = pedir('PUT', 'consultas/900109/antecedentes', [], false);
    $ok($s === 401, 'status' . igual($s, 401));
});

caso('404 consulta inexistente', function ($ok) {
    list($s, $j) = pedir('PUT', 'consultas/999999999/antecedentes', ['familiares' => ['nota' => ['texto' => 'x']]]);
    $ok($s === 404, 'status' . igual($s, 404));
});

caso('404 consulta borrada', function ($ok) {
    list($s) = pedir('PUT', 'consultas/900110/antecedentes', ['familiares' => ['nota' => ['texto' => 'x']]]);
    $ok($s === 404, 'status' . igual($s, 404));
});

caso('403 sin_permiso: paciente fuera de la cartera', function ($ok) {
    list($s, $j) = pedir('PUT', 'consultas/900401/antecedentes', ['familiares' => ['nota' => ['texto' => 'x']]]);
    $ok($s === 403 && $j['codigo'] === 'sin_permiso', "status $s codigo " . (isset($j['codigo']) ? $j['codigo'] : ''));
});

caso('403 consulta_ajena: consulta de otro médico', function ($ok) {
    $antes = foto();
    list($s, $j) = pedir('PUT', 'consultas/900111/antecedentes', ['familiares' => ['nota' => ['texto' => 'x']]]);
    $ok($s === 403 && $j['codigo'] === 'consulta_ajena', "status $s codigo " . (isset($j['codigo']) ? $j['codigo'] : ''));
    $ok(foto() === $antes, 'las tablas cambiaron');
});

caso('422 datos: personales sin ref, estado inválido, texto que no es texto, cuerpo que no es objeto', function ($ok) {
    $antes = foto();
    foreach ([
        ['personales' => ['campos' => ['qx' => ['estado' => 'si']]]],
        ['familiares' => ['campos' => ['hta' => ['estado' => 'quizas']]]],
        ['familiares' => ['nota' => ['texto' => null]]],
        ['familiares' => 'texto'],
    ] as $cuerpo) {
        list($s, $j) = pedir('PUT', 'consultas/900109/antecedentes', $cuerpo);
        $ok($s === 422 && $j['codigo'] === 'datos', 'status ' . $s . ' con ' . json_encode($cuerpo));
    }
    $ok(foto() === $antes, 'las tablas cambiaron');
});

// ----------------------------------------------------------------------------------------------------------------
// Personales

caso('ítem en 0 de la consulta abierta: se numera con la cuenta de la web + 1 sin contarse a sí mismo', function ($ok) {
    // Paciente 900001: 8 ítems de consultas cerradas (el de la borrada no cuenta) => 9.
    list($s, $j) = pedir('PUT', 'consultas/900109/antecedentes', ['personales' => ['ref' => 'loc-a', 'campos' => [
        'qx' => ['estado' => 'si', 'detalle' => 'Amigdalectomía (prueba)'],
    ]]]);
    $ok($s === 200, "status $s");
    $ok($j['version_antecedentes'] === 2, 'version');
    $ok($j['personales'] === ['ref' => 'loc-a', 'id' => '900409', 'numero' => 9], 'personales ' . json_encode($j['personales']));
    $f = fila('antecedentes_personales', 900409);
    $ok((int) $f['numero'] === 9 && (int) $f['qx'] === 1 && $f['qx_detalle'] === 'Amigdalectomía (prueba)', 'fila ' . json_encode($f));
    // Lo que no vino no se tocó.
    $ok((int) $f['alergias'] === 1 && $f['alergia_detalle'] === 'Alta de la app sin número (prueba)', 'alergias pisadas');
});

caso('alta de ítem en una consulta nueva: número = cuenta de la web + 1 (aunque quede repetido, D10)', function ($ok) {
    // Paciente 900002: 4 ítems en cerradas con números 1, 2, 2, 5 => 5.
    list($s, $j) = pedir('POST', 'consultas/abrir', ['paciente_id' => 900002, 'tipo' => 'control']);
    $ok($s === 201, "abrir: status $s");
    $consulta = $j['consulta']['id'];
    file_put_contents(sys_get_temp_dir() . '/t011_consulta_900002', (string) $consulta);
    $items = (int) valor('SELECT COUNT(*) FROM antecedentes_personales WHERE paciente_id = 900002');
    list($s, $j) = pedir('PUT', "consultas/$consulta/antecedentes", ['personales' => ['ref' => 'loc-b', 'campos' => [
        'enfermedad_actual' => ['texto' => 'Bronquitis (prueba)'],
    ]]]);
    $ok($s === 200, "status $s");
    $ok($j['personales']['numero'] === 5, 'numero' . igual($j['personales']['numero'], 5));
    $f = fila('antecedentes_personales', (int) $j['personales']['id']);
    $ok($f !== false && (int) $f['consulta_id'] === $consulta && (int) $f['activo'] === 1, 'fila ' . json_encode($f));
    $ok($f['enfermedad_actual'] === 'Bronquitis (prueba)', 'enfermedad_actual');
    // Lo no recibido nace «sin cargar» y vacío, nunca en «no».
    foreach (['internaciones', 'alergias', 'qx', 'traumatismos', 'transfusiones', 'otro'] as $col) {
        $ok((int) $f[$col] === 2, "$col" . igual((int) $f[$col], 2));
    }
    foreach (['alergia_detalle', 'qx_detalle', 'traumatismos_detalle', 'transfusiones_detalle', 'otro_detalle'] as $col) {
        $ok($f[$col] === '', "$col vacío");
    }
    $ok((int) valor('SELECT COUNT(*) FROM antecedentes_personales WHERE paciente_id = 900002') === $items + 1, 'no creó exactamente un ítem');
});

caso('reenvío del mismo ítem: actualiza el mismo, no duplica ni cambia el número', function ($ok) {
    $consulta = (int) file_get_contents(sys_get_temp_dir() . '/t011_consulta_900002');
    $items = (int) valor('SELECT COUNT(*) FROM antecedentes_personales WHERE paciente_id = 900002');
    $id = (int) valor('SELECT id FROM antecedentes_personales WHERE consulta_id = ?', [$consulta]);
    list($s, $j) = pedir('PUT', "consultas/$consulta/antecedentes", ['personales' => ['ref' => 'loc-b', 'campos' => [
        'alergias' => ['estado' => 'si', 'detalle' => 'Ibuprofeno (prueba)'],
    ]]]);
    $ok($s === 200, "status $s");
    $ok($j['personales'] === ['ref' => 'loc-b', 'id' => (string) $id, 'numero' => 5], 'personales ' . json_encode($j['personales']));
    $ok((int) valor('SELECT COUNT(*) FROM antecedentes_personales WHERE paciente_id = 900002') === $items, 'duplicó');
    $f = fila('antecedentes_personales', $id);
    $ok($f['enfermedad_actual'] === 'Bronquitis (prueba)' && (int) $f['alergias'] === 1, 'fila ' . json_encode($f));
});

caso('escritura en una consulta propia ya cerrada (RF-46): crea el ítem con número', function ($ok) {
    list($s, $j) = pedir('POST', 'consultas/abrir', ['paciente_id' => 900003, 'tipo' => 'enfermedad']);
    $consulta = $j['consulta']['id'];
    list($s) = pedir('POST', "consultas/$consulta/cerrar", ['fecha' => '2026-12-01']);
    $ok($s === 200, "cerrar: status $s");
    $ok((int) valor('SELECT activo FROM consultas WHERE id = ?', [$consulta]) === 1, 'la consulta no quedó cerrada');
    list($s, $j) = pedir('PUT', "consultas/$consulta/antecedentes", [
        'personales' => ['ref' => 'loc-c', 'campos' => ['traumatismos' => ['estado' => 'si', 'detalle' => 'Esguince (prueba)']]],
        'familiares' => ['campos' => ['dbt' => ['estado' => 'si']]],
    ]);
    $ok($s === 200, "status $s");
    // Paciente 900003 no tenía ítems: el primero es el 1.
    $ok($j['personales']['numero'] === 1, 'numero' . igual($j['personales']['numero'], 1));
    $ok($j['familiares']['vigente'] === true && $j['familiares']['id'] !== null, 'familiares ' . json_encode($j['familiares']));
    // Sin ficha vigente: nace con lo recibido y el resto «sin cargar» (RF-15).
    $f = fila('antecedentes_familiares', (int) $j['familiares']['id']);
    $ok((int) $f['dbt'] === 1 && (int) $f['hta'] === 2 && (int) $f['tabaquismo'] === 2 && $f['nota'] === '', 'ficha ' . json_encode($f));
});

caso('vaciado explícito y sin_cargar en un ítem de una consulta cerrada', function ($ok) {
    // 900401 (consulta 900101, cerrada): alergias 1 'Penicilina', enfermedad actual escrita.
    list($s, $j) = pedir('PUT', 'consultas/900101/antecedentes', ['personales' => ['ref' => 'loc-d', 'campos' => [
        'alergias' => ['detalle' => ''],
        'enfermedad_actual' => ['texto' => ''],
        'qx' => ['estado' => 'sin_cargar', 'detalle' => 'no tiene que quedar'],
    ]]]);
    $ok($s === 200, "status $s");
    $ok($j['personales']['numero'] === 1, 'el número bueno no cambia');
    $f = fila('antecedentes_personales', 900401);
    $ok((int) $f['alergias'] === 1 && $f['alergia_detalle'] === '', 'alergias ' . json_encode([$f['alergias'], $f['alergia_detalle']]));
    $ok($f['enfermedad_actual'] === '', 'enfermedad_actual no se vació');
    $ok((int) $f['qx'] === 2 && $f['qx_detalle'] === '', 'qx ' . json_encode([$f['qx'], $f['qx_detalle']]));
});

// ----------------------------------------------------------------------------------------------------------------
// Familiares

caso('ficha copiada de la vigente sin pisar lo no tocado (RF-10, RF-14)', function ($ok) {
    // Paciente 900001: la vigente es 900603 (consulta 900109: asma «Sí» con detalle, el resto sin cargar).
    $vigente = fila('antecedentes_familiares', 900603);
    list($s, $j) = pedir('PUT', 'consultas/900106/antecedentes', ['familiares' => [
        'campos' => ['hta' => ['estado' => 'no', 'detalle' => 'no tiene que quedar']],
        'nota' => ['texto' => "Nota nueva (prueba):\nsegunda línea | con barra"],
    ]]);
    $ok($s === 200, "status $s");
    $ok($j['familiares']['vigente'] === true, 'vigente');
    $id = (int) $j['familiares']['id'];
    file_put_contents(sys_get_temp_dir() . '/t011_ficha_900106', (string) $id);
    $ok($id > 900603, 'no creó una ficha nueva');
    $f = fila('antecedentes_familiares', $id);
    $ok((int) $f['consulta_id'] === 900106 && (int) $f['activo'] === 1, 'consulta/activo');
    $ok((int) $f['hta'] === 0 && $f['hta_detalle'] === '', 'hta');
    $ok($f['nota'] === "Nota nueva (prueba):\nsegunda línea | con barra", 'nota no llegó entera');
    foreach (R_CASILLAS as $col) {
        if ($col === 'hta') {
            continue;
        }
        $ok((int) $f[$col] === (int) $vigente[$col] && $f[$col . '_detalle'] === $vigente[$col . '_detalle'], "$col no se copió");
    }
    $ok(fila('antecedentes_familiares', 900603) === $vigente, 'tocó la vigente anterior');
});

caso('ficha propia vigente: solo lo recibido (RF-11)', function ($ok) {
    $id = (int) file_get_contents(sys_get_temp_dir() . '/t011_ficha_900106');
    $antes = fila('antecedentes_familiares', $id);
    $fichas = (int) valor('SELECT COUNT(*) FROM antecedentes_familiares WHERE paciente_id = 900001');
    list($s, $j) = pedir('PUT', 'consultas/900106/antecedentes', ['familiares' => ['campos' => ['enf_cv' => ['estado' => 'si', 'detalle' => 'Abuelo (prueba)']]]]);
    $ok($s === 200 && $j['familiares'] === ['id' => (string) $id, 'vigente' => true], 'respuesta ' . json_encode($j));
    $ok((int) valor('SELECT COUNT(*) FROM antecedentes_familiares WHERE paciente_id = 900001') === $fichas, 'creó otra ficha');
    $f = fila('antecedentes_familiares', $id);
    $ok((int) $f['enf_cv'] === 1 && $f['enf_cv_detalle'] === 'Abuelo (prueba)', 'enf_cv');
    $f['enf_cv'] = $antes['enf_cv'];
    $f['enf_cv_detalle'] = $antes['enf_cv_detalle'];
    $f['updated_at'] = $antes['updated_at'];
    $ok($f === $antes, 'cambió algo más');
});

caso('ficha propia no vigente: se escribe ahí, no toca la vigente y responde vigente: false (RF-13)', function ($ok) {
    $vigenteId = (int) file_get_contents(sys_get_temp_dir() . '/t011_ficha_900106');
    $vigente = fila('antecedentes_familiares', $vigenteId);
    list($s, $j) = pedir('PUT', 'consultas/900105/antecedentes', ['familiares' => ['nota' => ['texto' => 'Nota en la ficha vieja (prueba)']]]);
    $ok($s === 200 && $j['familiares'] === ['id' => '900602', 'vigente' => false], 'respuesta ' . json_encode($j));
    $ok(fila('antecedentes_familiares', 900602)['nota'] === 'Nota en la ficha vieja (prueba)', 'no escribió en la propia');
    $ok(fila('antecedentes_familiares', $vigenteId) === $vigente, 'tocó la vigente');
    $ok((int) fila('antecedentes_familiares', 900602)['activo'] === 1, 'activo');
});

caso('no_guardados: clave desconocida, parte desconocida y texto sobre el tope (no se recorta)', function ($ok) {
    $id = (int) file_get_contents(sys_get_temp_dir() . '/t011_ficha_900106');
    $antes = fila('antecedentes_familiares', $id);
    $largo = str_repeat('ñ', 16384);
    list($s, $j) = pedir('PUT', 'consultas/900106/antecedentes', [
        'familiares' => ['campos' => ['vapeo' => ['estado' => 'si'], 'asma' => ['estado' => 'si', 'detalle' => $largo]], 'nota' => ['texto' => $largo]],
        'otros' => ['x' => 1],
    ]);
    $ok($s === 200, "status $s");
    $ok($j['no_guardados'] === ['otros', 'familiares.vapeo', 'familiares.asma.detalle', 'familiares.nota'], 'no_guardados ' . json_encode($j['no_guardados']));
    $f = fila('antecedentes_familiares', $id);
    $ok($f['nota'] === $antes['nota'] && $f['asma_detalle'] === $antes['asma_detalle'], 'escribió un texto sobre el tope');
    $ok((int) $f['asma'] === 1, 'el estado igual se guarda');
});

caso('el tope justo entra entero (16383 caracteres de 2 bytes)', function ($ok) {
    $id = (int) file_get_contents(sys_get_temp_dir() . '/t011_ficha_900106');
    $justo = str_repeat('ñ', 16383);
    list($s, $j) = pedir('PUT', 'consultas/900106/antecedentes', ['familiares' => ['nota' => ['texto' => $justo]]]);
    $ok($s === 200 && $j['no_guardados'] === [], 'respuesta ' . $s . ' ' . json_encode(isset($j['no_guardados']) ? $j['no_guardados'] : null));
    $ok(fila('antecedentes_familiares', $id)['nota'] === $justo, 'la nota no quedó entera');
});

caso('la nota llega exacta, con espacios al principio y al final (sin el recorte de Laravel)', function ($ok) {
    $id = (int) file_get_contents(sys_get_temp_dir() . '/t011_ficha_900106');
    $nota = "  con espacios (prueba)  \n";
    list($s) = pedir('PUT', 'consultas/900106/antecedentes', ['familiares' => ['nota' => ['texto' => $nota]]]);
    $ok($s === 200 && fila('antecedentes_familiares', $id)['nota'] === $nota, 'la nota cambió');
});

caso('nota vaciada a propósito', function ($ok) {
    $id = (int) file_get_contents(sys_get_temp_dir() . '/t011_ficha_900106');
    list($s) = pedir('PUT', 'consultas/900106/antecedentes', ['familiares' => ['nota' => ['texto' => '']]]);
    $ok($s === 200 && fila('antecedentes_familiares', $id)['nota'] === '', 'no se vació');
});

caso('cuerpo sin cambios: no crea ítem vacío ni ficha', function ($ok) {
    // `consultas` cambia: el pedido igual marca la consulta como actualizada.
    $antes = foto(['antecedentes_personales', 'antecedentes_familiares', 'internaciones']);
    list($s, $j) = pedir('PUT', 'consultas/900301/antecedentes', ['personales' => ['ref' => 'loc-e', 'campos' => []], 'familiares' => []]);
    $ok($s === 200, "status $s");
    $ok($j['personales'] === ['ref' => 'loc-e', 'id' => null, 'numero' => null], 'personales ' . json_encode($j['personales']));
    $ok($j['familiares'] === ['id' => null, 'vigente' => false], 'familiares ' . json_encode($j['familiares']));
    $ok(foto(['antecedentes_personales', 'antecedentes_familiares', 'internaciones']) === $antes, 'las tablas cambiaron');
});

// ----------------------------------------------------------------------------------------------------------------
// Bloqueo por paciente

caso('con el bloqueo del paciente tomado por otro, espera y responde 503 antecedentes_ocupados sin escribir', function ($ok) {
    global $pdo;
    $pdo->query("SELECT GET_LOCK('salud360_ant_900001', 0)");
    $antes = foto();
    $t = microtime(true);
    list($s, $j) = pedir('PUT', 'consultas/900107/antecedentes', ['personales' => ['ref' => 'loc-f', 'campos' => ['otro' => ['estado' => 'si']]]]);
    $espera = microtime(true) - $t;
    $pdo->query("SELECT RELEASE_LOCK('salud360_ant_900001')");
    $ok($s === 503 && $j['codigo'] === 'antecedentes_ocupados', "status $s");
    $ok($espera >= 9, 'no esperó el bloqueo (' . round($espera, 1) . ' s)');
    $ok(foto() === $antes, 'escribió igual');
});

// `php artisan serve` atiende de a un pedido: esto prueba dos envíos que llegan juntos, no la carrera real, que se prueba
// con `concurrencia_t4.php` (dos procesos de Laravel escribiendo a la vez).
caso('dos envíos que llegan juntos con el primer dato de una consulta crean un solo ítem con un solo número', function ($ok) {
    global $url, $token;
    list($s, $j) = pedir('POST', 'consultas/abrir', ['paciente_id' => 900002, 'tipo' => 'telemedicina']);
    $consulta = $j['consulta']['id'];
    $esperado = 1 + (int) valor('SELECT COUNT(*) FROM antecedentes_personales a JOIN consultas c ON c.id = a.consulta_id
        WHERE a.paciente_id = 900002 AND a.activo = 1 AND c.activo = 1');
    $multi = curl_multi_init();
    $hs = [];
    foreach (['transfusiones', 'otro'] as $campo) {
        $h = curl_init("$url/api/salud360/consultas/$consulta/antecedentes");
        curl_setopt_array($h, [
            CURLOPT_CUSTOMREQUEST => 'PUT', CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30,
            CURLOPT_HTTPHEADER => ['Accept: application/json', 'Content-Type: application/json', 'Authorization: Bearer ' . $token],
            CURLOPT_POSTFIELDS => json_encode(['personales' => ['ref' => 'loc-g', 'campos' => [$campo => ['estado' => 'si']]]]),
        ]);
        curl_multi_add_handle($multi, $h);
        $hs[] = $h;
    }
    do {
        curl_multi_exec($multi, $activos);
        curl_multi_select($multi);
    } while ($activos > 0);
    $numeros = [];
    foreach ($hs as $h) {
        $ok(curl_getinfo($h, CURLINFO_HTTP_CODE) === 200, 'status ' . curl_getinfo($h, CURLINFO_HTTP_CODE));
        $r = json_decode(curl_multi_getcontent($h), true);
        $numeros[] = $r['personales']['numero'];
        curl_multi_remove_handle($multi, $h);
    }
    curl_multi_close($multi);
    $ok((int) valor('SELECT COUNT(*) FROM antecedentes_personales WHERE consulta_id = ?', [$consulta]) === 1, 'creó más de un ítem');
    $ok($numeros === [$esperado, $esperado], 'números ' . json_encode($numeros) . " (esperado $esperado)");
    $f = fila('antecedentes_personales', (int) valor('SELECT id FROM antecedentes_personales WHERE consulta_id = ?', [$consulta]));
    $ok((int) $f['transfusiones'] === 1 && (int) $f['otro'] === 1, 'se perdió uno de los dos cambios');
});

@unlink(sys_get_temp_dir() . '/t011_consulta_900002');
@unlink(sys_get_temp_dir() . '/t011_ficha_900106');
echo "\n$casos casos, $fallas con fallas\n";
exit($fallas === 0 ? 0 : 1);
