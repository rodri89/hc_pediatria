<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Support\Facades\Auth;
use App\Services\Licencia\LicenciaDelMedico;

class RedirectIfAuthenticated
{
    /**
     * Handle an incoming request.
     *
     * @param  \Illuminate\Http\Request  $request
     * @param  \Closure  $next
     * @param  string|null  $guard
     * @return mixed
     */
    public function handle($request, Closure $next, $guard = null)
    {
        if (Auth::check()) {
           $usuario_actual=\Auth::user();
            $us_tipo = $usuario_actual->usuario_tipo;
            
            switch($us_tipo)
                {
                   case '1': //Administrador
                        return redirect()->route('admin_home');
                        break;
                    case '2': //medico
                        // Spec 008 de Salud 360 (RF-5, RF-6): vencida o sin fila cierra la sesión (también la del «recordarme»).
                        return redirect(LicenciaDelMedico::destinoAlIngresar($request, $usuario_actual));
                        break;
                    case '3': //secretaria
                        return redirect()->route('secretaria_home');
                        //return '/turnos_admin_secretaria/seleccionar_consultorio';
                        break;
                }
        }
        return $next($request);
    }
}
