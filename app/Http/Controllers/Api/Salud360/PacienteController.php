<?php

namespace App\Http\Controllers\Api\Salud360;

use App\Services\Salud360\CarteraReglas;
use App\Services\Salud360\PacienteVinculoService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Pacientes de pediatría vistos desde la app.
 *
 * La app manda la ficha completa y acá se decide a qué paciente de pediatría corresponde. Manda la
 * ficha y no solo un identificador porque ya la tiene: así pediatría no necesita consultarle a
 * turnosonlinebb por cada paciente nuevo, que sería una segunda llamada de red en el camino crítico.
 */
class PacienteController extends Salud360Controller
{
    /** @var PacienteVinculoService */
    private $vinculos;

    public function __construct(PacienteVinculoService $vinculos)
    {
        $this->vinculos = $vinculos;
    }

    /**
     * GET pacientes?desde=&limite= — la cartera del médico de la sesión, de a páginas de hasta 300, por apellido, nombre e
     * id. Son los pacientes activos con una asignación activa en `medico_pacientes`; un paciente puede tener más de una fila
     * activa con el mismo médico, por eso se filtra con un `IN` (cada paciente una sola vez, y el total cuenta bien). Cada
     * ficha tiene la misma forma que en `show` y `resolver`. La app la vincula en el dispositivo (`HcCarteraPagina`).
     */
    public function index(Request $request)
    {
        $medico = $this->medico($request);
        $pagina = CarteraReglas::pagina($request->query('desde'), $request->query('limite'));
        $cartera = function () use ($medico) {
            return DB::table('pacientes')
                ->where('activo', 1)
                ->whereIn('id', function ($q) use ($medico) {
                    $q->select('paciente_id')->from('medico_pacientes')
                        ->where('medico_user_id', $medico->id)
                        ->where('activo', 1);
                });
        };
        $total = $cartera()->count();
        $filas = $cartera()
            ->orderBy('apellido')->orderBy('nombre')->orderBy('id')
            ->offset($pagina['desde'])->limit($pagina['limite'])
            ->get();
        return $this->ok([
            'pacientes' => $filas->map(function ($p) {
                return $this->formatearPaciente($p);
            })->values()->all(),
            'total' => $total,
            'desde' => $pagina['desde'],
            'hay_mas' => CarteraReglas::hayMas($pagina['desde'], $filas->count(), $total),
        ]);
    }

    /** POST pacientes/resolver */
    public function resolver(Request $request)
    {
        $medico = $this->medico($request);
        $datos = $request->all();

        $paciente = $this->vinculos->resolver($medico, $datos);
        if ($paciente !== null) {
            return $this->ok([
                'paciente' => $this->formatearPaciente($paciente),
                'creado' => $this->vinculos->creado(),
                'vinculado_por' => $this->vinculos->vinculadoPor(),
            ], $this->vinculos->creado() ? 201 : 200);
        }

        switch ($this->vinculos->error()) {
            case 'dni_invalido':
                return $this->error('El paciente necesita un DNI numérico válido para registrarlo en pediatría.', 422, 'dni_invalido');
            case 'paciente_ambiguo':
                return $this->error(
                    'Hay más de un paciente con ese DNI en pediatría. Elegí cuál corresponde.',
                    409,
                    'paciente_ambiguo',
                    ['candidatos' => $this->vinculos->candidatos()]
                );
            case 'paciente_ya_vinculado':
                return $this->error(
                    'Ese paciente de pediatría ya está vinculado con otro paciente de turnos.',
                    409,
                    'paciente_ya_vinculado',
                    ['candidatos' => $this->vinculos->candidatos()]
                );
            case 'paciente_inexistente':
                return $this->error('El paciente elegido no existe en pediatría.', 404, 'no_encontrado');
            default:
                return $this->error('No se pudo resolver el paciente.', 422, 'paciente');
        }
    }

    /** GET pacientes/{id} */
    public function show(Request $request, $id)
    {
        $medico = $this->medico($request);
        $paciente = DB::table('pacientes')->where('id', (int) $id)->where('activo', 1)->first();
        if ($paciente === null) {
            return $this->error('Paciente no encontrado.', 404, 'no_encontrado');
        }
        if (!$this->atiende($medico->id, $paciente->id)) {
            return $this->error('Ese paciente no está en tu listado.', 403, 'sin_permiso');
        }
        return $this->ok(['paciente' => $this->formatearPaciente($paciente)]);
    }
}
