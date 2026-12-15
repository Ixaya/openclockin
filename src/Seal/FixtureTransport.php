<?php

declare(strict_types=1);

/*
 * This file is part of OpenClockIn.
 * Copyright (C) 2026 Ixaya.
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OpenClockIn\Seal;

/**
 * TSA local de pruebas: firma de verdad, pero **no es un PSC**.
 *
 * Emite un `TimeStampResp` real con `openssl ts -reply` y una clave generada por
 * `scripts/make-local-tsa.sh` en un directorio que no se versiona. Sirve para tres cosas
 * que sin un PSC contratado no se podrían probar: que el transporte, la traducción de
 * respuestas y la cola funcionan de punta a punta; que el token que se guarda lo acepta
 * `openssl ts -verify`; y que la instalación se niega a usar esto en producción
 * (`PscConfig::assertUsable()`).
 *
 * El directorio tiene que traer `tsa.cnf`, `tsa.crt`, `tsa.key` y `serial`. El candado
 * (`flock`) protege el fichero de serie: dos workers sellando a la vez no pueden sacar el
 * mismo `serialNumber`, que es justo lo que la prueba de concurrencia vigila.
 */
final class FixtureTransport implements TimestampTransport
{
    public function __construct(
        private readonly string $directory,
        private readonly string $openssl = 'openssl',
    ) {
    }

    public function describe(): string
    {
        return 'TSA local de pruebas (' . $this->directory . '): no es un PSC';
    }

    public function isTestDouble(): bool
    {
        return true;
    }

    public function query(string $requestDer): string
    {
        if ($requestDer === '') {
            throw TransportException::permanent('la petición de sello está vacía');
        }

        $config = $this->asset('tsa.cnf');
        $this->asset('tsa.crt');
        $this->asset('tsa.key');

        $request = tempnam(sys_get_temp_dir(), 'oc-tsq-');
        $response = tempnam(sys_get_temp_dir(), 'oc-tsr-');
        if ($request === false || $response === false) {
            throw TransportException::transient('no se pudo crear un fichero temporal para la TSA local');
        }
        file_put_contents($request, $requestDer);
        @unlink($response);

        $lock = fopen($config . '.lock', 'c');
        if ($lock === false) {
            @unlink($request);
            throw TransportException::transient('no se pudo abrir el candado de la TSA local');
        }

        try {
            flock($lock, LOCK_EX);
            $result = $this->run([
                $this->openssl, 'ts', '-reply',
                '-config', $config,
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
            throw self::failure($result['output']);
        }

        $bytes = @file_get_contents($response);
        @unlink($response);

        if ($bytes === false || $bytes === '') {
            throw TransportException::transient('la TSA local no escribió ningún TimeStampResp');
        }

        return $bytes;
    }

    private function asset(string $name): string
    {
        $path = rtrim($this->directory, '/') . '/' . $name;
        if (! is_file($path)) {
            throw new TransportRefused(sprintf(
                'la TSA local de pruebas está incompleta: falta %s. Genérela con scripts/make-local-tsa.sh %s',
                $name,
                $this->directory,
            ));
        }

        return $path;
    }

    /**
     * `openssl` dice en su salida si la petición no le gusta; eso no se arregla reintentando.
     * Todo lo demás (fichero de serie bloqueado, falta de espacio, un fallo del propio
     * binario) se reintenta.
     */
    private static function failure(string $output): TransportException
    {
        $line = trim($output);
        $lines = array_values(array_filter(array_map('trim', preg_split('/\R/', $line) ?: [])));
        $detail = $lines === [] ? '(sin salida)' : (string) end($lines);

        foreach (['invalid', 'wrong', 'unsupported', 'unable to load', 'no such file'] as $hint) {
            if (stripos($line, $hint) !== false) {
                return TransportException::permanent('la TSA local rechazó la petición: ' . $detail);
            }
        }

        return TransportException::transient('la TSA local no pudo firmar: ' . $detail);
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
