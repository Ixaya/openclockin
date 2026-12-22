<?php

declare(strict_types=1);

namespace OpenClockIn;

use RuntimeException;

/**
 * Comprueba un sello de tiempo contra una implementación que no es la nuestra.
 *
 * No se reimplementa CMS ni la verificación de firma: eso lo hace `openssl ts`, que
 * además compara la huella del token (`-digest`) con la que esperamos. Si openssl no
 * está disponible, se dice y la cadena queda "sin verificar", no "correcta".
 *
 * La CA se puede dar de dos formas y la diferencia importa:
 *   · `$caFile`, una ruta del sistema (`OPENCLOCKIN_TSA_CAFILE`, `--cafile`): sirve para la
 *     instalación entera y cambia el día que se cambia de PSC;
 *   · `$caPem`, la cadena **del sello que se está verificando** (la que quedó guardada con
 *     él): es la que permite verificar un token de hace dos años después de haber cambiado
 *     de proveedor. Cuando viene, manda ésta y no la de la configuración.
 */
final class OpensslTimestamp
{
    public function __construct(
        private readonly string $binary = 'openssl',
        private readonly ?string $caFile = null,
        private readonly ?string $caPem = null,
    ) {
    }

    public static function fromEnvironment(): self
    {
        $ca = getenv('OPENCLOCKIN_TSA_CAFILE');
        $binary = getenv('OPENCLOCKIN_OPENSSL');

        return new self(
            $binary === false || $binary === '' ? 'openssl' : $binary,
            $ca === false || $ca === '' ? null : $ca,
        );
    }

    public function available(): bool
    {
        return $this->run([$this->binary, 'version'])['ok'];
    }

    /**
     * La misma verificación, pero con la cadena que se le dé (la del sello) en vez de la de
     * la configuración. Conserva el binario configurado.
     */
    public function withCaPem(string $caPem): self
    {
        return new self($this->binary, null, $caPem);
    }

    /**
     * @return array{status: string, detail: string}
     *         status: ok | failed | skipped
     */
    public function verify(string $tokenDer, string $expectedImprintHex): array
    {
        if (! $this->available()) {
            return ['status' => 'skipped', 'detail' => 'openssl no está disponible en este servidor'];
        }

        $caFile = $this->caFile;
        $chainPath = null;
        if ($this->caPem !== null) {
            $chainPath = tempnam(sys_get_temp_dir(), 'tsca');
            if ($chainPath === false) {
                throw new RuntimeException('No se pudo crear un fichero temporal para la cadena CA');
            }
            file_put_contents($chainPath, $this->caPem);
            $caFile = $chainPath;
        }

        if ($caFile === null) {
            if ($chainPath !== null) {
                @unlink($chainPath);
            }

            return ['status' => 'skipped', 'detail' => 'sin CA del PSC (`--cafile` o `OPENCLOCKIN_TSA_CAFILE`): no se puede verificar la firma del token'];
        }

        $path = tempnam(sys_get_temp_dir(), 'tsr');
        if ($path === false) {
            if ($chainPath !== null) {
                @unlink($chainPath);
            }
            throw new RuntimeException('No se pudo crear un fichero temporal para el token');
        }
        file_put_contents($path, $tokenDer);

        try {
            $result = $this->run([
                $this->binary, 'ts', '-verify', '-token_in', '-in', $path,
                '-digest', $expectedImprintHex, '-CAfile', $caFile,
            ]);
        } finally {
            @unlink($path);
            if ($chainPath !== null) {
                @unlink($chainPath);
            }
        }

        return [
            'status' => $result['ok'] ? 'ok' : 'failed',
            'detail' => trim($result['output']) === '' ? '(sin salida)' : $this->lastMeaningfulLine($result['output']),
        ];
    }

    /** @param list<string> $command @return array{ok: bool, output: string} */
    private function run(array $command): array
    {
        $descriptors = [1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
        $process = @proc_open($command, $descriptors, $pipes);
        if (! is_resource($process)) {
            return ['ok' => false, 'output' => 'no se pudo ejecutar ' . $command[0]];
        }

        $output = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $exit = proc_close($process);

        return ['ok' => $exit === 0, 'output' => (string) $output];
    }

    private function lastMeaningfulLine(string $output): string
    {
        $lines = array_values(array_filter(
            array_map('trim', preg_split('/\R/', $output) ?: []),
            static fn (string $line): bool => $line !== '' && ! str_starts_with($line, 'Using configuration'),
        ));

        return $lines === [] ? '(sin salida)' : (string) end($lines);
    }
}
