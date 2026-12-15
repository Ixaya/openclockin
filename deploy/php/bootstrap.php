<?php

declare(strict_types=1);

/**
 * Deja la base en estado servible antes de que php-fpm acepte peticiones.
 *
 * Hace tres cosas y sólo tres:
 *
 * 1. Espera a PostgreSQL (`OPENCLOCKIN_DB_WAIT_SECONDS`, 90 por defecto). En un
 *    `docker compose up` la base tarda más que este contenedor en estar lista.
 * 2. Aplica las migraciones pendientes (`Migrator::up()`). Es idempotente: se salta las
 *    que ya están en `schema_migration` y cada una va en su propia transacción, así que un
 *    corte a mitad no deja una migración a medio aplicar.
 * 3. Dice si hay PSC configurado. Sin PSC el producto instala, ficha y guarda; lo que no
 *    hay es constancia válida, y eso se dice aquí y en la pantalla, no se disimula.
 *
 * Sale con 1 si no puede dejar la base servible: es mejor que no arranque a que arranque
 * mintiendo.
 */

use OpenClockIn\Db;
use OpenClockIn\Migrator;

require __DIR__ . '/../../vendor/autoload.php';

$esperaMaxima = (int) (getenv('OPENCLOCKIN_DB_WAIT_SECONDS') ?: 90);
$directorio = dirname(__DIR__, 2) . '/db/migrations';
$limite = time() + $esperaMaxima;
$ultimoError = 'la base no llegó a contestar';

$pdo = null;
while (time() < $limite) {
    try {
        $pdo = Db::fromEnv();
        $pdo->query('SELECT 1');
        break;
    } catch (Throwable $e) {
        $pdo = null;
        $ultimoError = $e->getMessage();
        sleep(2);
    }
}

if (! $pdo instanceof PDO) {
    fwrite(STDERR, sprintf("bootstrap: no se pudo conectar con la base en %d s: %s\n", $esperaMaxima, $ultimoError));
    exit(1);
}

$migrator = new Migrator($pdo, $directorio);

try {
    $aplicadas = $migrator->up();
} catch (Throwable $e) {
    fwrite(STDERR, 'bootstrap: falló la migración: ' . $e->getMessage() . "\n");
    exit(1);
}

$estado = $migrator->status();
$pendientes = array_values(array_filter($estado, static fn (array $m): bool => $m['applied'] === false));

if ($pendientes !== []) {
    fwrite(STDERR, 'bootstrap: quedan migraciones sin aplicar: '
        . implode(', ', array_column($pendientes, 'version')) . "\n");
    exit(1);
}

fwrite(STDOUT, sprintf(
    "bootstrap: base servible · migraciones aplicadas ahora: %s · en total: %d\n",
    $aplicadas === [] ? 'ninguna (ya estaban)' : implode(', ', $aplicadas),
    count($estado),
));

$psc = trim((string) getenv('OPENCLOCKIN_PSC_URL'));

if ($psc === '') {
    fwrite(STDOUT, "bootstrap: SIN PSC configurado (OPENCLOCKIN_PSC_URL vacío) · las marcas se guardan y quedan "
        . "en cola de sellado · esta instalación NO emite constancia de tiempo válida\n");
} else {
    fwrite(STDOUT, 'bootstrap: PSC configurado en ' . $psc . ' · política '
        . (trim((string) getenv('OPENCLOCKIN_PSC_POLICY_OID')) ?: 'sin declarar') . "\n");
}

$openssl = trim((string) shell_exec('command -v openssl 2>/dev/null'));
fwrite(STDOUT, 'bootstrap: verificación del sello: openssl '
    . ($openssl !== '' ? 'en ' . $openssl : 'AUSENTE (el sello se informará como «sin verificar»)')
    . ' · CA del PSC: '
    . (trim((string) getenv('OPENCLOCKIN_TSA_CAFILE')) ?: 'sin declarar (OPENCLOCKIN_TSA_CAFILE)')
    . "\n");
