<?php

declare(strict_types=1);

namespace OpenClockIn\Tests\Support;

use RuntimeException;

/**
 * La TSA propia de la instancia, generada al vuelo con `scripts/make-instance-tsa.sh`.
 *
 * A diferencia de `LocalTsa` (que es un certificado autofirmado sin CA), ésta tiene la
 * cadena completa: una CA local que firma el certificado de sellado, con
 * `extendedKeyUsage = critical, timeStamping`. Es lo que hace falta para probar el camino
 * de un sello propio de verdad: token emitido por HTTP, verificado con `-CAfile ca.crt`.
 *
 * No se versiona ninguna clave: el directorio se crea en el temporal del proceso, con un
 * sufijo aleatorio por corrida (la serie es un fichero, y la prueba de que crece tras
 * reiniciar necesita empezar de cero).
 */
final class InstanceTsa
{
    private function __construct(
        public readonly string $directory,
        public readonly string $caFile,
        public readonly string $policy,
    ) {
    }

    public static function create(string $policy = '1.3.6.1.4.1.32473.1.1'): self
    {
        $directory = rtrim(sys_get_temp_dir(), '/') . '/openclockin-instance-tsa-' . bin2hex(random_bytes(5));
        $script = dirname(__DIR__, 2) . '/scripts/make-instance-tsa.sh';

        if (! is_file($script)) {
            throw new RuntimeException('falta scripts/make-instance-tsa.sh');
        }

        $process = proc_open(
            ['bash', $script, $directory],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            dirname(__DIR__, 2),
            [
                'PATH' => getenv('PATH') ?: '/usr/local/bin:/usr/bin:/bin',
                'OPENSSL' => getenv('OPENSSL') ?: 'openssl',
                'INSTANCE_TSA_POLICY' => $policy,
            ],
        );
        if (! is_resource($process)) {
            throw new RuntimeException('no se pudo lanzar scripts/make-instance-tsa.sh');
        }

        $output = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        if (proc_close($process) !== 0) {
            throw new RuntimeException('scripts/make-instance-tsa.sh falló: ' . trim((string) $output));
        }

        return new self($directory, $directory . '/ca.crt', $policy);
    }

    public function file(string $name): string
    {
        return $this->directory . '/' . $name;
    }

    /** La serie tal como está en disco (`openssl` la escribe en hexadecimal). */
    public function serial(): string
    {
        $raw = @file_get_contents($this->file('serial'));

        return $raw === false ? '' : trim($raw);
    }

    /** Serial en decimal, para poder compararlos sin discutir con la base numérica. */
    public function serialNumber(): int
    {
        return (int) hexdec($this->serial());
    }
}
