<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use Illuminate\Foundation\Auth\AuthenticatesUsers;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Http\Request;
use Session;
use App\Services\Licencia\LicenciaDelMedico;

class LoginController extends Controller
{
    /*
    |--------------------------------------------------------------------------
    | Login Controller
    |--------------------------------------------------------------------------
    |
    | This controller handles authenticating users for the application and
    | redirecting them to your home screen. The controller uses a trait
    | to conveniently provide its functionality to your applications.
    |
    */

    use AuthenticatesUsers;

    /**
     * Where to redirect users after login.
     *
     * @var string
     */
    protected $redirectTo = '/home';

    /**
     * Create a new controller instance.
     *
     * @return void
     */
    public function __construct()
    {
        $this->middleware('guest', ['except' => 'logout']);
    }

    /**
     * Spec 008 de Salud 360 (RF-5, RF-6): un médico con la licencia vencida (o sin fila) no queda con la sesión abierta, aunque
     * hubiera una página pedida antes de ingresar.
     */
    protected function authenticated(Request $request, $user)
    {
        if ($user->usuario_tipo == 2) {
            $destino = LicenciaDelMedico::destinoAlIngresar($request, $user);
            if ($destino === '/licencia_expirada') {
                return redirect($destino);
            }
        }
    }

    public function redirectPath()
    {
        if (Auth::check()) {
            $usuario_actual=\Auth::user();
            $us_tipo = $usuario_actual->usuario_tipo;

            switch($us_tipo)
                {
                case '1': //Administrador
                    return '/admin_home';
                    break;
                case '2': //medico
                    return LicenciaDelMedico::destinoAlIngresar(request(), $usuario_actual);
                    break;
                case '3': //secretaria
                    return '/secretaria_home';
                    break;
                }
        }
        else
        {
            return redirect('/login');
        }
    }
}
