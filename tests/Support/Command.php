<?php

declare(strict_types=1);

namespace OpenClockIn\Tests\Support;

/**
 * Lanza un `bin/…` del producto con un entorno explícito, como lo haría un operador.
 *
 * `phpunit.xml.dist` prohíbe la salida durante las pruebas, así que el binario se ejecuta
 * con `proc_open` y su salida se devuelve como dato. El entorno se pasa **completo**: lo que
 * no esté aquí no existe para el proceso, que es justo lo que hace falta para comprobar que
 * el worker no depende de variables de entorno del PSC cuando hay un proveedor registrado.
 */
final class Command
{
    /**
     * @param list<string> $command nombre relativo al repo (`bin/seal-worker`) y argumentos
     * @param array<string, string> $environment
     *
     * @return array{exit: int, output: string}
     */
    public static function run(array $command, array $environment = [], ?string $database = null): array
    {
        $root = dirname(__DIR__, 2);

        $values = array_filter(array_merge([
            'PATH' => getenv('PATH') ?: '/usr/local/bin:/usr/bin:/bin',
            'PGHOST' => getenv('PGHOST') ?: '127.0.0.1',
            'PGPORT' => getenv('PGPORT') ?: '5432',
            'PGUSER' => getenv('PGUSER') ?: '',
            'PGPASSWORD' => getenv('PGPASSWORD') ?: '',
            'OPENCLOCKIN_OPENSSL' => getenv('OPENCLOCKIN_OPENSSL') ?: 'openssl',
        ], $database === null ? [] : ['PGDATABASE' => $database], $environment), static fn (string $value): bool => $value !== '');

        $arguments = array_map(
            static fn (string $part): string => str_starts_with($part, 'bin/') ? $root . '/' . $part : $part,
            $command,
        );

        $process = proc_open(
            array_merge([PHP_BINARY], $arguments),
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            $root,
            $values,
        );

        if (! is_resource($process)) {
            return ['exit' => -1, 'output' => 'no se pudo lanzar ' . $command[0]];
        }

        $output = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        return ['exit' => proc_close($process), 'output' => (string) $output];
    }
}
