<?php

namespace App\Services\Salud360;

/**
 * Reglas puras del formato nuevo de antecedentes de la app (spec 011 de Salud 360): `PUT consultas/{id}/antecedentes`.
 * Sin base de datos ni Laravel, para poder probarlas con PHPUnit solo. Las usa `AntecedentesService`, que es quien lee
 * y escribe.
 *
 * El formato nuevo dice explícitamente lo que el médico tocó:
 *
 *   {"estado": "si" | "no" | "sin_cargar", "detalle": "texto"}   una casilla
 *   {"texto": "texto"}                                        la enfermedad actual o la nota
 *
 * Una clave presente es algo que el médico tocó; ausente, no se toca. Un `detalle` o `texto` presente con "" es un
 * vaciado a propósito. `no` y `sin_cargar` vacían el detalle de la casilla (como la web). `sin_cargar` se escribe 2,
 * que es con lo que nacen las columnas. El formato viejo (`secciones.antecedentes_*` con "<tilde>|<detalle>") no pasa
 * por acá y conserva su significado.
 *
 * Nunca se recorta un texto: si no entra en la columna no se escribe y queda en `no_guardados`. Hace falta porque
 * producción no tiene modo estricto y MySQL/MariaDB lo recortaría sin avisar.
 *
 * Compatible con PHP 7.1.
 */
class AntecedentesReglas
{
    const SI = 1;
    const NO = 0;
    const SIN_CARGAR = 2;

    /** Estado de la app => valor de la columna. */
    const ESTADOS = ['si' => self::SI, 'no' => self::NO, 'sin_cargar' => self::SIN_CARGAR];

    /**
     * Tope en caracteres de una columna `text` utf8mb4 (65535 bytes / 4), que es lo que son hoy todas las columnas de
     * texto de los antecedentes, en la copia local y en producción. Se usa si el que llama no informa el tope de la
     * columna.
     */
    const TOPE_POR_DEFECTO = 16383;

    /** Qué hacer con la ficha de familiares de la consulta (RF-10 a RF-15). */
    const FICHA_COPIAR_VIGENTE = 'copiar_vigente';
    const FICHA_NUEVA = 'nueva';
    const FICHA_ACTUALIZAR_PROPIA = 'actualizar_propia';
    const FICHA_PROPIA_NO_VIGENTE = 'propia_no_vigente';

    /**
     * Campos de cada parte: campo de la app => [columna de la opción o null, columna del texto o null].
     * Una casilla tiene las dos; la enfermedad actual y la nota, solo texto; internaciones, solo la opción.
     */
    const CAMPOS = [
        'personales' => [
            'enfermedad_actual' => [null, 'enfermedad_actual'],
            'internaciones' => ['internaciones', null],
            'alergias' => ['alergias', 'alergia_detalle'],
            'qx' => ['qx', 'qx_detalle'],
            'traumatismos' => ['traumatismos', 'traumatismos_detalle'],
            'transfusiones' => ['transfusiones', 'transfusiones_detalle'],
            'otro' => ['otro', 'otro_detalle'],
        ],
        'familiares' => [
            'hta' => ['hta', 'hta_detalle'],
            'dbt' => ['dbt', 'dbt_detalle'],
            'asma' => ['asma', 'asma_detalle'],
            'alergia' => ['alergia', 'alergia_detalle'],
            'enf_cv' => ['enf_cv', 'enf_cv_detalle'],
            'muerte_subita' => ['muerte_subita', 'muerte_subita_detalle'],
            'enf_celiaca' => ['enf_celiaca', 'enf_celiaca_detalle'],
            'enf_tiroideas' => ['enf_tiroideas', 'enf_tiroideas_detalle'],
            'enf_neurologicas' => ['enf_neurologicas', 'enf_neurologicas_detalle'],
            'convulsion_febril' => ['convulsion_febril', 'convulsion_febril_detalle'],
            'enf_psiquiatrica' => ['enf_psiquiatrica', 'enf_psiquiatrica_detalle'],
            'enf_oh' => ['enf_oh', 'enf_oh_detalle'],
            'tabaquismo' => ['tabaquismo', 'tabaquismo_detalle'],
            'otro' => ['otro', 'otro_detalle'],
        ],
    ];

    /** Textos sueltos de cada parte, fuera de `campos`: clave del cuerpo => columna. */
    const TEXTOS_SUELTOS = [
        'personales' => [],
        'familiares' => ['nota' => 'nota'],
    ];

    /** Claves de cada parte que no son datos (las lee el servicio, no se traducen). */
    const CLAVES_DE_CONTROL = [
        'personales' => ['ref', 'campos'],
        'familiares' => ['campos'],
    ];

    /**
     * Revisa la forma del cuerpo. Devuelve null si sirve o el motivo, para responder `422 datos` sin escribir nada.
     * Lo que tiene forma pero no se conoce (una casilla nueva, una parte de más) no es un error: lo informa
     * [traducir] en `no_guardados`.
     *
     * @param mixed $cuerpo
     * @return string|null
     */
    public static function validar($cuerpo)
    {
        if (!is_array($cuerpo)) {
            return 'El cuerpo tiene que ser un objeto.';
        }
        foreach (array_keys(self::CAMPOS) as $parte) {
            if (!array_key_exists($parte, $cuerpo)) {
                continue;
            }
            $bloque = $cuerpo[$parte];
            if (!is_array($bloque)) {
                return "«{$parte}» tiene que ser un objeto.";
            }
            if ($parte === 'personales' && (!isset($bloque['ref']) || !is_string($bloque['ref']) || $bloque['ref'] === '')) {
                return 'Falta la referencia del ítem de personales («ref»).';
            }
            if (array_key_exists('campos', $bloque)) {
                if (!is_array($bloque['campos'])) {
                    return "«$parte.campos» tiene que ser un objeto.";
                }
                foreach ($bloque['campos'] as $campo => $valor) {
                    $error = self::validarValor("$parte.$campo", $valor);
                    if ($error !== null) {
                        return $error;
                    }
                }
            }
            foreach (self::TEXTOS_SUELTOS[$parte] as $clave => $columna) {
                if (array_key_exists($clave, $bloque)) {
                    $error = self::validarValor("$parte.$clave", $bloque[$clave]);
                    if ($error !== null) {
                        return $error;
                    }
                }
            }
        }
        return null;
    }

    private static function validarValor($nombre, $valor)
    {
        if (!is_array($valor)) {
            return "«{$nombre}» tiene que ser un objeto.";
        }
        if (array_key_exists('estado', $valor) && !(is_string($valor['estado']) && isset(self::ESTADOS[$valor['estado']]))) {
            return "«$nombre.estado» tiene que ser si, no o sin_cargar.";
        }
        foreach (['detalle', 'texto'] as $clave) {
            if (array_key_exists($clave, $valor) && !is_string($valor[$clave])) {
                return "«$nombre.{$clave}» tiene que ser un texto.";
            }
        }
        return null;
    }

    /**
     * Columnas a escribir para una parte del cuerpo ya validado, y lo que no se pudo aplicar.
     *
     * @param string $parte  'personales' | 'familiares'
     * @param array  $bloque la parte del cuerpo
     * @param array  $topes  columna => tope en caracteres; lo que falte usa [TOPE_POR_DEFECTO]
     * @return array ['columnas' => [columna => valor], 'no_guardados' => ['<parte>.<campo>[.<detalle>]', ...]]
     */
    public static function traducir($parte, array $bloque, array $topes = [])
    {
        $columnas = [];
        $noGuardados = [];
        $campos = isset($bloque['campos']) && is_array($bloque['campos']) ? $bloque['campos'] : [];

        foreach ($campos as $campo => $valor) {
            if (!isset(self::CAMPOS[$parte][$campo])) {
                $noGuardados[] = "$parte.$campo";
                continue;
            }
            list($columnaOpcion, $columnaTexto) = self::CAMPOS[$parte][$campo];
            foreach (array_keys($valor) as $clave) {
                $admitida = ($clave === 'estado' && $columnaOpcion !== null)
                    || ($clave === 'detalle' && $columnaOpcion !== null && $columnaTexto !== null)
                    || ($clave === 'texto' && $columnaOpcion === null && $columnaTexto !== null);
                if (!$admitida) {
                    $noGuardados[] = "$parte.$campo.$clave";
                }
            }

            $estado = ($columnaOpcion !== null && array_key_exists('estado', $valor)) ? self::ESTADOS[$valor['estado']] : null;
            if ($estado !== null) {
                $columnas[$columnaOpcion] = $estado;
            }
            if ($columnaTexto === null) {
                continue;
            }
            if ($estado === self::NO || $estado === self::SIN_CARGAR) {
                // RF-3: la casilla en No o sin cargar no conserva detalle, venga o no.
                $columnas[$columnaTexto] = '';
                continue;
            }
            $claveTexto = $columnaOpcion === null ? 'texto' : 'detalle';
            if (!array_key_exists($claveTexto, $valor)) {
                continue;
            }
            if (self::entra($valor[$claveTexto], $columnaTexto, $topes)) {
                $columnas[$columnaTexto] = $valor[$claveTexto];
            } else {
                $noGuardados[] = $columnaOpcion === null ? "$parte.$campo" : "$parte.$campo.detalle";
            }
        }

        foreach ($bloque as $clave => $valor) {
            if ($clave === 'campos' || in_array($clave, self::CLAVES_DE_CONTROL[$parte], true)) {
                continue;
            }
            if (!isset(self::TEXTOS_SUELTOS[$parte][$clave]) || !is_array($valor) || !array_key_exists('texto', $valor)) {
                $noGuardados[] = "$parte.$clave";
                continue;
            }
            $columna = self::TEXTOS_SUELTOS[$parte][$clave];
            if (self::entra($valor['texto'], $columna, $topes)) {
                $columnas[$columna] = $valor['texto'];
            } else {
                $noGuardados[] = "$parte.$clave";
            }
        }

        return ['columnas' => $columnas, 'no_guardados' => $noGuardados];
    }

    /** El tope se cuenta en caracteres Unicode, igual que la app. */
    private static function entra($texto, $columna, array $topes)
    {
        $tope = isset($topes[$columna]) ? (int) $topes[$columna] : self::TOPE_POR_DEFECTO;
        return mb_strlen($texto, 'UTF-8') <= $tope;
    }

    /**
     * Las columnas del formulario de una ficha de partida: la vigente que se copia (RF-10) o, sin ella, todo sin
     * cargar y vacío (RF-15, y el ítem nuevo de personales, RF-29). Solo columnas del formulario: ni id, ni consulta,
     * ni paciente, ni activo, ni el número del ítem.
     *
     * @param string            $parte
     * @param array|object|null $fila fila de la base (objeto de `DB::table` o arreglo)
     * @return array columna => valor
     */
    public static function filaDePartida($parte, $fila)
    {
        $fila = $fila === null ? null : (array) $fila;
        $out = [];
        foreach (self::columnas($parte) as $columna => $esOpcion) {
            $valor = $fila !== null && array_key_exists($columna, $fila) ? $fila[$columna] : null;
            if ($esOpcion) {
                $n = $valor === null ? self::SIN_CARGAR : (int) $valor;
                $out[$columna] = in_array($n, [self::SI, self::NO, self::SIN_CARGAR], true) ? $n : self::SIN_CARGAR;
            } else {
                $out[$columna] = $valor === null ? '' : (string) $valor;
            }
        }
        return $out;
    }

    /** Lo tocado encima de la partida: lo no tocado queda como estaba (RF-14). */
    public static function aplicar(array $partida, array $columnas)
    {
        return array_merge($partida, $columnas);
    }

    /**
     * Qué hacer con la ficha de familiares de la consulta al recibir cambios.
     *
     * @param bool $tienePropia     la consulta ya tiene ficha (`activo IN (1,2)`)
     * @param bool $propiaEsVigente esa ficha es la vigente del paciente (`activo = 1`, mayor id)
     * @param bool $hayVigente      el paciente tiene alguna ficha vigente
     */
    public static function modoFamiliares($tienePropia, $propiaEsVigente, $hayVigente)
    {
        if ($tienePropia) {
            return $propiaEsVigente ? self::FICHA_ACTUALIZAR_PROPIA : self::FICHA_PROPIA_NO_VIGENTE;
        }
        return $hayVigente ? self::FICHA_COPIAR_VIGENTE : self::FICHA_NUEVA;
    }

    /**
     * Tope en caracteres de una columna, con los datos de `information_schema.COLUMNS`. En `varchar`/`char` el largo ya
     * es en caracteres; en los `*text` es en bytes y con utf8mb4 un carácter ocupa hasta 4. Null si no es de texto.
     *
     * @param string   $tipo     DATA_TYPE
     * @param int|null $maximo   CHARACTER_MAXIMUM_LENGTH
     * @param int|null $octetos  CHARACTER_OCTET_LENGTH
     * @return int|null
     */
    public static function topeEnCaracteres($tipo, $maximo, $octetos)
    {
        $tipo = strtolower((string) $tipo);
        if (in_array($tipo, ['varchar', 'char'], true)) {
            return $maximo === null ? null : (int) $maximo;
        }
        if (in_array($tipo, ['tinytext', 'text', 'mediumtext', 'longtext'], true)) {
            return $octetos === null ? null : intdiv((int) $octetos, 4);
        }
        return null;
    }

    /**
     * Clave con la que la lectura informa el tope de una columna de texto (`personales.enfermedad_actual`,
     * `personales.alergias.detalle`, `familiares.nota`). Null si la columna no es de texto de esa parte.
     */
    public static function claveDeTope($parte, $columna)
    {
        foreach (self::CAMPOS[$parte] as $campo => $mapa) {
            if ($mapa[1] === $columna) {
                return $mapa[0] === null ? "$parte.$campo" : "$parte.$campo.detalle";
            }
        }
        foreach (self::TEXTOS_SUELTOS[$parte] as $clave => $col) {
            if ($col === $columna) {
                return "$parte.$clave";
            }
        }
        return null;
    }

    // ------------------------------------------------------------------
    // Lectura: bloque `antecedentes` de `GET consultas/{id}` (§1.3 del plan; RF-8, RF-17, RF-21, RF-22)
    // ------------------------------------------------------------------

    /** Columnas de texto de una internación que informan tope. */
    const TEXTOS_INTERNACION = ['motivo', 'lugar', 'duracion', 'indicacion_alta'];

    /** Estado de la app para el valor de una columna de opción; lo que no sea 0, 1 o 2 se lee «sin cargar». */
    const ESTADO_DE_VALOR = [self::SI => 'si', self::NO => 'no', self::SIN_CARGAR => 'sin_cargar'];

    /**
     * Los ítems que se leen, en orden: el mismo conjunto que la web (ítem `activo = 1` con su consulta `activo = 1`)
     * más el ítem `activo = 1` de la consulta pedida, aunque esté abierta (`cargarAntPersonalesAntSig`). Orden por
     * número y, a igual número (en 0 o repetidos), por id, que es el orden en que la web los creó.
     *
     * @param array      $items filas con `id`, `numero`, `consulta_id`, `consulta_activo` y `activo` (más lo que traigan)
     * @param int|string $consultaId la consulta pedida
     * @return array las filas como arreglos, con `id` y `numero` enteros y `de_esta_consulta`
     */
    public static function itemsALeer(array $items, $consultaId)
    {
        $out = [];
        foreach ($items as $item) {
            $item = (array) $item;
            if ((int) $item['activo'] !== 1) {
                continue;
            }
            $deEsta = (int) $item['consulta_id'] === (int) $consultaId;
            if (!$deEsta && (int) $item['consulta_activo'] !== 1) {
                continue;
            }
            $item['id'] = (int) $item['id'];
            $item['numero'] = (int) $item['numero'];
            $item['de_esta_consulta'] = $deEsta;
            $out[] = $item;
        }
        usort($out, function ($a, $b) {
            return $a['numero'] !== $b['numero'] ? $a['numero'] - $b['numero'] : $a['id'] - $b['id'];
        });
        return $out;
    }

    /**
     * Los campos de una fila en el formato de la escritura (§1.1): cada casilla con `estado` y `detalle`, la casilla de
     * internaciones solo con `estado`, la enfermedad actual con `texto`. Todos los campos, también los «sin cargar»:
     * la app muestra cada ítem exactamente como está (RF-22). La nota de familiares va aparte.
     *
     * @param string       $parte
     * @param array|object $fila
     */
    public static function camposDeFila($parte, $fila)
    {
        $fila = (array) $fila;
        $out = [];
        foreach (self::CAMPOS[$parte] as $campo => $mapa) {
            list($opcion, $texto) = $mapa;
            if ($opcion === null) {
                $out[$campo] = ['texto' => (string) $fila[$texto]];
                continue;
            }
            $valor = (int) $fila[$opcion];
            $out[$campo] = ['estado' => isset(self::ESTADO_DE_VALOR[$valor]) ? self::ESTADO_DE_VALOR[$valor] : 'sin_cargar'];
            if ($texto !== null) {
                $out[$campo]['detalle'] = (string) $fila[$texto];
            }
        }
        return $out;
    }

    /**
     * Los topes que informa la lectura, con las claves de la app (`personales.alergias.detalle`, `familiares.nota`,
     * `internacion.motivo`). Una columna de texto sin tope leído usa [TOPE_POR_DEFECTO].
     *
     * @param array $topesPorTabla tabla => [columna => tope] (lo de [ColumnasLegacy::topes])
     */
    public static function topesDeLectura(array $topesPorTabla)
    {
        $tablas = ['personales' => 'antecedentes_personales', 'familiares' => 'antecedentes_familiares'];
        $out = [];
        foreach ($tablas as $parte => $tabla) {
            $topes = isset($topesPorTabla[$tabla]) ? $topesPorTabla[$tabla] : [];
            foreach (self::columnas($parte) as $columna => $esOpcion) {
                if (!$esOpcion) {
                    $out[self::claveDeTope($parte, $columna)] = self::topeDe($topes, $columna);
                }
            }
        }
        $topes = isset($topesPorTabla['internaciones']) ? $topesPorTabla['internaciones'] : [];
        foreach (self::TEXTOS_INTERNACION as $columna) {
            $out['internacion.' . $columna] = self::topeDe($topes, $columna);
        }
        return $out;
    }

    private static function topeDe(array $topes, $columna)
    {
        return isset($topes[$columna]) ? (int) $topes[$columna] : self::TOPE_POR_DEFECTO;
    }

    // ------------------------------------------------------------------
    // Formato viejo: `secciones.antecedentes_*` con "<tilde>|<detalle>" (la app instalada; A1, RF-5, RF-6)
    // ------------------------------------------------------------------

    /**
     * Columnas que escribe el formato viejo, con el significado de siempre: la tilde "1" es Sí, "0" es No y cualquier
     * otra cosa «sin cargar»; el detalle se escribe solo si viene con texto (un "1|" no borra el detalle, y un "0|texto"
     * guarda el No y el texto, como hoy). La enfermedad actual y la nota de familiares (nueva, A1) se escriben solo si
     * no están vacías: vaciarlas se puede solo con el formato nuevo. Lo que el formato viejo no conocía (la nota de
     * personales, la casilla de internaciones, claves nuevas) se ignora, como hoy.
     *
     * @param string $parte  'personales' | 'familiares'
     * @param array  $campos campo => "<tilde>|<detalle>"
     * @return array columna => valor
     */
    public static function convertirFormatoViejo($parte, array $campos)
    {
        $out = [];
        foreach ($campos as $campo => $valor) {
            if (!is_string($valor) || $campo === 'internaciones') {
                continue;
            }
            $partes = explode('|', $valor, 2);
            $detalle = isset($partes[1]) ? $partes[1] : '';
            if (isset(self::TEXTOS_SUELTOS[$parte][$campo])) {
                if ($detalle !== '') {
                    $out[self::TEXTOS_SUELTOS[$parte][$campo]] = $detalle;
                }
                continue;
            }
            if (!isset(self::CAMPOS[$parte][$campo])) {
                continue;
            }
            list($opcion, $texto) = self::CAMPOS[$parte][$campo];
            if ($opcion === null) {
                if ($detalle !== '') {
                    $out[$texto] = $detalle;
                }
                continue;
            }
            $out[$opcion] = $partes[0] === '1' ? self::SI : ($partes[0] === '0' ? self::NO : self::SIN_CARGAR);
            if ($texto !== null && $detalle !== '') {
                $out[$texto] = $detalle;
            }
        }
        return $out;
    }

    /**
     * Saca de las columnas los textos que no entran en su columna y los informa con la clave de la app. Lo usa el
     * formato viejo, que no pasa por [traducir]: producción no tiene modo estricto y recortaría sin avisar.
     *
     * @return array ['columnas' => [...], 'no_guardados' => [...]]
     */
    public static function filtrarPorTope($parte, array $columnas, array $topes)
    {
        $noGuardados = [];
        foreach ($columnas as $columna => $valor) {
            $clave = self::claveDeTope($parte, $columna);
            if ($clave !== null && is_string($valor) && mb_strlen($valor, 'UTF-8') > self::topeDe($topes, $columna)) {
                unset($columnas[$columna]);
                $noGuardados[] = $clave;
            }
        }
        return ['columnas' => $columnas, 'no_guardados' => $noGuardados];
    }

    // ------------------------------------------------------------------
    // Internaciones (RF-36, RF-37; `guardarInternaciones` de la web)
    // ------------------------------------------------------------------

    /**
     * Los campos de texto de una internación que no entran en su columna (sin tope informado, [TOPE_POR_DEFECTO]). Una
     * internación con alguno así no se escribe: producción no tiene modo estricto y lo recortaría sin avisar.
     *
     * @param array $campos campo de la app => texto (los campos de la app se llaman como las columnas)
     * @param array $topes  columna => tope en caracteres
     * @return array los campos que no entran
     */
    public static function textosQueNoEntran(array $campos, array $topes)
    {
        $out = [];
        foreach (self::TEXTOS_INTERNACION as $columna) {
            if (isset($campos[$columna]) && mb_strlen((string) $campos[$columna], 'UTF-8') > self::topeDe($topes, $columna)) {
                $out[] = $columna;
            }
        }
        return $out;
    }

    /** Número de una internación nueva dentro de su ítem: las activas del ítem más 1, como la web. */
    public static function numeroDeInternacion(array $internacionesDelItem)
    {
        $activas = 0;
        foreach ($internacionesDelItem as $i) {
            if ((int) ((array) $i)['activo'] === 1) {
                $activas++;
            }
        }
        return $activas + 1;
    }

    /**
     * Si una internación puede colgarse del ítem que manda la app: tiene que existir, estar activo (1 o 2) y ser de
     * esa consulta y ese paciente. Nunca de un ítem de otra consulta.
     *
     * @param array|object|null $item fila de `antecedentes_personales`
     */
    public static function itemSirveParaInternacion($item, $consultaId, $pacienteId)
    {
        if ($item === null) {
            return false;
        }
        $item = (array) $item;
        return (int) $item['consulta_id'] === (int) $consultaId
            && (int) $item['paciente_id'] === (int) $pacienteId
            && in_array((int) $item['activo'], [1, 2], true);
    }

    // ------------------------------------------------------------------
    // Numeración de los ítems de personales (D10, D6, D16; RF-29, RF-38)
    //
    // Un ítem es la fila que se lee de la base (arreglo u objeto) con `id`, `numero`, `activo`, `consulta_activo`
    // (estado de su consulta: 0 borrada, 1 cerrada, 2 abierta), `internaciones` e `internaciones_activas`.
    // ------------------------------------------------------------------

    /** Lo que cuenta el «Nuevo» de la web (`antPersonalesNuevo`): ítems `activo = 1` con su consulta `activo = 1`. */
    public static function cantidadQueCuentaLaWeb(array $items)
    {
        return count(self::itemsQueCuentaLaWeb($items));
    }

    /**
     * Número de un ítem nuevo: exactamente el del «Nuevo» de la web, la cuenta más 1 (D10). No mira los números que ya
     * hay: si queda repetido, lo corrige el script.
     *
     * @param int|string|null $excluirId el ítem que se está numerando, si ya existe (un ítem en 0 de una consulta
     *                                   cerrada entra en la cuenta de la web y no puede contarse a sí mismo)
     */
    public static function numeroNuevo(array $items, $excluirId = null)
    {
        if ($excluirId !== null) {
            $items = array_filter($items, function ($item) use ($excluirId) {
                return (int) ((array) $item)['id'] !== (int) $excluirId;
            });
        }
        return self::cantidadQueCuentaLaWeb($items) + 1;
    }

    /**
     * Plan del script de numeración para un paciente (D6, D16). Sobre el mismo conjunto que cuenta la web (N ítems):
     * si los números no son exactamente 1..N, se repara. Conservan su número los que tienen uno de 1..N que nadie más
     * de menor id tiene; los demás (0, negativos, mayores que N, repetidos) reciben los libres de menor a mayor, en el
     * orden en que se crearon (id). Solo en un paciente que se repara, además, se marca `internaciones = 1` en los ítems
     * con internaciones activas que no lo tienen.
     *
     * @return array ['tocar' => bool, 'numeros' => [id => ['antes' => n, 'despues' => n]],
     *                'internaciones' => [id => ['antes' => n, 'despues' => 1]]]
     */
    public static function planRenumeracion(array $items)
    {
        $items = self::itemsQueCuentaLaWeb($items);
        usort($items, function ($a, $b) {
            return $a['id'] - $b['id'];
        });
        $n = count($items);
        $usados = [];
        $sinNumero = [];
        foreach ($items as $item) {
            $numero = $item['numero'];
            if ($numero >= 1 && $numero <= $n && !isset($usados[$numero])) {
                $usados[$numero] = true;
            } else {
                $sinNumero[] = $item;
            }
        }
        $plan = ['tocar' => count($sinNumero) > 0, 'numeros' => [], 'internaciones' => []];
        if (!$plan['tocar']) {
            return $plan;
        }
        $libres = [];
        for ($i = 1; $i <= $n; $i++) {
            if (!isset($usados[$i])) {
                $libres[] = $i;
            }
        }
        foreach ($sinNumero as $k => $item) {
            $plan['numeros'][$item['id']] = ['antes' => $item['numero'], 'despues' => $libres[$k]];
        }
        foreach ($items as $item) {
            if ($item['internaciones_activas'] > 0 && $item['internaciones'] !== self::SI) {
                $plan['internaciones'][$item['id']] = ['antes' => $item['internaciones'], 'despues' => self::SI];
            }
        }
        return $plan;
    }

    /**
     * Sentencias que deshacen un plan de numeración, para imprimir antes de aplicarlo. Cada una vuelve el valor solo
     * si nadie lo cambió después (`AND numero = <nuevo>`). Funcionan igual en MySQL 5.7 y MariaDB.
     */
    public static function reversionRenumeracion(array $plan)
    {
        $out = [];
        foreach ($plan['numeros'] as $id => $c) {
            $out[] = sprintf('UPDATE antecedentes_personales SET numero = %d WHERE id = %d AND numero = %d;', $c['antes'], $id, $c['despues']);
        }
        foreach ($plan['internaciones'] as $id => $c) {
            $out[] = sprintf('UPDATE antecedentes_personales SET internaciones = %d WHERE id = %d AND internaciones = %d;', $c['antes'], $id, $c['despues']);
        }
        return $out;
    }

    /** Los ítems del conjunto que cuenta la web, normalizados a arreglos con enteros. */
    private static function itemsQueCuentaLaWeb(array $items)
    {
        $out = [];
        foreach ($items as $item) {
            $item = (array) $item;
            if ((int) $item['activo'] !== 1 || (int) $item['consulta_activo'] !== 1) {
                continue;
            }
            $out[] = [
                'id' => (int) $item['id'],
                'numero' => (int) $item['numero'],
                'internaciones' => isset($item['internaciones']) ? (int) $item['internaciones'] : self::SIN_CARGAR,
                'internaciones_activas' => isset($item['internaciones_activas']) ? (int) $item['internaciones_activas'] : 0,
            ];
        }
        return $out;
    }

    // ------------------------------------------------------------------
    // Fichas de familiares parciales (D9, RF-16)
    // ------------------------------------------------------------------

    /**
     * Si una ficha es parcial: alguna casilla «sin cargar» (la web nunca deja una) y creada antes del día `$hasta`
     * (AAAA-MM-DD, el del despliegue). Una nota vacía sola no alcanza: la web pudo haberla borrado a propósito. Sin
     * fecha de alta no se puede saber y no se toca.
     *
     * @param array|object $ficha
     * @param string       $hasta AAAA-MM-DD
     */
    public static function esFichaParcial($ficha, $hasta)
    {
        self::validarFecha($hasta);
        $ficha = (array) $ficha;
        if (!isset($ficha['created_at']) || $ficha['created_at'] === '') {
            return false;
        }
        // 'AAAA-MM-DD hh:mm:ss' < 'AAAA-MM-DD' solo si es de un día anterior.
        if (strcmp(substr((string) $ficha['created_at'], 0, 10), $hasta) >= 0) {
            return false;
        }
        foreach (self::CAMPOS['familiares'] as $mapa) {
            if ((int) $ficha[$mapa[0]] === self::SIN_CARGAR) {
                return true;
            }
        }
        return false;
    }

    /**
     * Qué se completa de una ficha parcial desde la anterior, sin pisar nunca un dato: cada casilla «sin cargar» toma la
     * opción de la anterior (si la anterior la tiene) y su detalle si el de la parcial está vacío; la nota, si está vacía
     * (o solo con espacios) y la anterior tiene. Lo demás no se toca.
     *
     * @return array columna => ['antes' => valor, 'despues' => valor]
     */
    public static function completarDesdeAnterior($parcial, $anterior)
    {
        $parcial = (array) $parcial;
        $anterior = (array) $anterior;
        $cambios = [];
        foreach (self::CAMPOS['familiares'] as $mapa) {
            list($opcion, $detalle) = $mapa;
            $deLaAnterior = (int) $anterior[$opcion];
            if ((int) $parcial[$opcion] !== self::SIN_CARGAR || !in_array($deLaAnterior, [self::SI, self::NO], true)) {
                continue;
            }
            $cambios[$opcion] = ['antes' => self::SIN_CARGAR, 'despues' => $deLaAnterior];
            if ((string) $parcial[$detalle] === '' && (string) $anterior[$detalle] !== '') {
                $cambios[$detalle] = ['antes' => '', 'despues' => (string) $anterior[$detalle]];
            }
        }
        if (trim((string) $parcial['nota']) === '' && trim((string) $anterior['nota']) !== '') {
            $cambios['nota'] = ['antes' => (string) $parcial['nota'], 'despues' => (string) $anterior['nota']];
        }
        return $cambios;
    }

    /**
     * Plan del script para las fichas de un paciente. Recorre las fichas `activo = 1` por id; cada parcial se completa
     * desde la activa anterior **ya completada** en el plan, así dos parciales seguidas no se quedan con huecos. Las
     * fichas sin nada para completar no entran.
     *
     * @return array id de la parcial => ['desde' => id de la anterior, 'cambios' => [columna => ['antes', 'despues']]]
     */
    public static function planFamiliaresParciales(array $fichas, $hasta)
    {
        self::validarFecha($hasta);
        $activas = [];
        foreach ($fichas as $f) {
            $f = (array) $f;
            if ((int) $f['activo'] === 1) {
                $activas[] = $f;
            }
        }
        usort($activas, function ($a, $b) {
            return (int) $a['id'] - (int) $b['id'];
        });
        $plan = [];
        $anterior = null;
        foreach ($activas as $ficha) {
            if ($anterior !== null && self::esFichaParcial($ficha, $hasta)) {
                $cambios = self::completarDesdeAnterior($ficha, $anterior);
                if (count($cambios) > 0) {
                    $plan[(int) $ficha['id']] = ['desde' => (int) $anterior['id'], 'cambios' => $cambios];
                    foreach ($cambios as $columna => $c) {
                        $ficha[$columna] = $c['despues'];
                    }
                }
            }
            $anterior = $ficha;
        }
        return $plan;
    }

    /** Sentencias que deshacen un plan de fichas parciales: cada columna vuelve a lo que tenía. */
    public static function reversionFamiliaresParciales(array $plan)
    {
        $out = [];
        foreach ($plan as $id => $p) {
            $sets = [];
            foreach ($p['cambios'] as $columna => $c) {
                $sets[] = $columna . ' = ' . self::literalSql($c['antes']);
            }
            $out[] = 'UPDATE antecedentes_familiares SET ' . implode(', ', $sets) . sprintf(' WHERE id = %d;', $id);
        }
        return $out;
    }

    /**
     * Literal SQL de un valor, en una sola línea, válido igual en MySQL 5.7 y MariaDB con el `sql_mode` de los dos
     * servidores (ninguno tiene `NO_BACKSLASH_ESCAPES`). Solo para las sentencias de reversión que se imprimen; lo que
     * escribe el script va con parámetros.
     */
    public static function literalSql($valor)
    {
        if (is_int($valor)) {
            return (string) $valor;
        }
        return "'" . strtr((string) $valor, ["\\" => "\\\\", "'" => "\\'", "\n" => "\\n", "\r" => "\\r", "\0" => "\\0"]) . "'";
    }

    private static function validarFecha($hasta)
    {
        if (!is_string($hasta) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $hasta)) {
            throw new \InvalidArgumentException('La fecha tiene que ser AAAA-MM-DD.');
        }
    }

    /** Columnas del formulario de una parte: columna => es de opción. */
    private static function columnas($parte)
    {
        $out = [];
        foreach (self::CAMPOS[$parte] as $mapa) {
            if ($mapa[0] !== null) {
                $out[$mapa[0]] = true;
            }
            if ($mapa[1] !== null) {
                $out[$mapa[1]] = false;
            }
        }
        foreach (self::TEXTOS_SUELTOS[$parte] as $columna) {
            $out[$columna] = false;
        }
        return $out;
    }
}
