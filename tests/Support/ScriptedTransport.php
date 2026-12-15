<?php

declare(strict_types=1);

namespace OpenClockIn\Tests\Support;

use OpenClockIn\Seal\TimestampTransport;
use OpenClockIn\Seal\TransportException;

/**
 * Transporte de mentira para las pruebas: devuelve lo que se le diga, o falla cuando se le
 * diga, y apunta las peticiones que recibió.
 *
 * Es el doble de pruebas, así que en producción no existe: se declara test double para que
 * `PscConfig` lo rechace.
 */
final class ScriptedTransport implements TimestampTransport
{
    /** @var list<string> */
    public array $requests = [];

    private string $mode = 'bytes';

    private string $bytes = '';

    private ?TransportException $failure = null;

    /** @var (callable(string): string)|null */
    private $signer = null;

    public static function returning(string $bytes): self
    {
        $transport = new self();
        $transport->bytes = $bytes;

        return $transport;
    }

    public static function failing(string $message, bool $permanent = false): self
    {
        $transport = new self();
        $transport->mode = 'failure';
        $transport->failure = $permanent
            ? TransportException::permanent($message)
            : TransportException::transient($message);

        return $transport;
    }

    /** @param callable(string): string $signer */
    public static function signingWith(callable $signer): self
    {
        $transport = new self();
        $transport->mode = 'signer';
        $transport->signer = $signer;

        return $transport;
    }

    public function query(string $requestDer): string
    {
        $this->requests[] = $requestDer;

        if ($this->mode === 'failure' && $this->failure !== null) {
            throw $this->failure;
        }

        if ($this->mode === 'signer' && $this->signer !== null) {
            return ($this->signer)($requestDer);
        }

        return $this->bytes;
    }

    public function describe(): string
    {
        return 'transporte de pruebas';
    }

    public function isTestDouble(): bool
    {
        return true;
    }
}
