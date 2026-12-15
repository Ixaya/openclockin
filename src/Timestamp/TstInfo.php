<?php

declare(strict_types=1);

/*
 * This file is part of OpenClockIn.
 * Copyright (C) 2026 Ixaya.
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OpenClockIn\Timestamp;

/**
 * TSTInfo ::= SEQUENCE {
 *   version INTEGER { v1(1) },
 *   policy TSAPolicyId,
 *   messageImprint MessageImprint,
 *   serialNumber INTEGER,
 *   genTime GeneralizedTime,
 *   accuracy Accuracy OPTIONAL, ordering BOOLEAN DEFAULT FALSE, nonce INTEGER OPTIONAL,
 *   tsa [0] GeneralName OPTIONAL, extensions [1] IMPLICIT Extensions OPTIONAL }
 *
 * RFC 3161 §2.4.2. Los cinco primeros campos son los que NOM-151 A.4.2 obliga a poder mostrar
 * por cada sello; las extensiones (A.7) se conservan sin interpretar.
 */
final class TstInfo
{
    public const VERSION = 1;

    private const OID_SIGNED_DATA = '1.2.840.113549.1.7.2';
    private const OID_TST_INFO = '1.2.840.113549.1.9.16.1.4';

    /**
     * @param list<TstInfoExtension> $extensions
     */
    private function __construct(
        private readonly int $version,
        private readonly string $policy,
        private readonly MessageImprint $messageImprint,
        private readonly string $serialNumber,
        private readonly \DateTimeImmutable $genTime,
        private readonly array $extensions,
        private readonly ?string $nonce,
        private readonly string $raw,
    ) {
    }

    public static function fromDer(string $der): self
    {
        $reader = new DerReader($der);
        $sequence = $reader->readExpected(DerElement::TAG_SEQUENCE);

        if ($reader->hasMore()) {
            throw new TimestampException('Bytes sobrantes después del TSTInfo');
        }

        $fields = $sequence->children();

        if (count($fields) < 5) {
            throw new TimestampException('TSTInfo con menos de los cinco campos obligatorios');
        }

        $version = $fields[0]->unsignedInteger();

        if ($version !== self::VERSION) {
            throw new TimestampException(sprintf('Versión de TSTInfo no soportada: %d', $version));
        }

        $policy = $fields[1]->asOid();
        $messageImprint = MessageImprint::fromElement($fields[2]);

        if ($fields[3]->tag() !== DerElement::TAG_INTEGER) {
            throw new TimestampException('serialNumber debe ser INTEGER');
        }

        $serialNumber = self::binaryToDecimal(DerElement::magnitude($fields[3]->value()));
        $genTime = self::parseGeneralizedTime($fields[4]);
        $extensions = [];
        $nonce = null;

        for ($i = 5, $n = count($fields); $i < $n; $i++) {
            $field = $fields[$i];

            if ($field->tag() === 0xA1) {
                foreach ($field->children() as $extensionElement) {
                    $extensions[] = TstInfoExtension::fromElement($extensionElement);
                }

                continue;
            }

            // El nonce es lo único de la cola opcional que este producto necesita: sirve para
            // atar la respuesta a la petición (RFC 3161 §2.4.2) y sin él una respuesta vieja
            // del mismo PSC podría colarse como si fuera de este intento.
            if ($field->tag() === DerElement::TAG_INTEGER) {
                $nonce = self::binaryToDecimal(DerElement::magnitude($field->value()));
            }
            // accuracy, ordering y tsa no se exponen: se aceptan y se ignoran sin romper.
        }

        return new self($version, $policy, $messageImprint, $serialNumber, $genTime, $extensions, $nonce, $sequence->raw());
    }

    /**
     * TSTInfo a partir de un TimeStampToken CMS (ContentInfo > SignedData > encapContentInfo).
     *
     * El registro guarda el token tal cual llegó y, por separado, los metadatos que el
     * documento de evidencia muestra (política, serial, genTime). Leerlos **del token** es lo
     * que permite comprobar que las columnas no mienten: la firma no cubre las columnas.
     */
    public static function fromTimestampToken(string $cmsDer): self
    {
        return self::fromDer(self::extractEncapsulatedTstInfo($cmsDer));
    }

    public function version(): int
    {
        return $this->version;
    }

    public function policy(): string
    {
        return $this->policy;
    }

    public function messageImprint(): MessageImprint
    {
        return $this->messageImprint;
    }

    /**
     * serialNumber como cadena decimal: puede no caber en un int de PHP.
     */
    public function serialNumber(): string
    {
        return $this->serialNumber;
    }

    public function genTime(): \DateTimeImmutable
    {
        return $this->genTime;
    }

    /**
     * @return list<TstInfoExtension>
     */
    public function extensions(): array
    {
        return $this->extensions;
    }

    public function extension(string $oid): ?TstInfoExtension
    {
        foreach ($this->extensions as $extension) {
            if ($extension->oid() === $oid) {
                return $extension;
            }
        }

        return null;
    }

    /**
     * Nonce que el PSC devolvió, si lo devolvió, como cadena decimal.
     *
     * Devolverlo permite al cliente comprobar que la respuesta contesta a *su* petición y no
     * a otra del mismo PSC con la misma huella.
     */
    public function nonce(): ?string
    {
        return $this->nonce;
    }

    /**
     * DER del TSTInfo tal como venía encapsulado.
     */
    public function raw(): string
    {
        return $this->raw;
    }

    /**
     * Recorre ContentInfo > SignedData > encapContentInfo y devuelve el DER del TSTInfo.
     */
    private static function extractEncapsulatedTstInfo(string $cmsDer): string
    {
        $contentInfo = (new DerReader($cmsDer))->readExpected(DerElement::TAG_SEQUENCE);
        $contentInfoFields = $contentInfo->children();

        if (count($contentInfoFields) !== 2) {
            throw new TimestampException('ContentInfo debe tener contentType y content');
        }

        if ($contentInfoFields[0]->asOid() !== self::OID_SIGNED_DATA) {
            throw new TimestampException('El token no es un CMS SignedData');
        }

        $explicit = $contentInfoFields[1];

        if ($explicit->contextNumber() !== 0) {
            throw new TimestampException('ContentInfo sin contenido [0]');
        }

        $signedDataFields = $explicit->children();

        if (count($signedDataFields) !== 1) {
            throw new TimestampException('Contenido [0] del ContentInfo malformado');
        }

        $signedData = $signedDataFields[0];

        if ($signedData->tag() !== DerElement::TAG_SEQUENCE) {
            throw new TimestampException('SignedData debe ser una SEQUENCE');
        }

        $signedDataChildren = $signedData->children();

        if (count($signedDataChildren) < 3) {
            throw new TimestampException('SignedData incompleto');
        }

        $encapContentInfo = $signedDataChildren[2];

        if ($encapContentInfo->tag() !== DerElement::TAG_SEQUENCE) {
            throw new TimestampException('encapContentInfo debe ser una SEQUENCE');
        }

        $encapFields = $encapContentInfo->children();

        if (count($encapFields) !== 2) {
            throw new TimestampException('encapContentInfo sin contenido encapsulado');
        }

        if ($encapFields[0]->asOid() !== self::OID_TST_INFO) {
            throw new TimestampException('El contenido encapsulado no es un TSTInfo');
        }

        $wrapper = $encapFields[1];

        if ($wrapper->contextNumber() !== 0) {
            throw new TimestampException('eContent debe venir en [0]');
        }

        $inner = $wrapper->children();

        if (count($inner) !== 1 || $inner[0]->tag() !== DerElement::TAG_OCTET_STRING) {
            throw new TimestampException('eContent debe ser un OCTET STRING');
        }

        return $inner[0]->value();
    }

    private static function parseGeneralizedTime(DerElement $element): \DateTimeImmutable
    {
        if ($element->tag() !== DerElement::TAG_GENERALIZED_TIME) {
            throw new TimestampException('genTime debe ser GeneralizedTime');
        }

        $value = $element->value();

        if (preg_match('/^(\d{4})(\d{2})(\d{2})(\d{2})(\d{2})(\d{2})(?:[.,]\d+)?(Z|[+-]\d{4})$/', $value, $parts) !== 1) {
            throw new TimestampException(sprintf('genTime no interpretable: "%s"', $value));
        }

        $utc = new \DateTimeZone('UTC');
        $digits = $parts[1] . $parts[2] . $parts[3] . $parts[4] . $parts[5] . $parts[6];

        $time = $parts[7] === 'Z'
            ? \DateTimeImmutable::createFromFormat('YmdHis', $digits, $utc)
            : \DateTimeImmutable::createFromFormat('YmdHisO', $digits . $parts[7]);

        $errors = \DateTimeImmutable::getLastErrors();

        if (
            $time === false
            || ($errors !== false && ($errors['warning_count'] > 0 || $errors['error_count'] > 0))
        ) {
            // PHP "arregla" fechas imposibles (30 de febrero -> 2 de marzo): eso sería otra hora.
            throw new TimestampException(sprintf('genTime inválido: "%s"', $value));
        }

        return $time->setTimezone($utc);
    }

    private static function binaryToDecimal(string $magnitude): string
    {
        $digits = '0';

        for ($i = 0, $n = strlen($magnitude); $i < $n; $i++) {
            $carry = ord($magnitude[$i]);
            $result = '';

            for ($j = strlen($digits) - 1; $j >= 0; $j--) {
                $current = (int) $digits[$j] * 256 + $carry;
                $result = (string) ($current % 10) . $result;
                $carry = intdiv($current, 10);
            }

            while ($carry > 0) {
                $result = (string) ($carry % 10) . $result;
                $carry = intdiv($carry, 10);
            }

            $digits = ltrim($result, '0');

            if ($digits === '') {
                $digits = '0';
            }
        }

        return $digits;
    }
}
