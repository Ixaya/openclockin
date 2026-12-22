<?php

declare(strict_types=1);

/*
 * This file is part of OpenClockIn.
 * Copyright (C) 2026 Ixaya.
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OpenClockIn\Tsa;

use InvalidArgumentException;

/**
 * Cómo se arranca la TSA propia: dónde está su clave, dónde escucha, con qué credencial y
 * con cuánto desfase de reloj se considera que todavía puede firmar.
 *
 * Tres reglas viven aquí, y las tres son de seguridad, no de comodidad:
 *
 *  1. **Por omisión escucha en 127.0.0.1.** Una TSA sin autenticación en 0.0.0.0 es un
 *     servicio de sellado abierto a cualquiera que llegue a la máquina, y emitir sellos no
 *     es una operación inocua: consume la serie y pone la hora de la organización a
 *     disposición de quien pregunte.
 *  2. **Exponerla exige credencial de instancia**, de al menos 32 caracteres. Si la
 *     credencial no está, no se arranca: fallar al arrancar es mejor que escuchar sin
 *     puerta.
 *  3. **El destino tiene que ser una IP literal**, no un nombre. Un nombre se resuelve a
 *     varias direcciones y «en qué interfaz escucho» no puede depender del DNS del día.
 */
final class TsaConfig
{
    public const DEFAULT_BIND = '127.0.0.1';
    public const DEFAULT_PORT = 8318;
    public const DEFAULT_MAX_SKEW_SECONDS = 5.0;
    public const DEFAULT_NTP_SERVERS = 'pool.ntp.org';
    public const MIN_SECRET_LENGTH = 32;

    /**
     * @param string $directory directorio de la TSA (clave, certificados, `tsa.cnf`, serie)
     * @param string $bind IP literal en la que escuchar
     * @param int $port puerto TCP
     * @param string|null $secret credencial de instancia (obligatoria fuera de loopback)
     * @param float $maxSkewSeconds desfase máximo admitido respecto de NTP
     * @param list<string> $ntpServers servidores de hora, en orden de preferencia
     * @param bool $allowUnsynced permitir arrancar **sin** referencia de hora (sólo pruebas)
     * @param string $openssl binario de openssl
     */
    public function __construct(
        public readonly string $directory,
        public readonly string $bind,
        public readonly int $port,
        public readonly ?string $secret,
        public readonly float $maxSkewSeconds,
        public readonly array $ntpServers,
        public readonly bool $allowUnsynced,
        public readonly string $openssl,
    ) {
        if (filter_var($this->bind, FILTER_VALIDATE_IP) === false) {
            throw new InvalidArgumentException(sprintf(
                'OPENCLOCKIN_TSA_BIND tiene que ser una IP literal y es «%s»: un nombre se resuelve '
                . 'a varias direcciones y no se puede prometer en qué interfaz se escucha',
                $this->bind,
            ));
        }

        if ($this->port < 1 || $this->port > 65535) {
            throw new InvalidArgumentException('OPENCLOCKIN_TSA_PORT tiene que estar entre 1 y 65535');
        }

        if ($this->maxSkewSeconds < 0.0) {
            throw new InvalidArgumentException('OPENCLOCKIN_TSA_MAX_SKEW_SECONDS no puede ser negativo');
        }

        if ($this->secret !== null && strlen($this->secret) < self::MIN_SECRET_LENGTH) {
            throw new InvalidArgumentException(sprintf(
                'OPENCLOCKIN_TSA_SECRET tiene %d caracteres y hacen falta al menos %d: es la única '
                . 'credencial que separa la TSA de cualquiera que llegue a la máquina',
                strlen($this->secret),
                self::MIN_SECRET_LENGTH,
            ));
        }
    }

    /**
     * @param array{dir?: string, bind?: string, port?: int, secret?: string|null, max_skew?: float,
     *              ntp?: list<string>, allow_unsynced?: bool} $overrides lo que digan los argumentos
     */
    public static function fromEnvironment(array $overrides = []): self
    {
        $directory = $overrides['dir'] ?? self::env('OPENCLOCKIN_TSA_DIR', self::defaultDirectory());

        $servers = $overrides['ntp'] ?? self::splitServers(self::env(
            'OPENCLOCKIN_TSA_NTP_SERVERS',
            self::DEFAULT_NTP_SERVERS,
        ));

        $secret = array_key_exists('secret', $overrides)
            ? $overrides['secret']
            : self::nullable(self::env('OPENCLOCKIN_TSA_SECRET', ''));

        return new self(
            rtrim($directory, '/'),
            $overrides['bind'] ?? self::env('OPENCLOCKIN_TSA_BIND', self::DEFAULT_BIND),
            $overrides['port'] ?? (int) self::env('OPENCLOCKIN_TSA_PORT', (string) self::DEFAULT_PORT),
            $secret,
            $overrides['max_skew'] ?? (float) self::env(
                'OPENCLOCKIN_TSA_MAX_SKEW_SECONDS',
                (string) self::DEFAULT_MAX_SKEW_SECONDS,
            ),
            $servers,
            $overrides['allow_unsynced'] ?? self::flag('OPENCLOCKIN_TSA_ALLOW_UNSYNCED'),
            self::env('OPENCLOCKIN_OPENSSL', 'openssl'),
        );
    }

    public static function defaultDirectory(): string
    {
        return dirname(__DIR__, 2) . '/var/instance-tsa';
    }

    /** ¿Escucha sólo en la propia máquina? */
    public function isLoopback(): bool
    {
        return str_starts_with($this->bind, '127.') || $this->bind === '::1';
    }

    public function requiresAuthentication(): bool
    {
        return $this->secret !== null;
    }

    /**
     * Aborta si la configuración deja la TSA a la vista de cualquiera.
     *
     * @throws UnsafeExposure
     */
    public function assertSafeExposure(): void
    {
        if ($this->isLoopback()) {
            return;
        }

        if ($this->secret === null) {
            throw new UnsafeExposure(sprintf(
                'se pidió escuchar en %s (fuera de loopback) sin OPENCLOCKIN_TSA_SECRET: esta TSA '
                . 'emitiría sellos a cualquiera que llegue a esa interfaz. Dé una credencial de '
                . 'instancia de al menos %d caracteres, o déjela en %s y expóngala detrás de un '
                . 'proxy que autentique',
                $this->bind,
                self::MIN_SECRET_LENGTH,
                self::DEFAULT_BIND,
            ));
        }
    }

    /** @return list<string> */
    private static function splitServers(string $value): array
    {
        $servers = [];
        foreach (explode(',', $value) as $server) {
            $server = trim($server);
            if ($server !== '') {
                $servers[] = $server;
            }
        }

        return $servers;
    }

    private static function nullable(string $value): ?string
    {
        return trim($value) === '' ? null : $value;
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
