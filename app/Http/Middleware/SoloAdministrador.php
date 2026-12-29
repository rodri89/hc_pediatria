<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Support\Facades\Auth;

/**
 * Spec 008 de Salud 360 (RF-11 a RF-13): las rutas que cambian una licencia exigen una sesión de administrador. Sin sesión,
 * como un pedido sin autenticar (al ingreso, o `401` si espera JSON); con otro tipo de usuario, `403` sin cambiar nada.
 *
 * Se aplica **por clase** solo a esas rutas (`routes/web.php`): sin alias en `Kernel.php` y sin tocar el grupo `usuarioAdmin`,
 * que también tiene el ingreso, la salida y la recuperación de contraseña (que tienen que seguir andando sin sesión).
 */
class SoloAdministrador
{
    public function handle($request, Closure $next)
    {
        $usuario = Auth::user();
        if ($usuario === null) {
            if ($request->expectsJson() || $request->ajax()) {
                return response()->json(['ok' => false, 'codigo' => 'sin_sesion', 'mensaje' => 'Iniciá sesión.'], 401);
            }
            return redirect()->guest(url('/login'));
        }
        if ((int) $usuario->usuario_tipo !== 1) {
            return response()->json(['ok' => false, 'codigo' => 'sin_permiso', 'mensaje' => 'Solo el administrador puede cambiar licencias.'], 403);
        }
        return $next($request);
    }
}
