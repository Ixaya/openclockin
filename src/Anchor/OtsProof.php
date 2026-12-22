<?php

declare(strict_types=1);

/*
 * This file is part of OpenClockIn.
 * Copyright (C) 2026 Ixaya.
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OpenClockIn\Anchor;

use RuntimeException;

/**
 * Una prueba de anclaje de OpenTimestamps (el fichero `.ots`), leída y escrita aquí.
 *
 * No hay dependencia nueva ni cliente externo: el formato es pequeño y está publicado, y esta
 * clase lo implementa entero —cabecera, árbol de operaciones y atestaciones— para que verificar
 * una prueba no exija instalar nada. Se contrasta con el cliente oficial `ots` (ver
 * `docs/ANCHORING.md`), que es el testigo independiente, no el motor.
 *
 * La forma del fichero, para quien lo lea por primera vez:
 *
 *     "\x00OpenTimestamps\x00\x00Proof\x00\xbf\x89\xe2\xe8\x84\xe8\x92\x94"   31 bytes de magia
 *     0x01                                                            versión mayor
 *     0x08                                                            la huella es SHA-256
 *     32 bytes                                                        la huella del documento
 *     árbol                                                           operaciones y atestaciones
 *
 * El árbol es una cadena de operaciones desde la huella hasta una atestación. Cada elemento va
 * precedido por `\xff` salvo el último; `\x00` introduce una atestación y cualquier otro byte es
 * una operación (`\xf0` añadir, `\xf1` anteponer, `\x08` sha256…) con su argumento delante si
 * lo lleva.
 *
 * De aquí sale lo que hace falta para lo importante: **la huella que viaja en la prueba es la
 * del documento y nada más**. No hay hueco en el formato para un nombre, un código de
 * trabajador o el contenido: si alguien quisiera publicarlos, tendría que anclarlos como
 * documento, y eso es otra cosa que este producto no hace.
 */
final class OtsProof
{
    public const MAGIC = "\x00OpenTimestamps\x00\x00Proof\x00\xbf\x89\xe2\xe8\x84\xe8\x92\x94";
    public const VERSION = 1;
    public const HASH_OP_SHA256 = "\x08";

    private const TAG_ATTESTATION = "\x00";
    private const TAG_CONTINUE = "\xff";
    private const MAX_DEPTH = 256;
    private const MAX_RESULT_LENGTH = 4096;
    private const MAX_PAYLOAD_LENGTH = 4096;

    /** 8 bytes: la atestación de bloque de Bitcoin (`BITCOIN_TAG`). */
    public const ATTESTATION_BITCOIN = "\x05\x88\x96\x0d\x73\xd7\x19\x01";

    /** 8 bytes: la atestación de un calendario, todavía sin bloque (URI del calendario dentro). */
    public const ATTESTATION_PENDING = "\x83\xdf\xe3\x0d\x2e\xf9\x0c\x8e";

    /** @var array{ops: array<string, array{tag: string, arg: string|null, child: array}>, att: array<string, array{tag: string, payload: string}>} */
    private array $root;

    private function __construct(private readonly string $digest, array $root)
    {
        $this->root = $root;
    }

    /** Una prueba vacía: sólo la huella, sin ninguna atestación todavía. */
    public static function forDigest(string $digestRaw): self
    {
        if (strlen($digestRaw) !== 32) {
            throw new RuntimeException('la huella a anclar tiene que ser un SHA-256 de 32 bytes');
        }

        return new self($digestRaw, self::emptyNode());
    }

    /**
     * Lee un fichero `.ots`. Valida la cabecera, la longitud de la huella y que no sobre ni
     * falte un byte: una prueba recortada se detecta aquí, no al verificar.
     */
    public static function parse(string $bytes): self
    {
        $reader = new OtsReader($bytes);

        if ($reader->bytes(strlen(self::MAGIC)) !== self::MAGIC) {
            throw new RuntimeException('el fichero no es una prueba de OpenTimestamps (magia distinta)');
        }

        $version = ord($reader->bytes(1));
        if ($version !== self::VERSION) {
            throw new RuntimeException(sprintf(
                'versión de prueba no soportada: %d (esta implementación lee la %d)',
                $version,
                self::VERSION,
            ));
        }

        $hashOp = $reader->bytes(1);
        if ($hashOp !== self::HASH_OP_SHA256) {
            throw new RuntimeException(sprintf(
                'la prueba usa una huella que no es SHA-256 (0x%s); este producto ancla SHA-256',
                bin2hex($hashOp),
            ));
        }

        $digest = $reader->bytes(32);
        $root = self::parseNode($reader, 0);
        $reader->assertEof();

        return new self($digest, $root);
    }

    public function toBytes(): string
    {
        return self::MAGIC . chr(self::VERSION) . self::HASH_OP_SHA256 . $this->digest . self::serialiseNode($this->root);
    }

    public function digestHex(): string
    {
        return bin2hex($this->digest);
    }

    public function digestRaw(): string
    {
        return $this->digest;
    }

    /** ¿La prueba ancla la huella que se le pasa? Se compara en tiempo constante. */
    public function anchors(string $digestRaw): bool
    {
        return hash_equals($this->digest, $digestRaw);
    }

    /**
     * Funde otra prueba de la MISMA huella (otro calendario). Las ramas se unen por la
     * operación: dos calendarios que devuelven el mismo camino comparten nodo y no se
     * duplica nada.
     */
    public function merge(self $other): void
    {
        if (! $this->anchors($other->digest)) {
            throw new RuntimeException('no se pueden fundir pruebas de huellas distintas');
        }

        self::mergeNodes($this->root, $other->root);
    }

    /**
     * Funde en el árbol lo que devuelve un calendario al preguntar por un compromiso ya
     * registrado (`GET /timestamp/<hex>`). La respuesta es un árbol cuya raíz es el mensaje que
     * se preguntó, así que se pega en el nodo que llega a ese mensaje.
     */
    public function mergeResponse(string $commitmentHex, string $responseBytes): bool
    {
        $subtree = self::parseNode(new OtsReader($responseBytes), 0);

        $merged = false;
        $this->walkByReference(
            $this->root,
            $this->digest,
            static function (array &$node, string $message) use ($commitmentHex, $subtree, &$merged): bool {
                if (bin2hex($message) !== $commitmentHex) {
                    return false;
                }

                self::mergeNodes($node, $subtree);
                $merged = true;

                return true;
            },
        );

        return $merged;
    }

    /**
     * Todas las atestaciones de la prueba, con el camino de operaciones que lleva hasta cada una.
     * El `message` es lo que la atestación compromete: la URI del calendario en una pendiente y
     * la raíz de merkle del bloque en la de Bitcoin.
     *
     * @return list<array{
     *     type: string, message: string, path: list<string>,
     *     uri?: string, height?: int, attests?: string
     * }>
     */
    public function attestations(): array
    {
        $found = [];
        self::collect($this->root, $this->digest, [], $found);

        return $found;
    }

    /** Los compromisos pendientes, que son los que se le preguntan al calendario al mejorar. */
    public function pendingCommitments(): array
    {
        $pending = [];
        foreach ($this->attestations() as $attestation) {
            if ($attestation['type'] === 'pending' && isset($attestation['uri'])) {
                $pending[] = ['uri' => $attestation['uri'], 'commitment' => $attestation['message'], 'path' => $attestation['path']];
            }
        }

        return $pending;
    }

    public function hasBitcoinAttestation(): bool
    {
        foreach ($this->attestations() as $attestation) {
            if ($attestation['type'] === 'bitcoin') {
                return true;
            }
        }

        return false;
    }

    /**
     * El árbol en texto, como lo imprime `ots info`. Va al informe de verificación: es lo que
     * enseña que la prueba es una cadena de hashes y no lleva nada más dentro.
     */
    public function describe(): string
    {
        $lines = [sprintf('huella sha256: %s', $this->digestHex())];
        self::describeNode($this->root, $this->digest, 1, $lines);

        return implode("\n", $lines);
    }

    // ------------------------------------------------------------------ lectura/escritura

    /** @return array{ops: array<string, array{tag: string, arg: string|null, child: array}>, att: array<string, array{tag: string, payload: string}>} */
    private static function emptyNode(): array
    {
        return ['ops' => [], 'att' => []];
    }

    /**
     * Un nodo del árbol: elementos sueltos hasta que uno deja de venir precedido de `\xff`.
     *
     * @return array{ops: array<string, array{tag: string, arg: string|null, child: array}>, att: array<string, array{tag: string, payload: string}>}
     */
    private static function parseNode(OtsReader $reader, int $depth): array
    {
        if ($depth > self::MAX_DEPTH) {
            throw new RuntimeException('la prueba anida demasiado (¿un fichero malicioso?)');
        }

        $node = self::emptyNode();
        $tag = $reader->bytes(1);

        while ($tag === self::TAG_CONTINUE) {
            self::parseItem($reader, $node, $reader->bytes(1), $depth);
            $tag = $reader->bytes(1);
        }

        self::parseItem($reader, $node, $tag, $depth);

        return $node;
    }

    /**
     * @param array{ops: array<string, array{tag: string, arg: string|null, child: array}>, att: array<string, array{tag: string, payload: string}>} $node
     */
    private static function parseItem(OtsReader $reader, array &$node, string $tag, int $depth): void
    {
        if ($tag === self::TAG_ATTESTATION) {
            $attestationTag = $reader->bytes(8);
            $payload = $reader->varbytes(self::MAX_PAYLOAD_LENGTH);
            $node['att'][bin2hex($attestationTag) . ':' . bin2hex($payload)] = ['tag' => $attestationTag, 'payload' => $payload];

            return;
        }

        $arg = self::isBinaryOp($tag) ? $reader->varbytes(self::MAX_RESULT_LENGTH, 1) : null;
        if (! self::isKnownOp($tag)) {
            throw new RuntimeException(sprintf(
                'la prueba usa una operación que esta implementación no conoce (0x%s); no se puede verificar y no se da por buena',
                bin2hex($tag),
            ));
        }

        $node['ops'][bin2hex($tag) . ':' . ($arg === null ? '' : bin2hex($arg))] = [
            'tag' => $tag,
            'arg' => $arg,
            'child' => self::parseNode($reader, $depth + 1),
        ];
    }

    /**
     * @param array{ops: array<string, array{tag: string, arg: string|null, child: array}>, att: array<string, array{tag: string, payload: string}>} $node
     */
    private static function serialiseNode(array $node): string
    {
        $attestations = array_values($node['att']);
        usort($attestations, static fn (array $a, array $b): int => [$a['tag'], $a['payload']] <=> [$b['tag'], $b['payload']]);

        $ops = array_values($node['ops']);
        usort($ops, static fn (array $a, array $b): int => [$a['tag'], (string) $a['arg']] <=> [$b['tag'], (string) $b['arg']]);

        if ($attestations === [] && $ops === []) {
            throw new RuntimeException('un nodo vacío no se puede serializar: una prueba tiene que acabar en una atestación');
        }

        $out = '';

        if (count($attestations) > 1) {
            foreach (array_slice($attestations, 0, -1) as $attestation) {
                $out .= self::TAG_CONTINUE . self::TAG_ATTESTATION . self::serialiseAttestation($attestation);
            }
        }

        if ($ops === []) {
            $out .= self::TAG_ATTESTATION . self::serialiseAttestation($attestations[count($attestations) - 1]);
        } else {
            if ($attestations !== []) {
                $out .= self::TAG_CONTINUE . self::TAG_ATTESTATION . self::serialiseAttestation($attestations[count($attestations) - 1]);
            }

            foreach (array_slice($ops, 0, -1) as $op) {
                $out .= self::TAG_CONTINUE . self::serialiseOp($op) . self::serialiseNode($op['child']);
            }

            $last = $ops[count($ops) - 1];
            $out .= self::serialiseOp($last) . self::serialiseNode($last['child']);
        }

        return $out;
    }

    /** @param array{tag: string, payload: string} $attestation */
    private static function serialiseAttestation(array $attestation): string
    {
        return $attestation['tag'] . self::varbytes($attestation['payload']);
    }

    /** @param array{tag: string, arg: string|null, child: array} $op */
    private static function serialiseOp(array $op): string
    {
        return $op['tag'] . ($op['arg'] === null ? '' : self::varbytes($op['arg']));
    }

    private static function varbytes(string $bytes): string
    {
        return self::varuint(strlen($bytes)) . $bytes;
    }

    private static function varuint(int $value): string
    {
        $out = '';
        do {
            $byte = $value & 0x7f;
            $value >>= 7;
            $out .= chr($value > 0 ? $byte | 0x80 : $byte);
        } while ($value > 0);

        return $out;
    }

    // ---------------------------------------------------------------- operaciones y caminos

    private static function isBinaryOp(string $tag): bool
    {
        return in_array($tag, ["\xf0", "\xf1"], true);
    }

    private static function isKnownOp(string $tag): bool
    {
        // sha1, ripemd160, sha256, append, prepend, reverse, hexlify. Keccak y demás no.
        return in_array($tag, ["\x02", "\x03", "\x08", "\xf0", "\xf1", "\xf2", "\xf3"], true);
    }

    private static function applyOp(string $tag, ?string $arg, string $message): string
    {
        $result = match ($tag) {
            "\x08" => hash('sha256', $message, true),
            "\x02" => sha1($message, true),
            "\x03" => hash('ripemd160', $message, true),
            "\xf0" => $message . (string) $arg,
            "\xf1" => (string) $arg . $message,
            "\xf2" => strrev($message),
            "\xf3" => bin2hex($message),
            default => throw new RuntimeException('operación desconocida en la prueba: 0x' . bin2hex($tag)),
        };

        if (strlen($result) > self::MAX_RESULT_LENGTH) {
            throw new RuntimeException('el resultado de una operación de la prueba es demasiado largo');
        }

        return $result;
    }

    private static function formatOp(string $tag, ?string $arg): string
    {
        $name = match ($tag) {
            "\x08" => 'sha256',
            "\x02" => 'sha1',
            "\x03" => 'ripemd160',
            "\xf0" => 'append',
            "\xf1" => 'prepend',
            "\xf2" => 'reverse',
            "\xf3" => 'hexlify',
            default => 'op' . bin2hex($tag),
        };

        return $arg === null ? $name : $name . ' ' . bin2hex($arg);
    }

    /**
     * @param array{ops: array<string, array{tag: string, arg: string|null, child: array}>, att: array<string, array{tag: string, payload: string}>} $node
     * @param list<string> $path
     * @param list<array{type: string, message: string, path: list<string>, uri?: string, height?: int, attests?: string}> $found
     */
    private static function collect(array $node, string $message, array $path, array &$found): void
    {
        foreach ($node['att'] as $attestation) {
            $found[] = self::describeAttestation($attestation['tag'], $attestation['payload'], $message, $path);
        }

        foreach ($node['ops'] as $op) {
            self::collect(
                $op['child'],
                self::applyOp($op['tag'], $op['arg'], $message),
                [...$path, self::formatOp($op['tag'], $op['arg'])],
                $found,
            );
        }
    }

    /**
     * @param list<string> $path
     *
     * @return array{type: string, message: string, path: list<string>, uri?: string, height?: int, attests?: string}
     */
    private static function describeAttestation(string $tag, string $payload, string $message, array $path): array
    {
        if ($tag === self::ATTESTATION_PENDING) {
            $reader = new OtsReader($payload);
            $uri = $reader->varbytes(1000);
            $reader->assertEof();

            return [
                'type' => 'pending',
                'message' => bin2hex($message),
                'path' => $path,
                'uri' => $uri,
                'attests' => 'el calendario aceptó la huella; todavía no hay bloque que la respalde',
            ];
        }

        if ($tag === self::ATTESTATION_BITCOIN) {
            $reader = new OtsReader($payload);
            $height = $reader->varuint();
            $reader->assertEof();

            return [
                'type' => 'bitcoin',
                'message' => bin2hex($message),
                'path' => $path,
                'height' => $height,
                'attests' => 'la huella está en la raíz de merkle del bloque ' . $height . ' de Bitcoin',
            ];
        }

        return [
            'type' => 'unknown',
            'message' => bin2hex($message),
            'path' => $path,
            'attests' => 'atestación de tipo 0x' . bin2hex($tag) . ' (esta implementación no la interpreta)',
        ];
    }

    private static function describeNode(array $node, string $message, int $depth, array &$lines): void
    {
        $indent = str_repeat('  ', $depth);

        foreach ($node['att'] as $attestation) {
            $described = self::describeAttestation($attestation['tag'], $attestation['payload'], $message, []);
            $lines[] = $indent . '→ ' . $described['attests']
                . (isset($described['uri']) ? ' (' . $described['uri'] . ')' : '');
        }

        foreach ($node['ops'] as $op) {
            $result = self::applyOp($op['tag'], $op['arg'], $message);
            $lines[] = $indent . '· ' . self::formatOp($op['tag'], $op['arg']) . ' → ' . bin2hex($result);
            self::describeNode($op['child'], $result, $depth + 1, $lines);
        }
    }

    /**
     * Recorre el árbol dejando que el visitante toque el nodo **por referencia** y pare la
     * búsqueda devolviendo `true`. Hace falta para pegar una mejora en el nodo que llega a un
     * compromiso concreto.
     */
    private function walkByReference(array &$node, string $message, callable $visit): bool
    {
        if ($visit($node, $message)) {
            return true;
        }

        foreach (array_keys($node['ops']) as $key) {
            $op = &$node['ops'][$key];
            $childMessage = self::applyOp($op['tag'], $op['arg'], $message);
            $found = $this->walkByReference($op['child'], $childMessage, $visit);
            unset($op);

            if ($found) {
                return true;
            }
        }

        return false;
    }

    /** @param array{ops: array<string, mixed>, att: array<string, mixed>} $target */
    private static function mergeNodes(array &$target, array $source): void
    {
        foreach ($source['att'] as $key => $attestation) {
            if (! isset($target['att'][$key])) {
                $target['att'][$key] = $attestation;
            }
        }

        foreach (array_keys($source['ops']) as $key) {
            if (isset($target['ops'][$key])) {
                self::mergeNodes($target['ops'][$key]['child'], $source['ops'][$key]['child']);

                continue;
            }

            $target['ops'][$key] = $source['ops'][$key];
        }
    }
}
