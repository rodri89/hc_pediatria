<?php

namespace App\Http\Middleware;
use Illuminate\Support\Facades\Auth;
use Illuminate\Foundation\Auth\AuthenticatesUsers;
use Closure;
use App\Services\Licencia\LicenciaDelMedico;
use App\Services\Licencia\LicenciaWebReglas;

class usuarioMedico
{
    use AuthenticatesUsers;
    /**
     * Handle an incoming request.
     *
     * @param  \Illuminate\Http\Request  $request
     * @param  \Closure  $next
     * @return mixed
     */
    public function handle($request, Closure $next)
    {
        $usuario_actual=\Auth::user();

        if($usuario_actual == null || $usuario_actual->usuario_tipo != 2){ //si no es usuario Medico lo redirecciono al login
            // Cerramos la sesión
            return $this->logout($request);
        }

        // Spec 008 de Salud 360 (RF-1 a RF-4): la licencia se revisa en cada pedido; vencida (o sin fila) cierra la sesión.
        $licencia = LicenciaDelMedico::revisar($usuario_actual->id);
        if (!LicenciaWebReglas::dejaPasar($licencia)) {
            LicenciaDelMedico::cerrarSesion($request);
            return LicenciaDelMedico::respuestaVencida($request);
        }

        return $next($request);
    }
}
