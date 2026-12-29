<?php

namespace App\Console\Commands;

use App\Services\Salud360\AntecedentesReglas;
use App\Services\Salud360\AntecedentesService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Repara la numeración de los ítems de antecedentes personales (spec 011 de Salud 360, RF-38; D6, D16).
 *
 * Mira el mismo conjunto que cuenta la web (ítem `activo = 1` con su consulta `activo = 1`). Un paciente se repara solo
 * si sus números no son exactamente 1..N (ítems en 0, repetidos o con huecos): los números buenos se conservan y los
 * demás reciben los libres en el orden en que se crearon. En esos pacientes, además, marca «Internaciones: Sí» en los
 * ítems con internaciones activas. Las reglas son las de `AntecedentesReglas::planRenumeracion`.
 *
 * **Simula por defecto**: lista lo que haría y la reversión, sin escribir nada. Con `--aplicar` escribe, paciente por
 * paciente, con el mismo bloqueo que la escritura de la app y en una transacción, recalculando el plan adentro del
 * bloqueo. No toca `updated_at` (no es un cambio del médico), así la reversión impresa deja las filas como estaban.
 * Nunca escribe archivos (la reversión va por pantalla: hay que guardarla). Ver `md/API_SALUD360_PEDIATRIA.md`.
 */
class RepararNumeracionAntecedentes extends Command
{
    protected $signature = 'salud360:reparar-numeracion-antecedentes
                            {--aplicar : Escribe los cambios (sin esto, solo simula)}
                            {--paciente= : Solo ese paciente (id de pediatría)}';

    protected $description = 'Spec 011: repara la numeración de los ítems de antecedentes personales (simula por defecto)';

    public function handle(AntecedentesService $antecedentes)
    {
        $aplicar = (bool) $this->option('aplicar');
        $this->line(($aplicar ? 'APLICA' : 'SIMULA (no escribe nada; para escribir: --aplicar)') . ' · base ' . DB::connection()->getDatabaseName());

        $reversion = [];
        $reparados = 0;
        $ocupados = [];
        foreach ($this->pacientes() as $pacienteId) {
            $plan = AntecedentesReglas::planRenumeracion($this->items($pacienteId));
            if (!$plan['tocar']) {
                continue;
            }
            if ($aplicar) {
                // El plan se recalcula adentro del bloqueo: entre la lectura y la escritura pudo llegar un envío.
                $plan = $antecedentes->enBloqueo($pacienteId, function () use ($pacienteId) {
                    $plan = AntecedentesReglas::planRenumeracion($this->items($pacienteId));
                    foreach ($plan['numeros'] as $id => $c) {
                        DB::table('antecedentes_personales')->where('id', $id)->update(['numero' => $c['despues']]);
                    }
                    foreach ($plan['internaciones'] as $id => $c) {
                        DB::table('antecedentes_personales')->where('id', $id)->update(['internaciones' => $c['despues']]);
                    }
                    return $plan;
                });
                if ($plan === null) {
                    $ocupados[] = $pacienteId;
                    $this->warn("paciente $pacienteId: ocupado por otro envío, no se tocó (volver a correr)");
                    continue;
                }
            }
            $reparados++;
            $this->info("paciente $pacienteId:");
            foreach ($plan['numeros'] as $id => $c) {
                $this->line("  ítem $id: número {$c['antes']} → {$c['despues']}");
            }
            foreach ($plan['internaciones'] as $id => $c) {
                $this->line("  ítem $id: internaciones {$c['antes']} → {$c['despues']}");
            }
            $reversion = array_merge($reversion, AntecedentesReglas::reversionRenumeracion($plan));
        }

        $this->line('');
        $this->line(($aplicar ? 'Pacientes reparados: ' : 'Pacientes a reparar: ') . $reparados . (count($ocupados) > 0 ? ' · ocupados: ' . implode(', ', $ocupados) : ''));
        $this->imprimirReversion($reversion, $aplicar);
        return count($ocupados) > 0 ? 1 : 0;
    }

    /** Pacientes con algún ítem de personales (o solo el pedido). */
    private function pacientes()
    {
        if ($this->option('paciente') !== null) {
            return [(int) $this->option('paciente')];
        }
        return DB::table('antecedentes_personales')->distinct()->orderBy('paciente_id')->pluck('paciente_id')->map(function ($id) {
            return (int) $id;
        })->all();
    }

    /** Los ítems del paciente con el estado de su consulta y cuántas internaciones activas cuelgan de cada uno. */
    private function items($pacienteId)
    {
        return DB::table('antecedentes_personales as a')
            ->join('consultas as c', 'c.id', '=', 'a.consulta_id')
            ->where('a.paciente_id', $pacienteId)
            ->select('a.id', 'a.numero', 'a.activo', 'a.internaciones', 'c.activo as consulta_activo')
            ->selectRaw('(SELECT COUNT(*) FROM internaciones i WHERE i.antecedentes_personales_id = a.id AND i.activo = 1) AS internaciones_activas')
            ->get()
            ->all();
    }

    private function imprimirReversion(array $sentencias, $aplicada)
    {
        $this->line('');
        $this->line($aplicada
            ? '-- REVERSIÓN de lo aplicado: guardá este bloque. Cada sentencia vuelve un valor solo si nadie lo cambió después.'
            : '-- Reversión que correspondería si se aplicara (se vuelve a imprimir al aplicar):');
        if (count($sentencias) === 0) {
            $this->line('-- (nada)');
            return;
        }
        foreach ($sentencias as $s) {
            $this->line($s);
        }
    }
}
