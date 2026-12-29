<?php

namespace App\Services\Salud360;

use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Las listas de la historia clínica: exámenes complementarios, interconsultas, screenings e
 * internaciones. Son varias filas por sección, a diferencia de las secciones y los formularios.
 *
 * En la app son filas de `registro_clinico`, con id propio y campos libres. Acá cada una tiene su
 * tabla, con columnas fijas y dos números que la web usa para navegar entre ellas:
 *
 * - **`numero`** es la posición dentro del paciente, la que mueven los botones "anterior" y
 *   "siguiente". Se asigna al crear y no se cambia más.
 * - **`numero_consulta`** es la posición dentro de la consulta, y solo lo llevan las dos tablas que
 *   distinguen "de esta consulta" de "de consultas anteriores".
 *
 * Esa distinción es el otro dato a no perder de vista: exámenes complementarios e interconsultas
 * **nacen con `activo = 2`** ("cargado en la consulta que está abierta") y pasan a `1` recién cuando
 * se cierra la consulta, igual que hace `establecerActivo` de la web. Screenings e internaciones no
 * tienen esa vuelta: nacen en 1.
 *
 * Compatible con PHP 7.1 / Laravel 5.8.
 */
class RegistrosService
{
    /** Fecha con la que la web marca "sin fecha" en estas tablas. */
    const SIN_FECHA = '1900-01-01';

    /** @var AntecedentesService el ítem de personales del que cuelgan las internaciones (spec 011) */
    private $antecedentes;

    public function __construct(AntecedentesService $antecedentes)
    {
        $this->antecedentes = $antecedentes;
    }

    /**
     * Tipo de registro en la app => cómo se guarda en pediatría.
     *
     *   tabla         la de pediatría;
     *   lectura       'consulta' si la lista es la de esta consulta, 'paciente' si es la del paciente
     *                 entera, 'acumulativa' si es toda la historia del paciente más lo que se cargó en
     *                 la consulta abierta (así las modela la app y así las lista la web);
     *   con_consulta  si la tabla lleva `consulta_id` (screenings no);
     *   por_confirmar si nace en `activo = 2` y se confirma al cerrar la consulta;
     *   fecha         columna de fecha, o null si la tabla no tiene;
     *   campos        campo de la app => columna;
     *   numero_consulta  si la tabla lleva esa segunda numeración;
     *   respuesta     campo cuya carga anota en `consulta_respuesta` la consulta donde se respondió;
     *   cuelga_de     sección de cuya fila depende por clave foránea (las internaciones).
     */
    const TIPOS = [
        'examen_complementario' => [
            'tabla' => 'examenes_complementarios',
            'lectura' => 'acumulativa',
            'con_consulta' => true,
            'por_confirmar' => true,
            'fecha' => 'fechaSolicitud',
            'numero_consulta' => true,
            'campos' => ['solicito' => 'solicito', 'respuesta' => 'respuesta'],
            'respuesta' => 'respuesta',
        ],
        'interconsulta' => [
            'tabla' => 'interconsultas',
            'lectura' => 'acumulativa',
            'con_consulta' => true,
            'por_confirmar' => true,
            'fecha' => 'fechaSolicitud',
            'numero_consulta' => true,
            'campos' => ['especialista' => 'especialista', 'solicito' => 'solicito', 'respuesta' => 'respuesta'],
            'respuesta' => 'respuesta',
        ],
        'screening' => [
            'tabla' => 'screenings',
            'lectura' => 'paciente',
            'con_consulta' => false,
            'por_confirmar' => false,
            'fecha' => 'fechaSolicitud',
            'campos' => ['evaluacion' => 'evaluacion', 'respuesta' => 'respuesta'],
        ],
        'internacion' => [
            'tabla' => 'internaciones',
            'lectura' => 'paciente',
            'con_consulta' => true,
            'por_confirmar' => false,
            'fecha' => null,
            'campos' => [
                'motivo' => 'motivo', 'lugar' => 'lugar', 'duracion' => 'duracion',
                'indicacion_alta' => 'indicacion_alta',
            ],
            // En pediatría la internación cuelga por clave foránea del ítem de antecedentes personales de la
            // consulta, que es desde donde se la carga en la web, y se numera dentro de ese ítem (spec 011).
            'cuelga_de' => ['seccion' => 'antecedentes_personales', 'columna' => 'antecedentes_personales_id'],
        ],
    ];

    /** Todas las listas que la app puede mostrar en esta consulta. */
    public function leer($consultaId, $pacienteId, $conItem = false)
    {
        $out = [];
        foreach (self::TIPOS as $tipo => $def) {
            $q = DB::table($def['tabla'])->where('paciente_id', $pacienteId)->whereIn('activo', [1, 2]);
            if ($def['lectura'] === 'consulta') {
                $q->where('consulta_id', $consultaId);
            } elseif ($def['lectura'] === 'acumulativa') {
                // Como la web: toda la historia del paciente (`activo = 1`) más lo que se cargó en la
                // consulta abierta, que todavía está en 2. El estudio se pide en una consulta y el
                // resultado llega semanas después, en otra, así que el médico tiene que verlo igual.
                $q->where(function ($w) use ($consultaId) {
                    $w->where('activo', 1)->orWhere('consulta_id', (int) $consultaId);
                });
            }
            foreach ($q->orderBy('numero')->get() as $fila) {
                $campos = [];
                foreach ($def['campos'] as $campo => $columna) {
                    $campos[$campo] = (string) $fila->$columna;
                }
                $item = ['id' => (string) $fila->id, 'tipo' => $tipo, 'campos' => $campos];
                // De qué consulta es cada uno: la app lo necesita para no re-etiquetar como propio de
                // la consulta abierta un registro que se pidió en otra.
                if ($def['con_consulta']) {
                    $item['consulta_id'] = (string) $fila->consulta_id;
                }
                if (isset($def['respuesta'])) {
                    $item['consulta_respuesta'] = (string) $fila->consulta_respuesta;
                }
                // Spec 011 (RF-35): con el servidor actualizado, cada internación dice de qué ítem de personales cuelga.
                if ($conItem && isset($def['cuelga_de'])) {
                    $item['item_id'] = (string) $fila->{$def['cuelga_de']['columna']};
                }
                if ($def['fecha'] !== null) {
                    $fecha = (string) $fila->{$def['fecha']};
                    $item['fecha'] = ($fecha === '' || $fecha === self::SIN_FECHA) ? null : substr($fecha, 0, 10);
                }
                $out[] = $item;
            }
        }
        return $out;
    }

    /**
     * Guarda las filas que manda la app. Cada una trae su `ref` (el id que tiene en el dispositivo) y,
     * si ya se había enviado, su `id` de pediatría. Devuelve `ref => id` para que la app anote el
     * vínculo y la próxima vez modifique en lugar de duplicar.
     *
     * Una fila con `borrado` se da de baja lógica, como en la web.
     */
    public function guardar($consultaId, $pacienteId, array $registros)
    {
        $ids = [];
        $desconocidos = [];
        $noGuardados = [];
        foreach ($registros as $r) {
            if (!is_array($r) || !isset($r['tipo']) || !isset($r['ref'])) {
                continue;
            }
            if (!isset(self::TIPOS[$r['tipo']])) {
                $desconocidos[] = (string) $r['tipo'];
                continue;
            }
            $id = $this->guardarUno(self::TIPOS[$r['tipo']], $consultaId, $pacienteId, $r);
            if ($id === self::OCUPADO) {
                return ['ocupado' => true];
            }
            if ($id === self::RECHAZADA) {
                $noGuardados[] = (string) $r['ref'];
            } elseif ($id !== null) {
                $ids[(string) $r['ref']] = (string) $id;
            }
        }
        $out = ['ids' => $ids, 'desconocidos' => array_values(array_unique($desconocidos))];
        // Spec 011: las internaciones con un `item_id` que no es de esta consulta; solo si hay alguna.
        if (count($noGuardados) > 0) {
            $out['no_guardados'] = $noGuardados;
        }
        return $out;
    }

    /** Resultados especiales de [guardarUno]. */
    const OCUPADO = 'ocupado';
    const RECHAZADA = 'rechazada';

    private function guardarUno(array $def, $consultaId, $pacienteId, array $r)
    {
        $ahora = Carbon::now();
        $remotoId = isset($r['id']) ? (int) $r['id'] : 0;
        $fila = $remotoId > 0
            ? DB::table($def['tabla'])->where('id', $remotoId)->where('paciente_id', $pacienteId)->first()
            : null;

        if (!empty($r['borrado'])) {
            if ($fila !== null) {
                DB::table($def['tabla'])->where('id', $fila->id)->update(['activo' => 0, 'updated_at' => $ahora]);
            }
            return $fila === null ? null : $fila->id;
        }

        $campos = isset($r['campos']) && is_array($r['campos']) ? $r['campos'] : [];
        // Spec 011 (§1.8): un texto de internación que no entra en su columna no se escribe ni se recorta; la fila entera
        // queda sin guardar y se informa.
        if (isset($def['cuelga_de']) && count(AntecedentesReglas::textosQueNoEntran($campos, ColumnasLegacy::topes($def['tabla']))) > 0) {
            return self::RECHAZADA;
        }
        $valores = ['updated_at' => $ahora];
        foreach ($def['campos'] as $campo => $columna) {
            if (array_key_exists($campo, $campos)) {
                $valores[$columna] = (string) $campos[$campo];
            }
        }
        if ($def['fecha'] !== null && array_key_exists('fecha', $r)) {
            $valores[$def['fecha']] = $r['fecha'] === null || $r['fecha'] === '' ? self::SIN_FECHA : $r['fecha'];
        }
        // La web anota en qué consulta se cargó la respuesta, y deja 0 mientras no hay ninguna.
        if (isset($def['respuesta']) && array_key_exists($def['respuesta'], $campos)) {
            $valores['consulta_respuesta'] = trim((string) $campos[$def['respuesta']]) === '' ? 0 : (int) $consultaId;
        }

        if ($fila !== null) {
            DB::table($def['tabla'])->where('id', $fila->id)->update($valores);
            return $fila->id;
        }
        return $this->insertar($def, $consultaId, $pacienteId, $valores, $ahora, $r);
    }

    /**
     * El ítem de personales del que cuelga una internación nueva, ya marcado «Internaciones: Sí» y con número (como
     * `guardarInternaciones` de la web; RF-36, RF-37).
     *
     * - Con `item_id` (la app nueva): ese ítem, solo si es de esta consulta y este paciente; si no, RECHAZADA.
     * - Sin `item_id` (la app instalada): el ítem de esta consulta; si no tiene, se crea con número, nunca en 0.
     *
     * @return int|string el id del ítem, OCUPADO o RECHAZADA
     */
    private function itemDeInternacion($consultaId, $pacienteId, $itemId)
    {
        if ($itemId !== null && $itemId !== '') {
            $item = DB::table('antecedentes_personales')->where('id', (int) $itemId)->first();
            if (!AntecedentesReglas::itemSirveParaInternacion($item, $consultaId, $pacienteId)) {
                return self::RECHAZADA;
            }
            return $this->antecedentes->marcarInternaciones($item->id, $pacienteId) ? (int) $item->id : self::OCUPADO;
        }
        $r = $this->antecedentes->escribirColumnas($consultaId, $pacienteId, [
            'personales' => ['internaciones' => AntecedentesReglas::SI],
        ]);
        return $r === null ? self::OCUPADO : (int) $r['personales']['id'];
    }

    private function insertar(array $def, $consultaId, $pacienteId, array $valores, $ahora, array $r)
    {
        $omitir = array_merge(['numero'], $def['fecha'] === null ? [] : [$def['fecha']]);
        if (isset($def['cuelga_de'])) {
            $omitir[] = $def['cuelga_de']['columna'];
        }
        if (isset($def['respuesta'])) {
            $omitir[] = 'consulta_respuesta';
        }
        $valores = $valores + ColumnasLegacy::vacias($def['tabla'], [], $omitir);

        if (isset($def['cuelga_de'])) {
            $padre = $this->itemDeInternacion($consultaId, $pacienteId, isset($r['item_id']) ? $r['item_id'] : null);
            if ($padre === self::OCUPADO || $padre === self::RECHAZADA) {
                return $padre;
            }
            $valores[$def['cuelga_de']['columna']] = $padre;
            $valores['numero'] = AntecedentesReglas::numeroDeInternacion(
                DB::table($def['tabla'])->where($def['cuelga_de']['columna'], $padre)->get(['activo'])->all()
            );
        } else {
            $valores['numero'] = $this->proximoNumero($def['tabla'], $pacienteId);
        }
        $valores['paciente_id'] = (int) $pacienteId;
        $valores['activo'] = $def['por_confirmar'] ? SeccionesService::SIN_CARGAR : 1;
        $valores['created_at'] = $ahora;
        if ($def['con_consulta']) {
            $valores['consulta_id'] = (int) $consultaId;
        }
        if (!empty($def['numero_consulta'])) {
            $valores['numero_consulta'] = $this->proximoNumeroDeConsulta($def['tabla'], $consultaId);
        }
        if ($def['fecha'] !== null && !array_key_exists($def['fecha'], $valores)) {
            $valores[$def['fecha']] = self::SIN_FECHA;
        }
        if (isset($def['respuesta']) && !array_key_exists('consulta_respuesta', $valores)) {
            $valores['consulta_respuesta'] = 0;
        }
        return DB::table($def['tabla'])->insertGetId($valores);
    }

    /** Posición dentro del paciente: la que mueven "anterior" y "siguiente" en la web. */
    private function proximoNumero($tabla, $pacienteId)
    {
        $max = DB::table($tabla)->where('paciente_id', $pacienteId)->whereIn('activo', [1, 2])->max('numero');
        return ((int) $max) + 1;
    }

    private function proximoNumeroDeConsulta($tabla, $consultaId)
    {
        $max = DB::table($tabla)->where('consulta_id', $consultaId)->whereIn('activo', [1, 2])->max('numero_consulta');
        return ((int) $max) + 1;
    }

    /**
     * Al cerrar la consulta, lo que se cargó en ella deja de ser "de la consulta abierta" y pasa a la
     * historia del paciente. Es lo que hacen `setActivoExamenesComplementarios` y
     * `setActivoInterconsulta` de la web, y sin esto la web no los vuelve a mostrar nunca.
     */
    public function confirmarDeConsulta($consultaId)
    {
        foreach (self::TIPOS as $def) {
            if (!$def['por_confirmar']) {
                continue;
            }
            DB::table($def['tabla'])
                ->where('consulta_id', $consultaId)
                ->where('activo', SeccionesService::SIN_CARGAR)
                ->update(['activo' => 1, 'updated_at' => Carbon::now()]);
        }
    }
}
