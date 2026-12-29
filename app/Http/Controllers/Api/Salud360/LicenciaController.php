<?php

namespace App\Http\Controllers\Api\Salud360;

use App\MedicoLicencia;
use App\Services\Licencia\LicenciaWebReglas;
use App\Services\Salud360\LicenciaApiReglas;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Las licencias de la historia clínica de pediatría, para el panel de administración de la app (spec 004 y 008 de Salud 360).
 *
 * Viajan con el **número de médico de turnos** (`users.medico_id_tobb`), que es como la app nombra a los médicos; el formato
 * es el que lee la app (`HcLicenciaRemota`), con `vencida` y `por_vencer` resueltos con la regla de la web
 * ([LicenciaApiReglas]). Guardar edita la fila que manda (la de menor id) o crea una si no tiene: **nunca una segunda**; y
 * renovar a futuro la deja activa (RF-30). Solo el administrador.
 *
 * Compatible con PHP 7.1 / Laravel 5.8.
 */
class LicenciaController extends Salud360Controller
{
    /** GET licencias: una por médico vinculado (con `filas`), más los vinculados sin fila y los números repetidos. */
    public function index(Request $request)
    {
        if ((int) $this->medico($request)->usuario_tipo !== self::TIPO_ADMIN) {
            return $this->error('Solo el administrador puede ver las licencias.', 403, 'sin_permiso');
        }
        $usuarios = DB::table('users')->where('medico_id_tobb', '>', 0)->get(['id', 'medico_id_tobb', 'usuario_tipo', 'activo'])->all();
        $licencias = DB::table('medico_licencias')->orderBy('id')->get()->all();
        return $this->ok(LicenciaApiReglas::listar($usuarios, $licencias, LicenciaWebReglas::hoyEnArgentina()));
    }

    /** PUT licencias/{medicoIdTobb}  { vence, aviso_desde, importe, activo }. Devuelve la licencia como quedó. */
    public function guardar(Request $request, $medicoIdTobb)
    {
        if ((int) $this->medico($request)->usuario_tipo !== self::TIPO_ADMIN) {
            return $this->error('Solo el administrador puede cambiar las licencias.', 403, 'sin_permiso');
        }
        $numero = (int) $medicoIdTobb;
        $leido = LicenciaApiReglas::validar($request->json()->all());
        if (isset($leido['error'])) {
            return $this->error($leido['mensaje'], 422, $leido['error']);
        }
        $ids = $numero > 0
            ? DB::table('users')->where('medico_id_tobb', $numero)->where('usuario_tipo', self::TIPO_MEDICO)->where('activo', 1)->pluck('id')->all()
            : [];
        if (count($ids) > 1) {
            return $this->error('Ese número de médico de turnos está en más de un usuario de pediatría: corregilo en la web.', 409, 'medico_duplicado', ['medico_id_tobb' => $numero]);
        }
        if (count($ids) === 0) {
            return $this->error('Ningún médico de pediatría tiene ese número de médico de turnos.', 404, 'medico_no_vinculado', ['medico_id_tobb' => $numero]);
        }
        $userId = (int) $ids[0];
        $hoy = LicenciaWebReglas::hoyEnArgentina();

        DB::transaction(function () use ($userId, $leido, $hoy) {
            // Bloquea las filas del médico para que dos guardados a la vez no creen dos filas.
            $filas = DB::table('medico_licencias')->where('medico_user_id', $userId)->orderBy('id')->lockForUpdate()->get()->all();
            $fila = LicenciaApiReglas::filaAEditar($filas);
            if ($fila === null) {
                MedicoLicencia::create(array_merge(['medico_user_id' => $userId], $leido['datos']));
                return;
            }
            $licencia = MedicoLicencia::find($fila->id);
            // Spec 008 (RF-30): renovar a futuro reactiva, salvo inactiva explícita en este guardado.
            $licencia->fill(LicenciaApiReglas::aGuardar($leido['datos'], $fila, $hoy));
            $licencia->save();
        });

        $filas = DB::table('medico_licencias')->where('medico_user_id', $userId)->orderBy('id')->get()->all();
        return $this->ok(['licencia' => LicenciaApiReglas::paraLaApp($numero, LicenciaApiReglas::filaAEditar($filas), count($filas), $hoy)]);
    }
}
