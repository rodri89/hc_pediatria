<?php

namespace App\Console\Commands;

use App\Services\Salud360\AntecedentesReglas;
use App\Services\Salud360\AntecedentesService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Completa las fichas de antecedentes familiares parciales (spec 011 de Salud 360, RF-16; D9).
 *
 * Una ficha es parcial si tiene alguna casilla «sin cargar» (la web nunca deja una) y se creó antes del día del
 * despliegue (`--hasta`): son las que dejó la app vieja al tocar una casilla en una consulta nueva. En cada una se
 * completan desde la ficha activa anterior del paciente, sin pisar nunca un dato, solo las casillas «sin cargar» (con su
 * detalle si el de la parcial está vacío) y la nota vacía. Reglas: `AntecedentesReglas::planFamiliaresParciales`.
 *
 * **Simula por defecto**. Con `--aplicar` escribe, paciente por paciente, con el mismo bloqueo que la escritura de la
 * app y en una transacción, recalculando el plan adentro del bloqueo. Los textos que copia salen de la misma columna de
 * la ficha anterior, así que entran. No toca `updated_at`. La reversión va por pantalla: hay que guardarla.
 */
class CompletarFamiliaresParciales extends Command
{
    protected $signature = 'salud360:completar-familiares-parciales
                            {--hasta= : Día del despliegue de la spec 011 en este servidor (AAAA-MM-DD); solo fichas creadas antes}
                            {--aplicar : Escribe los cambios (sin esto, solo simula)}
                            {--paciente= : Solo ese paciente (id de pediatría)}';

    protected $description = 'Spec 011: completa las fichas de antecedentes familiares parciales con la anterior (simula por defecto)';

    public function handle(AntecedentesService $antecedentes)
    {
        $hasta = (string) $this->option('hasta');
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $hasta)) {
            $this->error('Falta --hasta=AAAA-MM-DD (el día del despliegue de la spec 011 en este servidor).');
            return 2;
        }
        $aplicar = (bool) $this->option('aplicar');
        $this->line(($aplicar ? 'APLICA' : 'SIMULA (no escribe nada; para escribir: --aplicar)') . " · fichas creadas antes del $hasta · base " . DB::connection()->getDatabaseName());

        $reversion = [];
        $completadas = 0;
        $ocupados = [];
        foreach ($this->pacientes($hasta) as $pacienteId) {
            $plan = AntecedentesReglas::planFamiliaresParciales($this->fichas($pacienteId), $hasta);
            if (count($plan) === 0) {
                continue;
            }
            if ($aplicar) {
                $plan = $antecedentes->enBloqueo($pacienteId, function () use ($pacienteId, $hasta) {
                    $plan = AntecedentesReglas::planFamiliaresParciales($this->fichas($pacienteId), $hasta);
                    foreach ($plan as $id => $p) {
                        $valores = [];
                        foreach ($p['cambios'] as $columna => $c) {
                            $valores[$columna] = $c['despues'];
                        }
                        DB::table('antecedentes_familiares')->where('id', $id)->update($valores);
                    }
                    return $plan;
                });
                if ($plan === null) {
                    $ocupados[] = $pacienteId;
                    $this->warn("paciente $pacienteId: ocupado por otro envío, no se tocó (volver a correr)");
                    continue;
                }
            }
            $this->info("paciente $pacienteId:");
            foreach ($plan as $id => $p) {
                $completadas++;
                $this->line("  ficha $id (desde la ficha {$p['desde']}): " . implode(', ', array_keys($p['cambios'])));
            }
            $reversion = array_merge($reversion, AntecedentesReglas::reversionFamiliaresParciales($plan));
        }

        $this->line('');
        $this->line(($aplicar ? 'Fichas completadas: ' : 'Fichas a completar: ') . $completadas . (count($ocupados) > 0 ? ' · ocupados: ' . implode(', ', $ocupados) : ''));
        $this->line('');
        $this->line($aplicar
            ? '-- REVERSIÓN de lo aplicado: guardá este bloque. Cada sentencia vuelve las columnas completadas a lo que tenían.'
            : '-- Reversión que correspondería si se aplicara (se vuelve a imprimir al aplicar):');
        if (count($reversion) === 0) {
            $this->line('-- (nada)');
        }
        foreach ($reversion as $s) {
            $this->line($s);
        }
        return count($ocupados) > 0 ? 1 : 0;
    }

    /** Pacientes con alguna ficha activa con una casilla «sin cargar» creada antes de `$hasta` (o solo el pedido). */
    private function pacientes($hasta)
    {
        if ($this->option('paciente') !== null) {
            return [(int) $this->option('paciente')];
        }
        $q = DB::table('antecedentes_familiares')->where('activo', 1)->where('created_at', '<', $hasta);
        $q->where(function ($w) {
            foreach (AntecedentesReglas::CAMPOS['familiares'] as $mapa) {
                $w->orWhere($mapa[0], AntecedentesReglas::SIN_CARGAR);
            }
        });
        return $q->distinct()->orderBy('paciente_id')->pluck('paciente_id')->map(function ($id) {
            return (int) $id;
        })->all();
    }

    private function fichas($pacienteId)
    {
        return DB::table('antecedentes_familiares')->where('paciente_id', $pacienteId)->orderBy('id')->get()->all();
    }
}
