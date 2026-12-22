<?php

declare(strict_types=1);

/*
 * This file is part of OpenClockIn.
 * Copyright (C) 2026 Ixaya.
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OpenClockIn\Tsa;

use RuntimeException;

/**
 * Firma una petición RFC 3161 con `openssl ts -reply`, bajo candado.
 *
 * La criptografía no se reimplementa: la TSA firma con `openssl`, que es el mismo binario
 * con el que después se verifica el token. Lo que sí es nuestro es lo de alrededor —el
 * candado de la serie, la comprobación de que el directorio está completo y la traducción
 * del fallo—, porque de eso depende que dos peticiones simultáneas no reciban el mismo
 * `serialNumber` y que un directorio a medias se note antes de firmar nada.
 *
 * El candado es un `flock` sobre un fichero junto a la configuración: `openssl ts -reply`
 * lee la serie, la incrementa y la reescribe, así que dos procesos a la vez sin candado
 * pueden sellar con el mismo número. Con el candado, el segundo lee la serie ya crecida.
 *
 * Este firmante **no** comprueba el reloj ni la exposición: eso lo hace `bin/tsa-serve`
 * antes de escuchar (`ClockGuard`, `TsaConfig::assertSafeExposure()`). Aquí sólo se firma.
 */
final class Signer
{
    /**
     * @param string $directory directorio con `tsa.cnf`, `tsa.crt`, `tsa.key`, `serial` y `tsa-chain.pem`
     * @param string $openssl binario de openssl (`OPENCLOCKIN_OPENSSL`)
     */
    public function __construct(
        private readonly string $directory,
        private readonly string $openssl = 'openssl',
    ) {
    }

    public function directory(): string
    {
        return $this->directory;
    }

    public function configPath(): string
    {
        return $this->asset('tsa.cnf');
    }

    public function caFile(): string
    {
        return $this->asset('ca.crt');
    }

    /**
     * Los ficheros sin los que no se puede firmar. Se devuelven **todos** los que faltan,
     * no el primero: quien monta la TSA quiere arreglarlo de una vez.
     *
     * @return list<string>
     */
    public function missingAssets(): array
    {
        $missing = [];
        foreach (['tsa.cnf', 'tsa.crt', 'tsa.key', 'serial'] as $name) {
            if (! is_file($this->path($name))) {
                $missing[] = $name;
            }
        }

        return $missing;
    }

    /**
     * Lo que además hace falta para **servir** la TSA (no para firmar): la CA con la que se
     * verifica y la cadena que viaja dentro del token. Sin esto se pueden emitir sellos que
     * nadie va a poder comprobar, así que `bin/tsa-serve` no arranca.
     *
     * @return list<string>
     */
    public function missingForVerification(): array
    {
        $missing = [];
        foreach (['ca.crt', 'tsa-chain.pem'] as $name) {
            if (! is_file($this->path($name))) {
                $missing[] = $name;
            }
        }

        return $missing;
    }

    /**
     * La serie actual, tal como está en el fichero (`openssl` la guarda en hexadecimal).
     * Es lo que se publica en `/salud` y no identifica a nadie.
     */
    public function serial(): string
    {
        $raw = @file_get_contents($this->path('serial'));

        return $raw === false ? '' : trim($raw);
    }

    /**
     * La política que anuncia y acepta esta TSA, leída de `tsa.cnf` para que lo que se
     * publica sea lo que de verdad firma openssl y no una segunda copia que se puede
     * desincronizar.
     */
    public function policy(): string
    {
        $raw = @file_get_contents($this->path('tsa.cnf'));
        if ($raw === false) {
            return '';
        }

        if (preg_match('/^\s*default_policy\s*=\s*(\S+)\s*$/mi', $raw, $matches) === 1) {
            return $matches[1];
        }

        return '';
    }

    /**
     * @return string el `TimeStampResp` (DER) que hay que devolver tal cual
     *
     * @throws SigningFailed si openssl no pudo firmar
     */
    public function respond(string $queryDer): string
    {
        if ($queryDer === '') {
            throw new SigningFailed('la petición de sello está vacía', true);
        }

        $missing = $this->missingAssets();
        if ($missing !== []) {
            throw new SigningFailed(
                'la TSA de la instancia está incompleta: falta ' . implode(', ', $missing)
                . '. Genérela con scripts/make-instance-tsa.sh ' . $this->directory,
                false,
            );
        }

        $request = tempnam(sys_get_temp_dir(), 'oc-tsq-');
        $response = tempnam(sys_get_temp_dir(), 'oc-tsr-');
        if ($request === false || $response === false) {
            throw new SigningFailed('no se pudo crear un fichero temporal para firmar', false);
        }
        file_put_contents($request, $queryDer);
        @unlink($response);

        $lock = fopen($this->configPath() . '.lock', 'c');
        if ($lock === false) {
            @unlink($request);
            throw new SigningFailed('no se pudo abrir el candado de la serie', false);
        }

        try {
            flock($lock, LOCK_EX);
            $result = $this->run([
                $this->openssl, 'ts', '-reply',
                '-config', $this->configPath(),
                '-queryfile', $request,
                '-out', $response,
            ]);
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
            @unlink($request);
        }

        if (! $result['ok']) {
            @unlink($response);
            throw new SigningFailed('no se pudo firmar: ' . self::lastLine($result['output']), true);
        }

        $bytes = @file_get_contents($response);
        @unlink($response);

        if ($bytes === false || $bytes === '') {
            throw new SigningFailed('openssl no escribió ningún TimeStampResp', false);
        }

        return $bytes;
    }

    private function path(string $name): string
    {
        return rtrim($this->directory, '/') . '/' . $name;
    }

    private function asset(string $name): string
    {
        $path = $this->path($name);
        if (! is_file($path)) {
            throw new RuntimeException(sprintf(
                'la TSA de la instancia está incompleta: falta %s. Genérela con scripts/make-instance-tsa.sh %s',
                $name,
                $this->directory,
            ));
        }

        return $path;
    }

    private static function lastLine(string $output): string
    {
        $lines = array_values(array_filter(array_map('trim', preg_split('/\R/', $output) ?: [])));

        return $lines === [] ? '(sin salida)' : (string) end($lines);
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
}
