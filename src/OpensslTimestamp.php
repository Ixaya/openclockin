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
 */
final class OpensslTimestamp
{
    public function __construct(
        private readonly string $binary = 'openssl',
        private readonly ?string $caFile = null,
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
     * @return array{status: string, detail: string}
     *         status: ok | failed | skipped
     */
    public function verify(string $tokenDer, string $expectedImprintHex): array
    {
        if (! $this->available()) {
            return ['status' => 'skipped', 'detail' => 'openssl no está disponible en este servidor'];
        }
        if ($this->caFile === null) {
            return ['status' => 'skipped', 'detail' => 'sin CA del PSC (`--cafile` o `OPENCLOCKIN_TSA_CAFILE`): no se puede verificar la firma del token'];
        }

        $path = tempnam(sys_get_temp_dir(), 'tsr');
        if ($path === false) {
            throw new RuntimeException('No se pudo crear un fichero temporal para el token');
        }
        file_put_contents($path, $tokenDer);

        try {
            $result = $this->run([
                $this->binary, 'ts', '-verify', '-token_in', '-in', $path,
                '-digest', $expectedImprintHex, '-CAfile', $this->caFile,
            ]);
        } finally {
            @unlink($path);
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
