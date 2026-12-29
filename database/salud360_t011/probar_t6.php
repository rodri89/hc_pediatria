<?php
/**
 * Pruebas por HTTP de T6 de la spec 011 de Salud 360 contra la base descartable `hc_pediatrica_t011`, recién cargada
 * con `cargar.sql` y `cargar_http.sql`:
 *   1. el formato viejo de antecedentes (`PUT consultas/{id}/secciones`, el que manda hoy la app instalada) conserva
 *      su significado y escribe la nota de familiares;
 *   2. las internaciones (`PUT consultas/{id}/registros`) se cuelgan del ítem de su consulta, se numeran dentro de él
 *      y lo marcan «Internaciones: Sí»; con `item_id` solo si el ítem es de esa consulta.
 *
 * Los cuerpos tienen la forma exacta que arma la app: `HcSeccionesRequest` (`{"secciones": {...}}`, valores
 * "<tilde>|<detalle>" con la tilde 0/1 de la fila local) y `HcRegistrosRequest` (`ref`, `tipo`, `id`, `fecha`,
 * `campos`, `borrado`, con `encodeDefaults = true`: los nulos viajan).
 *
 * Uso: T011_URL=... T011_TOKEN=... T011_CNF=... php database/salud360_t011/probar_t6.php con_version | sin_version
 * (el formato viejo y las internaciones no dependen de la marca; el modo solo dice si `guardarSecciones` suma
 * `version_antecedentes`, T7). Ver §7 de la nota.
 */

require __DIR__ . '/comun.php';

function registro($ref, array $campos, $id = null, array $extra = [])
{
    return array_merge(['ref' => $ref, 'tipo' => 'internacion', 'id' => $id, 'fecha' => null, 'campos' => $campos, 'borrado' => false], $extra);
}

function internacion($motivo)
{
    return ['motivo' => $motivo, 'lugar' => 'Hospital de prueba', 'duracion' => '2 días', 'indicacion_alta' => ''];
}

// ----------------------------------------------------------------------------------------------------------------
// Formato viejo

caso('formato viejo: la respuesta tiene exactamente las claves de siempre (con la marca, más version_antecedentes)', function ($ok) {
    global $modo;
    list($s, $j) = pedir('PUT', 'consultas/900106/secciones', ['secciones' => [
        'motivo_consulta' => ['texto' => 'Control (prueba)'],
        'antecedentes_familiares' => ['hta' => '0|'],
        'seccion_que_no_existe' => ['texto' => 'x'],
    ]]);
    $ok($s === 200, "status $s");
    $claves = ['ok', 'guardadas', 'desconocidas', 'updated_at'];
    if ($modo === 'con_version') {
        $claves[] = 'version_antecedentes';
    }
    $ok(array_keys($j) === $claves, 'claves ' . json_encode(array_keys($j)));
    $ok($j['guardadas'] === ['motivo_consulta', 'antecedentes_familiares'], 'guardadas ' . json_encode($j['guardadas']));
    $ok($j['desconocidas'] === ['seccion_que_no_existe'], 'desconocidas');
});

caso('formato viejo, ficha nueva: copia de la vigente con lo recibido encima (también desde la app instalada)', function ($ok) {
    // El caso anterior ya creó la ficha de la consulta 900106 como copia de la vigente (900603).
    $id = (int) valor('SELECT id FROM antecedentes_familiares WHERE consulta_id = 900106');
    $f = fila('antecedentes_familiares', $id);
    $v = fila('antecedentes_familiares', 900603);
    $ok($id > 900603 && (int) $f['activo'] === 1, 'no creó la ficha');
    $ok((int) $f['hta'] === 0, 'hta');
    $ok((int) $f['asma'] === 1 && $f['asma_detalle'] === $v['asma_detalle'], 'no copió la vigente');
    file_put_contents(sys_get_temp_dir() . '/t011_ficha_900106', (string) $id);
});

caso('formato viejo: la nota de familiares se escribe ("1|texto", A1) y llega entera', function ($ok) {
    $id = (int) file_get_contents(sys_get_temp_dir() . '/t011_ficha_900106');
    $nota = "Nota desde la app instalada (prueba)\ncon | barra";
    list($s, $j) = pedir('PUT', 'consultas/900106/secciones', ['secciones' => ['antecedentes_familiares' => ['nota' => "1|$nota"]]]);
    $ok($s === 200 && $j['guardadas'] === ['antecedentes_familiares'], 'respuesta ' . json_encode($j));
    $ok(fila('antecedentes_familiares', $id)['nota'] === $nota, 'nota');
});

caso('formato viejo: "0|" en la nota no la borra (vaciar solo con el formato nuevo)', function ($ok) {
    $antes = fila('antecedentes_familiares', 900602)['nota'];
    list($s, $j) = pedir('PUT', 'consultas/900105/secciones', ['secciones' => ['antecedentes_familiares' => ['nota' => '0|']]]);
    $ok($s === 200, "status $s");
    $ok($j['guardadas'] === [], 'guardadas ' . json_encode($j['guardadas']));
    $ok(fila('antecedentes_familiares', 900602)['nota'] === $antes && $antes !== '', 'borró la nota');
});

caso('formato viejo: "1|" no borra el detalle, "0|" sigue siendo No, "0|texto" guarda el texto y la enfermedad actual vacía no se borra', function ($ok) {
    // Ítem 900401 (consulta 900101): alergias 1 'Penicilina (inventado)', enfermedad actual escrita.
    list($s) = pedir('PUT', 'consultas/900101/secciones', ['secciones' => ['antecedentes_personales' => [
        'alergias' => '1|',
        'qx' => '0|',
        'traumatismos' => '0|Golpe leve (prueba)',
        'enfermedad_actual' => '0|',
        'nota' => '1|La nota de personales no existe en pediatría',
    ]]]);
    $ok($s === 200, "status $s");
    $f = fila('antecedentes_personales', 900401);
    $ok((int) $f['alergias'] === 1 && $f['alergia_detalle'] === 'Penicilina (inventado)', 'alergias ' . json_encode([$f['alergias'], $f['alergia_detalle']]));
    $ok((int) $f['qx'] === 0 && $f['qx_detalle'] === '', 'qx');
    $ok((int) $f['traumatismos'] === 0 && $f['traumatismos_detalle'] === 'Golpe leve (prueba)', 'traumatismos');
    $ok($f['enfermedad_actual'] === 'Bronquiolitis de prueba', 'borró la enfermedad actual');
    $ok((int) $f['numero'] === 1, 'cambió el número');
});

caso('formato viejo, consulta sin ítem: se crea con el número de la web y el resto «sin cargar»', function ($ok) {
    list($s, $j) = pedir('PUT', 'consultas/900301/secciones', ['secciones' => ['antecedentes_personales' => ['alergias' => '1|Leche (prueba)']]]);
    $ok($s === 200 && $j['guardadas'] === ['antecedentes_personales'], 'respuesta ' . json_encode($j));
    $f = fila('antecedentes_personales', (int) valor('SELECT id FROM antecedentes_personales WHERE consulta_id = 900301'));
    $ok($f !== false && (int) $f['numero'] === 1 && (int) $f['activo'] === 1, 'ítem ' . json_encode($f));
    $ok((int) $f['alergias'] === 1 && $f['alergia_detalle'] === 'Leche (prueba)', 'alergias');
    $ok((int) $f['internaciones'] === 2 && (int) $f['qx'] === 2 && $f['enfermedad_actual'] === '', 'el resto no quedó «sin cargar»');
});

caso('formato viejo: un texto sobre el tope no se escribe ni se recorta y se informa (no_guardados)', function ($ok) {
    $id = (int) file_get_contents(sys_get_temp_dir() . '/t011_ficha_900106');
    $antes = fila('antecedentes_familiares', $id);
    list($s, $j) = pedir('PUT', 'consultas/900106/secciones', ['secciones' => ['antecedentes_familiares' => [
        'nota' => '1|' . str_repeat('ñ', 16384), 'dbt' => '1|Tío (prueba)',
    ]]]);
    $ok($s === 200, "status $s");
    $ok(isset($j['no_guardados']) && $j['no_guardados'] === ['familiares.nota'], 'no_guardados ' . json_encode(isset($j['no_guardados']) ? $j['no_guardados'] : null));
    $f = fila('antecedentes_familiares', $id);
    $ok($f['nota'] === $antes['nota'], 'escribió la nota');
    $ok((int) $f['dbt'] === 1 && $f['dbt_detalle'] === 'Tío (prueba)', 'lo demás no se guardó');
});

caso('formato viejo: la lectura vieja trae la nota de familiares ("1|texto") y no la trae vacía', function ($ok) {
    list(, $j) = pedir('GET', 'consultas/900105');
    $ok(isset($j['secciones']['antecedentes_familiares']['nota'])
        && $j['secciones']['antecedentes_familiares']['nota'] === '1|' . fila('antecedentes_familiares', 900602)['nota'], 'nota en la lectura vieja');
    list(, $j) = pedir('GET', 'consultas/900109');
    $ok(!isset($j['secciones']['antecedentes_familiares']['nota']), 'trae una nota vacía');
});

// ----------------------------------------------------------------------------------------------------------------
// Internaciones

caso('internación de la app instalada (sin item_id): cuelga del ítem de la consulta y se numera dentro de él', function ($ok) {
    // Consulta 900103: ítem 900403 con dos internaciones (1 y 2).
    list($s, $j) = pedir('PUT', 'consultas/900103/registros', ['registros' => [registro('loc-int-1', internacion('Neumonía (prueba)'))]]);
    $ok($s === 200, "status $s");
    $ok(array_keys($j) === ['ok', 'ids', 'desconocidos', 'updated_at'], 'claves ' . json_encode(array_keys($j)));
    $f = fila('internaciones', (int) $j['ids']['loc-int-1']);
    $ok((int) $f['antecedentes_personales_id'] === 900403 && (int) $f['numero'] === 3 && (int) $f['consulta_id'] === 900103, 'fila ' . json_encode($f));
    $ok((int) fila('antecedentes_personales', 900403)['internaciones'] === 1, 'marca');
});

caso('internación en un ítem sin marca: la primera del ítem y lo marca «Internaciones: Sí»', function ($ok) {
    // Consulta 900105: ítem 900405 con internaciones = 2 y sin internaciones.
    list($s, $j) = pedir('PUT', 'consultas/900105/registros', ['registros' => [registro('loc-int-2', internacion('Bronquiolitis (prueba)'))]]);
    $f = fila('internaciones', (int) $j['ids']['loc-int-2']);
    $ok((int) $f['antecedentes_personales_id'] === 900405 && (int) $f['numero'] === 1, 'fila ' . json_encode($f));
    $item = fila('antecedentes_personales', 900405);
    $ok((int) $item['internaciones'] === 1 && (int) $item['numero'] === 5, 'ítem ' . json_encode([$item['internaciones'], $item['numero']]));
});

caso('internación en una consulta sin ítem: se crea el ítem con número (nunca 0) y marcado', function ($ok) {
    list(, $j) = pedir('POST', 'consultas/abrir', ['paciente_id' => 900002, 'tipo' => 'control']);
    $consulta = $j['consulta']['id'];
    list($s, $j) = pedir('PUT', "consultas/$consulta/registros", ['registros' => [registro('loc-int-3', internacion('Deshidratación (prueba)'))]]);
    $ok($s === 200, "status $s");
    $items = (int) valor('SELECT COUNT(*) FROM antecedentes_personales WHERE consulta_id = ?', [$consulta]);
    $item = fila('antecedentes_personales', (int) valor('SELECT id FROM antecedentes_personales WHERE consulta_id = ?', [$consulta]));
    $ok($items === 1, "ítems de la consulta: $items");
    $ok((int) $item['numero'] === 5 && (int) $item['internaciones'] === 1, 'ítem ' . json_encode([$item['numero'], $item['internaciones']]));
    $f = fila('internaciones', (int) $j['ids']['loc-int-3']);
    $ok((int) $f['antecedentes_personales_id'] === (int) $item['id'] && (int) $f['numero'] === 1, 'internación');
    $ok((int) valor('SELECT COUNT(*) FROM antecedentes_personales WHERE numero = 0 AND paciente_id = 900002') === 0, 'quedó un ítem en 0');
});

caso('internación con item_id del ítem en 0 de esta consulta: cuelga ahí, lo numera y lo marca', function ($ok) {
    list($s, $j) = pedir('PUT', 'consultas/900109/registros', ['registros' => [registro('loc-int-4', internacion('Fiebre (prueba)'), null, ['item_id' => '900409'])]]);
    $ok($s === 200 && isset($j['ids']['loc-int-4']), 'respuesta ' . json_encode($j));
    $f = fila('internaciones', (int) $j['ids']['loc-int-4']);
    $ok((int) $f['antecedentes_personales_id'] === 900409 && (int) $f['numero'] === 1, 'fila');
    $item = fila('antecedentes_personales', 900409);
    $ok((int) $item['numero'] === 9 && (int) $item['internaciones'] === 1, 'ítem ' . json_encode([$item['numero'], $item['internaciones']]));
});

caso('internación con item_id de otra consulta o de otro paciente: no se guarda y se informa', function ($ok) {
    $antes = foto();
    list($s, $j) = pedir('PUT', 'consultas/900109/registros', ['registros' => [
        registro('loc-int-5', internacion('Ajena (prueba)'), null, ['item_id' => '900401']),
        registro('loc-int-6', internacion('Otro paciente (prueba)'), null, ['item_id' => '900411']),
        registro('loc-int-7', internacion('Inexistente (prueba)'), null, ['item_id' => '999999999']),
    ]]);
    $ok($s === 200, "status $s");
    $ok($j['ids'] === [] && $j['no_guardados'] === ['loc-int-5', 'loc-int-6', 'loc-int-7'], 'respuesta ' . json_encode($j));
    $ok(foto(['antecedentes_personales', 'antecedentes_familiares', 'internaciones']) === array_slice($antes, 1, 3, true), 'escribió algo');
});

caso('internación con un texto sobre el tope: no se guarda ni se recorta', function ($ok) {
    $antes = foto(['internaciones']);
    list($s, $j) = pedir('PUT', 'consultas/900103/registros', ['registros' => [registro('loc-int-8', ['motivo' => str_repeat('a', 16384)])]]);
    $ok($s === 200 && $j['no_guardados'] === ['loc-int-8'] && $j['ids'] === [], 'respuesta ' . json_encode($j));
    $ok(foto(['internaciones']) === $antes, 'escribió');
});

caso('editar una internación ya enviada no la mueve de ítem ni la renumera', function ($ok) {
    list($s, $j) = pedir('PUT', 'consultas/900109/registros', ['registros' => [registro('loc-int-9', internacion('Motivo corregido (prueba)'), '900501')]]);
    $ok($s === 200 && $j['ids'] === ['loc-int-9' => '900501'], 'respuesta ' . json_encode($j));
    $f = fila('internaciones', 900501);
    $ok($f['motivo'] === 'Motivo corregido (prueba)' && (int) $f['antecedentes_personales_id'] === 900403 && (int) $f['numero'] === 1, 'fila ' . json_encode($f));
});

caso('con el bloqueo del paciente tomado: secciones y registros responden 503 sin escribir nada', function ($ok) {
    global $pdo;
    $pdo->query("SELECT GET_LOCK('salud360_ant_900001', 0)");
    $antes = foto(['antecedentes_personales', 'antecedentes_familiares', 'internaciones']);
    $motivo = valor('SELECT COUNT(*) FROM motivo_consultas WHERE consulta_id = 900107');
    list($s1, $j1) = pedir('PUT', 'consultas/900107/secciones', ['secciones' => [
        'motivo_consulta' => ['texto' => 'No tiene que quedar'],
        'antecedentes_familiares' => ['hta' => '1|'],
    ]]);
    list($s2, $j2) = pedir('PUT', 'consultas/900107/registros', ['registros' => [registro('loc-int-10', internacion('No tiene que quedar'))]]);
    $pdo->query("SELECT RELEASE_LOCK('salud360_ant_900001')");
    $ok($s1 === 503 && $j1['codigo'] === 'antecedentes_ocupados', "secciones $s1");
    $ok($s2 === 503 && $j2['codigo'] === 'antecedentes_ocupados', "registros $s2");
    $ok(foto(['antecedentes_personales', 'antecedentes_familiares', 'internaciones']) === $antes, 'escribió antecedentes');
    $ok(valor('SELECT COUNT(*) FROM motivo_consultas WHERE consulta_id = 900107') === $motivo, 'escribió el motivo');
});

@unlink(sys_get_temp_dir() . '/t011_ficha_900106');
echo "\n$casos casos, $fallas con fallas\n";
exit($fallas === 0 ? 0 : 1);
