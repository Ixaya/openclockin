<?php

declare(strict_types=1);

/**
 * Healthcheck del contenedor `php`: la base contesta y no queda ninguna migración pendiente.
 *
 * Se pregunta por la base y no por HTTP a propósito: lo que este contenedor aporta es la
 * capa que habla con PostgreSQL; que php-fpm esté vivo lo demuestra `nginx` pidiendo
 * `/salud`, que recorre la cadena entera.
 *
 * Es más estricto que «proceso vivo»: con una migración sin aplicar el producto no está
 * servible, y el contenedor lo dice en vez de aparentar salud.
 */

use OpenClockIn\Db;
use OpenClockIn\Migrator;

require __DIR__ . '/../../vendor/autoload.php';

try {
    $pdo = Db::fromEnv();
    $estado = (new Migrator($pdo, dirname(__DIR__, 2) . '/db/migrations'))->status();
} catch (Throwable $e) {
    fwrite(STDERR, 'enfermo: ' . $e->getMessage() . "\n");
    exit(1);
}

$pendientes = array_values(array_filter($estado, static fn (array $m): bool => $m['applied'] === false));

if ($pendientes !== []) {
    fwrite(STDERR, 'enfermo: migraciones pendientes: ' . implode(', ', array_column($pendientes, 'version')) . "\n");
    exit(1);
}

fwrite(STDOUT, sprintf("sano: base servible, %d migraciones aplicadas\n", count($estado)));
