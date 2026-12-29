<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use Illuminate\Foundation\Auth\ResetsPasswords;
use Illuminate\Support\Facades\Auth;
use App\Services\Licencia\LicenciaDelMedico;

class ResetPasswordController extends Controller
{
    /*
    |--------------------------------------------------------------------------
    | Password Reset Controller
    |--------------------------------------------------------------------------
    |
    | This controller is responsible for handling password reset requests
    | and uses a simple trait to include this behavior. You're free to
    | explore this trait and override any methods you wish to tweak.
    |
    */

    use ResetsPasswords;

    /**
     * Where to redirect users after resetting their password.
     *
     * @var string
     */
    protected $redirectTo = '/home';

    /**
     * Create a new controller instance.
     *
     * @return void
     */
    /**
     * Spec 008 de Salud 360 (RF-5): después de cambiar la contraseña la sesión queda iniciada; un médico con la licencia
     * vencida no la conserva.
     */
    public function redirectPath()
    {
        $user = Auth::user();
        if ($user !== null && $user->usuario_tipo == 2) {
            return LicenciaDelMedico::destinoAlIngresar(request(), $user);
        }
        return $this->redirectTo;
    }

    public function __construct()
    {
        $this->middleware('guest');
    }
}
