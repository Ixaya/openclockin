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
     * Nombres cortos de los atributos de un `Name` (RFC 5280 §4.1.2.4): openssl usa los
     * mismos al imprimir `DirName:`. Un OID que no esté aquí se muestra punteado.
     */
    private const ATRIBUTOS = [
        '2.5.4.3' => 'CN',
        '2.5.4.4' => 'SN',
        '2.5.4.5' => 'serialNumber',
        '2.5.4.6' => 'C',
        '2.5.4.7' => 'L',
        '2.5.4.8' => 'ST',
        '2.5.4.9' => 'street',
        '2.5.4.10' => 'O',
        '2.5.4.11' => 'OU',
        '2.5.4.12' => 'title',
        '2.5.4.15' => 'businessCategory',
        '2.5.4.17' => 'postalCode',
        '2.5.4.42' => 'GN',
        '2.5.4.97' => 'organizationIdentifier',
        '1.2.840.113549.1.9.1' => 'emailAddress',
        '0.9.2342.19200300.100.1.1' => 'UID',
        '0.9.2342.19200300.100.1.25' => 'DC',
    ];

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
        private readonly ?string $tsaSubject,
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
        $tsaSubject = null;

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

            // `tsa [0] GeneralName`: quién emitió la constancia. Se guarda en `seal.tsa_subject`
            // para que la evidencia diga de qué TSA es el token sin tener que abrirlo a mano.
            if ($field->tag() === 0xA0) {
                $tsaSubject = self::generalNameLabel($field);
            }
            // accuracy y ordering se aceptan y se ignoran sin romper.
        }

        return new self($version, $policy, $messageImprint, $serialNumber, $genTime, $extensions, $nonce, $tsaSubject, $sequence->raw());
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
     * Etiqueta del firmante (TSA) que trae el `tsa [0] GeneralName`, en la forma en que la
     * imprime openssl (`DirName:/C=MX/O=…/CN=…`, `URI:…`), o null si el token no lo trae.
     *
     * Es un metadato de evidencia, no una verificación: que el token diga quién es su TSA no
     * sustituye a `openssl ts -verify`.
     */
    public function tsaSubject(): ?string
    {
        return $this->tsaSubject;
    }

    /**
     * DER del TSTInfo tal como venía encapsulado.
     */
    public function raw(): string
    {
        return $this->raw;
    }

    /**
     * Etiqueta legible de un `tsa [0] GeneralName` (RFC 5280 §4.2.1.6).
     *
     * El TSTInfo de RFC 3161 viene con etiquetas implícitas, pero un CHOICE no se puede
     * etiquetar así: en la práctica el campo llega como `[0] { [4] { Name } }`. Se aceptan
     * las dos formas que se ven en tokens reales: con el `[4]` dentro y con el `Name` directo.
     * Un GeneralName que no se sabe leer no rompe la lectura del token: devuelve null.
     */
    private static function generalNameLabel(DerElement $tsa): ?string
    {
        $partes = $tsa->children();

        if (count($partes) !== 1) {
            return null;
        }

        $nombre = $partes[0];

        if ($nombre->contextNumber() === 4 || $nombre->tag() === DerElement::TAG_SEQUENCE) {
            $secuencia = $nombre->tag() === DerElement::TAG_SEQUENCE
                ? $nombre
                : (count($nombre->children()) === 1 ? $nombre->children()[0] : null);

            return $secuencia === null ? null : 'DirName:' . self::rdnSequence($secuencia);
        }

        return match ($nombre->contextNumber()) {
            0 => 'otherName:0x' . bin2hex($nombre->value()),
            1 => 'RFC822:' . self::texto($nombre->value()),
            2 => 'DNS:' . self::texto($nombre->value()),
            6 => 'URI:' . self::texto($nombre->value()),
            7 => 'IP:' . self::ipAddress($nombre->value()),
            8 => 'registeredID:' . self::oidOf($nombre->value()),
            default => null,
        };
    }

    /**
     * `Name` (RDNSequence) → `/C=MX/O=…/CN=…`, igual que lo imprime openssl en `TSA: DirName:`.
     */
    private static function rdnSequence(DerElement $secuencia): string
    {
        $texto = '';

        if ($secuencia->tag() !== DerElement::TAG_SEQUENCE) {
            return $texto;
        }

        foreach ($secuencia->children() as $rdn) {
            if ($rdn->tag() !== DerElement::TAG_SET) {
                continue;
            }

            foreach ($rdn->children() as $atributo) {
                $partes = $atributo->children();

                if (count($partes) !== 2 || $partes[0]->tag() !== DerElement::TAG_OID) {
                    continue;
                }

                $oid = $partes[0]->asOid();
                $texto .= '/' . (self::ATRIBUTOS[$oid] ?? $oid) . '=' . self::valorDeNombre($partes[1]);
            }
        }

        return $texto;
    }

    /**
     * Valor de un AttributeValue. Un texto que no es UTF-8 o que trae controles se devuelve en
     * hex: es preferible una etiqueta fea a una columna que se corta al pintarse.
     */
    private static function valorDeNombre(DerElement $valor): string
    {
        $texto = $valor->value();

        // BMPString (UTF-16BE) es el único tipo de esta lista que no es ASCII/UTF-8 de suyo.
        if ($valor->tag() === 0x1E) {
            $convertido = \function_exists('iconv') ? @iconv('UTF-16BE', 'UTF-8', $texto) : false;

            if ($convertido === false) {
                return '0x' . bin2hex($texto);
            }

            $texto = $convertido;
        }

        if (preg_match('//u', $texto) !== 1 || preg_match('/[\x00-\x1F\x7F]/', $texto) === 1) {
            return '0x' . bin2hex($valor->value());
        }

        // Los dos caracteres que estructuran la etiqueta se escapan, como hace openssl.
        return str_replace(['\\', '/'], ['\\\\', '\\/'], $texto);
    }

    /** Texto de un GeneralName de tipo cadena (rfc822Name, dNSName, URI). */
    private static function texto(string $bytes): string
    {
        if (preg_match('//u', $bytes) !== 1 || preg_match('/[\x00-\x1F\x7F]/', $bytes) === 1) {
            return '0x' . bin2hex($bytes);
        }

        return $bytes;
    }

    /** iPAddress [7]: 4 octetos IPv4 o 16 IPv6; otra cosa, en hex. */
    private static function ipAddress(string $bytes): string
    {
        $leida = \strlen($bytes) === 4 || \strlen($bytes) === 16 ? @inet_ntop($bytes) : false;

        return $leida === false ? '0x' . bin2hex($bytes) : $leida;
    }

    /** registeredID [8]: el contenido de un OBJECT IDENTIFIER sin su etiqueta. */
    private static function oidOf(string $bytes): string
    {
        try {
            return Oid::decode($bytes);
        } catch (TimestampException) {
            return '0x' . bin2hex($bytes);
        }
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
