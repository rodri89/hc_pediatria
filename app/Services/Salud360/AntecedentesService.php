<?php

namespace App\Services\Salud360;

use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Escritura de antecedentes de pediatría en el formato nuevo de la app (spec 011 de Salud 360, §1.1 y §1.2 del plan):
 * `PUT consultas/{id}/antecedentes`.
 *
 * - **Personales:** cada consulta tiene como máximo un ítem. Si ya lo tiene, se actualiza con lo recibido (y si estaba
 *   en 0 se le pone número); si no, se crea con el número del «Nuevo» de la web (la cuenta más 1) y lo no recibido
 *   «sin cargar».
 * - **Familiares:** sin ficha propia, se crea como copia de la vigente con lo recibido encima (o, sin vigente, con lo
 *   recibido y el resto «sin cargar»); con ficha propia vigente, solo lo recibido; con ficha propia no vigente, solo lo
 *   recibido ahí, sin tocar la vigente, y se informa `vigente: false`.
 *
 * Todo dentro de una transacción y con un bloqueo con nombre por paciente (`GET_LOCK`, igual en MySQL 5.7 y MariaDB),
 * para que dos envíos simultáneos no calculen el mismo número ni copien dos veces. Los textos pasan siempre por
 * [AntecedentesReglas::traducir]: lo que no entra no se escribe y va a `no_guardados` (producción no tiene modo
 * estricto y lo recortaría sin avisar). Nunca escribe `medico_infos`.
 *
 * Compatible con PHP 7.1 / Laravel 5.8.
 */
class AntecedentesService
{
    const TABLA_PERSONALES = 'antecedentes_personales';
    const TABLA_FAMILIARES = 'antecedentes_familiares';

    /** Segundos que se espera el bloqueo del paciente antes de rendirse. */
    const ESPERA_BLOQUEO = 10;

    /**
     * Guarda un cuerpo ya validado con [AntecedentesReglas::validar].
     *
     * @param object $consulta fila de `consultas` (propia del médico, no borrada; puede estar cerrada)
     * @return array|null la respuesta (`personales`, `familiares`, `no_guardados`), o null si no se obtuvo el bloqueo
     */
    public function guardar($consulta, array $cuerpo)
    {
        $consultaId = (int) $consulta->id;
        $pacienteId = (int) $consulta->paciente_id;
        $noGuardados = [];
        foreach (array_keys($cuerpo) as $clave) {
            if (!isset(AntecedentesReglas::CAMPOS[$clave])) {
                $noGuardados[] = (string) $clave;
            }
        }

        $traducidos = [];
        foreach (['personales' => self::TABLA_PERSONALES, 'familiares' => self::TABLA_FAMILIARES] as $parte => $tabla) {
            if (isset($cuerpo[$parte])) {
                $traducidos[$parte] = AntecedentesReglas::traducir($parte, $cuerpo[$parte], ColumnasLegacy::topes($tabla));
            }
        }

        $out = $this->conBloqueo($pacienteId, function () use ($traducidos, $consultaId, $pacienteId) {
            $out = [];
            if (isset($traducidos['personales'])) {
                $out['personales'] = $this->aplicarPersonales($consultaId, $pacienteId, $traducidos['personales']['columnas']);
            }
            if (isset($traducidos['familiares'])) {
                $out['familiares'] = $this->aplicarFamiliares($consultaId, $pacienteId, $traducidos['familiares']['columnas']);
            }
            return $out;
        });
        if ($out === null) {
            return null;
        }
        if (isset($out['personales'])) {
            $out['personales'] = ['ref' => (string) $cuerpo['personales']['ref']] + $out['personales'];
        }
        foreach ($traducidos as $r) {
            $noGuardados = array_merge($noGuardados, $r['no_guardados']);
        }
        return ['no_guardados' => $noGuardados] + $out;
    }

    /**
     * Escribe columnas ya traducidas en el ítem y la ficha de la consulta, con las mismas reglas que el formato nuevo
     * (bloqueo, número de la web, copia de la vigente), las dos partes bajo un mismo bloqueo. Lo usan el formato viejo y
     * las internaciones de la app instalada (§1.5 del plan).
     *
     * @param array $porParte 'personales' | 'familiares' => columnas
     * @return array|null parte => `['id', 'numero']` o `['id', 'vigente']`, o null si no se obtuvo el bloqueo
     */
    public function escribirColumnas($consultaId, $pacienteId, array $porParte)
    {
        return $this->conBloqueo((int) $pacienteId, function () use ($consultaId, $pacienteId, $porParte) {
            $out = [];
            foreach ($porParte as $parte => $columnas) {
                $out[$parte] = $parte === 'personales'
                    ? $this->aplicarPersonales((int) $consultaId, (int) $pacienteId, $columnas)
                    : $this->aplicarFamiliares((int) $consultaId, (int) $pacienteId, $columnas);
            }
            return $out;
        });
    }

    /**
     * Marca «Internaciones: Sí» en un ítem al colgarle una internación (como `guardarInternaciones` de la web) y, si
     * estaba en 0, le pone número. False si no se obtuvo el bloqueo.
     */
    public function marcarInternaciones($itemId, $pacienteId)
    {
        $r = $this->conBloqueo((int) $pacienteId, function () use ($itemId, $pacienteId) {
            $item = DB::table(self::TABLA_PERSONALES)->where('id', (int) $itemId)->first();
            $cambios = ['internaciones' => AntecedentesReglas::SI, 'activo' => 1, 'updated_at' => Carbon::now()];
            if ((int) $item->numero <= 0) {
                $cambios['numero'] = AntecedentesReglas::numeroNuevo($this->itemsDelPaciente((int) $pacienteId), $item->id);
            }
            DB::table(self::TABLA_PERSONALES)->where('id', $item->id)->update($cambios);
            return true;
        });
        return $r === true;
    }

    /**
     * Corre `$f` con el mismo bloqueo por paciente y en una transacción, como la escritura de la app. Lo usan los
     * comandos de reparación (T8) para no pisarse con un envío. Null si no se obtuvo el bloqueo (`$f` no corre); si no,
     * lo que devuelva `$f`.
     */
    public function enBloqueo($pacienteId, callable $f)
    {
        return $this->conBloqueo((int) $pacienteId, $f);
    }

    /** Corre `$f` dentro de una transacción con el bloqueo del paciente; null si no se obtuvo el bloqueo. */
    private function conBloqueo($pacienteId, callable $f)
    {
        if (!$this->bloquear($pacienteId)) {
            return null;
        }
        try {
            return DB::transaction($f);
        } finally {
            $this->desbloquear($pacienteId);
        }
    }

    // ------------------------------------------------------------------
    // Lectura (§1.3 del plan)
    // ------------------------------------------------------------------

    /**
     * El bloque `antecedentes` de `GET consultas/{id}`: los ítems de personales que muestra la web para esta consulta
     * (en su orden), la ficha vigente de familiares y la propia de la consulta, y los topes de cada texto.
     *
     * @param object $consulta fila de `consultas`
     * @param int    $version  la de `VersionAntecedentes`
     */
    public function leer($consulta, $version)
    {
        $consultaId = (int) $consulta->id;
        $pacienteId = (int) $consulta->paciente_id;

        $filas = DB::table(self::TABLA_PERSONALES . ' as a')
            ->join('consultas as c', 'c.id', '=', 'a.consulta_id')
            ->where('a.paciente_id', $pacienteId)
            ->select('a.*', 'c.activo as consulta_activo', 'c.created_at as consulta_fecha')
            ->get()
            ->all();
        $personales = [];
        foreach (AntecedentesReglas::itemsALeer($filas, $consultaId) as $item) {
            $personales[] = [
                'id' => (string) $item['id'],
                'numero' => $item['numero'],
                'consulta_id' => (string) $item['consulta_id'],
                // La fecha clínica de una consulta de pediatría es su `created_at`.
                'fecha' => $this->fechaCorta($item['consulta_fecha']),
                'de_esta_consulta' => $item['de_esta_consulta'],
                'campos' => AntecedentesReglas::camposDeFila('personales', $item),
            ];
        }

        $vigente = $this->fichaVigente($pacienteId);
        $propia = $this->filaDeConsulta(self::TABLA_FAMILIARES, $consultaId, $pacienteId);

        return [
            'version' => (int) $version,
            'personales' => $personales,
            'familiares' => ['vigente' => $this->ficha($vigente), 'propia' => $this->ficha($propia)],
            'topes' => AntecedentesReglas::topesDeLectura([
                self::TABLA_PERSONALES => ColumnasLegacy::topes(self::TABLA_PERSONALES),
                self::TABLA_FAMILIARES => ColumnasLegacy::topes(self::TABLA_FAMILIARES),
                'internaciones' => ColumnasLegacy::topes('internaciones'),
            ]),
        ];
    }

    private function ficha($fila)
    {
        if ($fila === null) {
            return null;
        }
        return [
            'id' => (string) $fila->id,
            'consulta_id' => (string) $fila->consulta_id,
            'campos' => AntecedentesReglas::camposDeFila('familiares', $fila),
            'nota' => ['texto' => (string) $fila->nota],
        ];
    }

    private function fechaCorta($valor)
    {
        $texto = (string) $valor;
        if ($texto === '' || substr($texto, 0, 4) === '1000' || substr($texto, 0, 10) === '0000-00-00') {
            return null;
        }
        return substr($texto, 0, 10);
    }

    // ------------------------------------------------------------------
    // Personales
    // ------------------------------------------------------------------

    /** Escribe en el ítem de la consulta (o lo crea con número); dentro del bloqueo. */
    private function aplicarPersonales($consultaId, $pacienteId, array $columnas)
    {
        $ahora = Carbon::now();
        $fila = $this->filaDeConsulta(self::TABLA_PERSONALES, $consultaId, $pacienteId);

        if ($fila !== null) {
            $cambios = $columnas;
            if ((int) $fila->numero <= 0) {
                // Un ítem que quedó en 0 (alta vieja de la app o de una internación) recibe número al escribirse.
                $cambios['numero'] = AntecedentesReglas::numeroNuevo($this->itemsDelPaciente($pacienteId), $fila->id);
            }
            if (count($cambios) > 0) {
                $cambios['activo'] = 1;
                $cambios['updated_at'] = $ahora;
                DB::table(self::TABLA_PERSONALES)->where('id', $fila->id)->update($cambios);
            }
            return [
                'id' => (string) $fila->id,
                'numero' => isset($cambios['numero']) ? $cambios['numero'] : (int) $fila->numero,
            ];
        }
        if (count($columnas) === 0) {
            // Nada que escribir y sin ítem: no se crea un ítem vacío (RF-33).
            return ['id' => null, 'numero' => null];
        }
        $numero = AntecedentesReglas::numeroNuevo($this->itemsDelPaciente($pacienteId));
        $valores = AntecedentesReglas::aplicar(AntecedentesReglas::filaDePartida('personales', null), $columnas);
        $id = $this->insertar(self::TABLA_PERSONALES, 'personales', $consultaId, $pacienteId, $valores + ['numero' => $numero]);
        return ['id' => (string) $id, 'numero' => $numero];
    }

    /** Los ítems del paciente con el estado de su consulta, para contar como la web. */
    private function itemsDelPaciente($pacienteId)
    {
        return DB::table(self::TABLA_PERSONALES . ' as a')
            ->join('consultas as c', 'c.id', '=', 'a.consulta_id')
            ->where('a.paciente_id', $pacienteId)
            ->select('a.id', 'a.numero', 'a.activo', 'c.activo as consulta_activo')
            ->get()
            ->all();
    }

    // ------------------------------------------------------------------
    // Familiares
    // ------------------------------------------------------------------

    /** Escribe en la ficha de familiares de la consulta según [AntecedentesReglas::modoFamiliares]; dentro del bloqueo. */
    private function aplicarFamiliares($consultaId, $pacienteId, array $columnas)
    {
        $propia = $this->filaDeConsulta(self::TABLA_FAMILIARES, $consultaId, $pacienteId);
        $vigente = $this->fichaVigente($pacienteId);
        $propiaEsVigente = $propia !== null && $vigente !== null && (int) $propia->id === (int) $vigente->id;
        $modo = AntecedentesReglas::modoFamiliares($propia !== null, $propiaEsVigente, $vigente !== null);

        $id = $propia === null ? null : (int) $propia->id;
        $esVigente = $modo !== AntecedentesReglas::FICHA_PROPIA_NO_VIGENTE;
        if (count($columnas) > 0) {
            switch ($modo) {
                case AntecedentesReglas::FICHA_ACTUALIZAR_PROPIA:
                case AntecedentesReglas::FICHA_PROPIA_NO_VIGENTE:
                    // Solo lo recibido; el `activo` no se toca, para que una ficha no vigente no pase a serlo.
                    DB::table(self::TABLA_FAMILIARES)->where('id', $propia->id)
                        ->update($columnas + ['updated_at' => Carbon::now()]);
                    break;
                case AntecedentesReglas::FICHA_COPIAR_VIGENTE:
                case AntecedentesReglas::FICHA_NUEVA:
                    $partida = AntecedentesReglas::filaDePartida('familiares', $modo === AntecedentesReglas::FICHA_COPIAR_VIGENTE ? $vigente : null);
                    $id = $this->insertar(self::TABLA_FAMILIARES, 'familiares', $consultaId, $pacienteId, AntecedentesReglas::aplicar($partida, $columnas));
                    break;
            }
        } elseif ($propia === null) {
            // Sin cambios y sin ficha propia: no se crea nada.
            $esVigente = false;
        }
        return ['id' => $id === null ? null : (string) $id, 'vigente' => $id !== null && $esVigente];
    }

    /** La ficha que muestra la web (`cargarAntecedentesFamiliares`): `activo = 1`, mayor id, sin mirar la consulta. */
    private function fichaVigente($pacienteId)
    {
        return DB::table(self::TABLA_FAMILIARES)
            ->where('paciente_id', $pacienteId)
            ->where('activo', 1)
            ->orderBy('id', 'desc')
            ->first();
    }

    // ------------------------------------------------------------------
    // Apoyo
    // ------------------------------------------------------------------

    /** La fila de esta consulta, como la busca la web (`activo IN (1,2)`). */
    private function filaDeConsulta($tabla, $consultaId, $pacienteId)
    {
        return DB::table($tabla)
            ->where('consulta_id', $consultaId)
            ->where('paciente_id', $pacienteId)
            ->whereIn('activo', [1, 2])
            ->orderBy('id')
            ->first();
    }

    /**
     * Alta con todas las columnas obligatorias: estas tablas son viejas, casi todo es NOT NULL y sin valor por defecto.
     * Las de opciones nacen «sin cargar», nunca en «no».
     */
    private function insertar($tabla, $parte, $consultaId, $pacienteId, array $valores)
    {
        $opciones = [];
        foreach (AntecedentesReglas::CAMPOS[$parte] as $mapa) {
            if ($mapa[0] !== null) {
                $opciones[$mapa[0]] = 'sino';
            }
        }
        $ahora = Carbon::now();
        $fila = $valores + ColumnasLegacy::vacias($tabla, $opciones) + [
            'consulta_id' => $consultaId,
            'paciente_id' => $pacienteId,
            'activo' => 1,
            'created_at' => $ahora,
            'updated_at' => $ahora,
        ];
        return (int) DB::table($tabla)->insertGetId($fila);
    }

    private function bloquear($pacienteId)
    {
        $r = DB::selectOne('SELECT GET_LOCK(?, ?) AS ok', [$this->nombreDeBloqueo($pacienteId), self::ESPERA_BLOQUEO]);
        return $r !== null && (int) $r->ok === 1;
    }

    private function desbloquear($pacienteId)
    {
        DB::selectOne('SELECT RELEASE_LOCK(?) AS ok', [$this->nombreDeBloqueo($pacienteId)]);
    }

    /** El mismo nombre que usan los scripts de reparación (T8). */
    public function nombreDeBloqueo($pacienteId)
    {
        return 'salud360_ant_' . (int) $pacienteId;
    }
}
