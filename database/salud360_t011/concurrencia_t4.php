<?php
/**
 * Concurrencia real de `AntecedentesService::guardar` (spec 011 de Salud 360, T4). `php artisan serve` atiende de a un
 * pedido, así que dos PUT simultáneos por HTTP no se pisan nunca; esto levanta Laravel en dos procesos que escriben a la
 * vez el primer dato del ítem de la misma consulta. Solo contra la base descartable:
 *
 *   DB_DATABASE=hc_pediatrica_t011 php database/salud360_t011/concurrencia_t4.php <consulta> <campo> <inicio unix>
 *
 * Ver md/SALUD360_011_VERIFICACIONES.md §5. Imprime la respuesta del servicio en JSON.
 */

if (getenv('DB_DATABASE') !== 'hc_pediatrica_t011') {
    fwrite(STDERR, "Solo contra hc_pediatrica_t011 (DB_DATABASE).\n");
    exit(2);
}
list(, $consultaId, $campo, $inicio) = $argv;

require __DIR__ . '/../../vendor/autoload.php';
$app = require __DIR__ . '/../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

$consulta = Illuminate\Support\Facades\DB::table('consultas')->where('id', (int) $consultaId)->first();
// Los dos procesos arrancan en el mismo instante.
while (microtime(true) < (float) $inicio) {
    usleep(1000);
}
$r = $app->make(App\Services\Salud360\AntecedentesService::class)->guardar($consulta, [
    'personales' => ['ref' => 'concurrencia', 'campos' => [$campo => ['estado' => 'si']]],
]);
echo json_encode($r), "\n";
