<?php

declare(strict_types=1);

namespace OpenClockIn\Tests\Support;

use RuntimeException;

/**
 * Una TSA local de pruebas generada al vuelo con `scripts/make-local-tsa.sh`.
 *
 * No se versiona ninguna clave: cada ejecución de la suite la crea en el directorio
 * temporal del proceso (o reutiliza la que ya esté ahí), y las pruebas que lanzan
 * `bin/seal-worker` le pasan la ruta por entorno.
 *
 * `$suffix` permite tener **varias** TSAs a la vez, cada una con su clave y su certificado,
 * que es lo que hace falta para comprobar que dos proveedores distintos emiten tokens que
 * sólo verifican con su propia cadena. El sufijo forma parte del nombre del directorio
 * porque la política se fija al generarla: dos TSAs con políticas distintas no pueden
 * compartir directorio.
 */
final class LocalTsa
{
    private const READY = ['tsa.cnf', 'tsa.crt', 'tsa.key', 'serial'];

    public static function directory(string $suffix = '', string $policy = '1.2.3.4.1'): string
    {
        $directory = rtrim(sys_get_temp_dir(), '/') . '/openclockin-local-tsa' . $suffix;

        foreach (self::READY as $file) {
            if (! is_file($directory . '/' . $file)) {
                self::generate($directory, $policy);

                return $directory;
            }
        }

        return $directory;
    }

    public static function caFile(string $suffix = ''): string
    {
        return self::directory($suffix) . '/tsa.crt';
    }

    private static function generate(string $directory, string $policy): void
    {
        $script = dirname(__DIR__, 2) . '/scripts/make-local-tsa.sh';
        if (! is_file($script)) {
            throw new RuntimeException('falta scripts/make-local-tsa.sh');
        }

        $descriptors = [1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
        $process = proc_open(
            ['bash', $script, $directory],
            $descriptors,
            $pipes,
            dirname(__DIR__, 2),
            [
                'PATH' => getenv('PATH') ?: '/usr/local/bin:/usr/bin:/bin',
                'OPENSSL' => getenv('OPENSSL') ?: 'openssl',
                'LOCAL_TSA_POLICY' => $policy,
            ],
        );
        if (! is_resource($process)) {
            throw new RuntimeException('no se pudo lanzar scripts/make-local-tsa.sh');
        }

        $output = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $exit = proc_close($process);

        if ($exit !== 0) {
            throw new RuntimeException('scripts/make-local-tsa.sh falló: ' . trim((string) $output));
        }
    }
}
