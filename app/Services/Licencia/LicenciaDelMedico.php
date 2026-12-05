<?php

namespace App\Services\Licencia;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * La licencia del médico contra la base (spec 008 de Salud 360, RF-1 a RF-6, RF-14): lee sus filas, decide con
 * [LicenciaWebReglas] y, si venció por fecha, deja inactiva la fila que manda (la de menor id). Lo usan el middleware del
 * médico (cada pedido), el ingreso, `RedirectIfAuthenticated` y el cambio de contraseña.
 */
class LicenciaDelMedico
{
    const CODIGO_VENCIDA = 'licencia_vencida';

    /** La decisión de [LicenciaWebReglas] para el usuario [userId], con la marca de inactiva ya escrita. */
    public static function revisar($userId)
    {
        $filas = DB::table('medico_licencias')->where('medico_user_id', $userId)->orderBy('id')->get()->all();
        $d = LicenciaWebReglas::decidir($filas, LicenciaWebReglas::hoyEnArgentina());
        if ($d['marcar_inactiva']) {
            DB::table('medico_licencias')->where('id', $d['fila']->id)->update(['activo' => 0, 'updated_at' => now()]);
        }
        return $d;
    }

    /** RF-2: cierra la sesión, la invalida y olvida el «recordarme» (el token se renueva al salir). */
    public static function cerrarSesion(Request $request)
    {
        Auth::logout();
        if ($request->hasSession()) {
            $request->session()->invalidate();
            $request->session()->regenerateToken();
        }
    }

    /** RF-2, RF-3: «licencia expirada», o `403 licencia_vencida` si el pedido espera JSON. */
    public static function respuestaVencida(Request $request)
    {
        if ($request->expectsJson() || $request->ajax()) {
            return response()->json([
                'ok' => false,
                'codigo' => self::CODIGO_VENCIDA,
                'mensaje' => 'La licencia está vencida. Póngase en contacto con el administrador para renovarla.',
            ], 403);
        }
        return redirect('/licencia_expirada');
    }

    /**
     * Adónde va un médico que acaba de ingresar (o ya tenía sesión): vencida → cierra la sesión y «licencia expirada»
     * (RF-5, RF-6); por vencer → el aviso; vigente → su inicio.
     */
    public static function destinoAlIngresar(Request $request, $user)
    {
        $d = self::revisar($user->id);
        if (!LicenciaWebReglas::dejaPasar($d)) {
            self::cerrarSesion($request);
            return '/licencia_expirada';
        }
        return $d['estado'] === LicenciaWebReglas::POR_VENCER ? '/aviso_licencia_expirada' : '/medico_home';
    }
}
