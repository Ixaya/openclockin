<?php

declare(strict_types=1);

/*
 * This file is part of OpenClockIn.
 * Copyright (C) 2026 Ixaya.
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OpenClockIn\Seal;

use OpenClockIn\Tsa\Signer;
use OpenClockIn\Tsa\SigningFailed;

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

    /**
     * La firma la hace el mismo `Signer` que `bin/tsa-serve`: aquí no hay dos formas de
     * sellar, sólo dos formas de llegar a él (en proceso o por HTTP). Lo que cambia es que
     * este transporte se usa dentro de la suite y del demo, y por eso dice en su nombre que
     * no es un PSC.
     */
    public function query(string $requestDer): string
    {
        if ($requestDer === '') {
            throw TransportException::permanent('la petición de sello está vacía');
        }

        $signer = new Signer($this->directory, $this->openssl);

        $missing = $signer->missingAssets();
        if ($missing !== []) {
            throw new TransportRefused(sprintf(
                'la TSA local de pruebas está incompleta: falta %s. Genérela con scripts/make-local-tsa.sh %s',
                implode(', ', $missing),
                $this->directory,
            ));
        }

        try {
            return $signer->respond($requestDer);
        } catch (SigningFailed $failure) {
            throw $failure->permanent
                ? TransportException::permanent($failure->getMessage())
                : TransportException::transient($failure->getMessage());
        }
    }
}
