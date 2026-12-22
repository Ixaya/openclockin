<?php

declare(strict_types=1);

/*
 * This file is part of OpenClockIn.
 * Copyright (C) 2026 Ixaya.
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OpenClockIn\Seal;

use OpenClockIn\Timestamp\Oid;
use OpenClockIn\Timestamp\TimestampException;

/**
 * Lo que hace falta para pedirle un sello a un PSC, leído del entorno una sola vez.
 *
 * La configuración es del transporte, no del producto: el mismo binario habla con un PSC
 * de verdad (HTTPS) o con la TSA local de pruebas (`fixtures/local-tsa`), y la diferencia
 * se declara aquí, no en el código que sella.
 *
 * Regla que no se negocia: **en producción no se puede sellar contra la TSA de pruebas.**
 * Un token de un certificado autofirmado no acredita nada ante nadie, y guardarlo como
 * constancia sería mentir en la base. `assertUsable()` lo impide antes de arrancar.
 */
final class PscConfig
{
    public const TRANSPORT_HTTP = 'http';
    public const TRANSPORT_FIXTURE = 'fixture';

    private function __construct(
        public readonly string $transport,
        public readonly string $url,
        public readonly string $fixtureDirectory,
        public readonly ?string $policyOid,
        public readonly ?string $caFile,
        public readonly int $timeoutSeconds,
        public readonly string $appEnv,
        public readonly bool $instanceTsa,
    ) {
    }

    public static function fromEnvironment(): self
    {
        $declared = self::env('OPENCLOCKIN_PSC_TRANSPORT', 'auto');
        $url = self::env('OPENCLOCKIN_PSC_URL', '');
        $transport = match ($declared) {
            'auto' => $url === '' ? self::TRANSPORT_FIXTURE : self::TRANSPORT_HTTP,
            self::TRANSPORT_HTTP, self::TRANSPORT_FIXTURE => $declared,
            default => throw new TransportRefused(sprintf(
                'OPENCLOCKIN_PSC_TRANSPORT no reconocido: "%s" (valores: auto, http, fixture)',
                $declared,
            )),
        };

        $policy = self::env('OPENCLOCKIN_PSC_POLICY_OID', '');
        $ca = self::env('OPENCLOCKIN_PSC_CAFILE', '');
        $timeout = (int) self::env('OPENCLOCKIN_PSC_TIMEOUT', '10');

        if ($timeout < 1 || $timeout > 120) {
            throw new TransportRefused('OPENCLOCKIN_PSC_TIMEOUT debe estar entre 1 y 120 segundos');
        }

        return new self(
            $transport,
            $url,
            self::env('OPENCLOCKIN_PSC_FIXTURE_DIR', dirname(__DIR__, 2) . '/fixtures/local-tsa'),
            $policy === '' ? null : $policy,
            $ca === '' ? null : $ca,
            $timeout,
            self::env('APP_ENV', 'development'),
            self::flag('OPENCLOCKIN_TSA_INSTANCE'),
        );
    }

    public function isProduction(): bool
    {
        return $this->appEnv === 'production';
    }

    /**
     * ¿Este endpoint es la TSA propia de la instancia (`bin/tsa-serve`)? Lo declara el
     * operador y **sólo sirve para bajar el nivel que se guarda** (`self_signed`): no hay
     * ninguna forma de usarlo para presentar un sello propio como constancia NOM-151.
     */
    public function isInstanceTsa(): bool
    {
        return $this->instanceTsa;
    }

    /**
     * Aborta si con esta configuración no se puede emitir una constancia que valga.
     *
     * @throws TransportRefused
     */
    public function assertUsable(): void
    {
        if ($this->policyOid !== null) {
            // Un OID mal escrito no se descubre pidiendo sellos: se descubre aquí, una vez.
            try {
                Oid::encode($this->policyOid);
            } catch (TimestampException $e) {
                throw new TransportRefused(sprintf(
                    'OPENCLOCKIN_PSC_POLICY_OID no es un OID válido ("%s"): %s',
                    $this->policyOid,
                    $e->getMessage(),
                ));
            }
        }

        if ($this->isProduction() && $this->transport === self::TRANSPORT_FIXTURE) {
            throw new TransportRefused(
                'el transporte de pruebas (TSA local de fixtures/local-tsa) no se puede usar con '
                . 'APP_ENV=production: sus tokens los firma un certificado autofirmado y no acreditan nada. '
                . 'Configure OPENCLOCKIN_PSC_URL con el PSC contratado, o saque el sellado de producción.',
            );
        }

        if ($this->transport === self::TRANSPORT_HTTP) {
            if ($this->url === '') {
                throw new TransportRefused('OPENCLOCKIN_PSC_URL está vacío: no hay a quién pedirle el sello');
            }

            if ($this->isProduction() && ! str_starts_with($this->url, 'https://') && ! $this->isLoopbackEndpoint()) {
                throw new TransportRefused(
                    'en producción el PSC tiene que ir por HTTPS: ' . $this->url
                    . ' dejaría la huella de las marcas al descubierto en la red'
                    . ($this->instanceTsa ? ' (la TSA de la instancia sí puede ir por http si escucha en loopback)' : ''),
                );
            }
        }
    }

    /**
     * ¿La URL apunta a esta misma máquina? Sólo entonces se admite `http://` en producción
     * para la TSA de la instancia: el tráfico no sale de la máquina, así que no hay red donde
     * pueda leerlo nadie.
     */
    private function isLoopbackEndpoint(): bool
    {
        if (! $this->instanceTsa) {
            return false;
        }

        $host = parse_url($this->url, PHP_URL_HOST);

        return is_string($host) && in_array($host, ['127.0.0.1', '[::1]', '::1'], true);
    }

    public function transport(): TimestampTransport
    {
        $this->assertUsable();

        return $this->transport === self::TRANSPORT_HTTP
            ? new HttpTransport($this->url, $this->timeoutSeconds, $this->caFile)
            : new FixtureTransport($this->fixtureDirectory);
    }

    private static function env(string $name, string $default): string
    {
        $value = getenv($name);

        return $value === false ? $default : trim($value);
    }

    private static function flag(string $name): bool
    {
        $value = getenv($name);

        return $value !== false && in_array(strtolower(trim($value)), ['1', 'true', 'yes', 'si', 'sí'], true);
    }
}
