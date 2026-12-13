<?php

declare(strict_types=1);

/*
 * This file is part of OpenClockIn.
 * Copyright (C) 2026 Ixaya.
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OpenClockIn\Timestamp;

/**
 * TimeStampResp ::= SEQUENCE { status PKIStatusInfo, timeStampToken TimeStampToken OPTIONAL }
 * (RFC 3161 §2.4.2).
 *
 * Distingue concesión de rechazo sin lanzar excepción: un rechazo es una respuesta válida del
 * PSC y el operador necesita su failInfo para saber qué corregir. El token CMS se expone con
 * sus bytes intactos, porque NOM-151 A.4.1 exige conservarlo tal cual.
 */
final class TimeStampResponse
{
    private const OID_SIGNED_DATA = '1.2.840.113549.1.7.2';
    private const OID_TST_INFO = '1.2.840.113549.1.9.16.1.4';

    /**
     * @param list<string> $statusStrings
     * @param list<PkiFailureInfo> $failInfo
     */
    private function __construct(
        private readonly PkiStatus $status,
        private readonly array $statusStrings,
        private readonly array $failInfo,
        private readonly ?string $failInfoBits,
        private readonly ?string $tokenDer,
        private readonly ?TstInfo $tstInfo,
        private readonly string $raw,
    ) {
    }

    public static function fromDer(string $der): self
    {
        $reader = new DerReader($der);
        $sequence = $reader->readExpected(DerElement::TAG_SEQUENCE);

        if ($reader->hasMore()) {
            throw new TimestampException('Bytes sobrantes después del TimeStampResp');
        }

        $fields = $sequence->children();

        if (count($fields) < 1 || count($fields) > 2) {
            throw new TimestampException('TimeStampResp debe tener uno o dos campos');
        }

        [$status, $statusStrings, $failInfo, $failInfoBits] = self::parseStatusInfo($fields[0]);
        $tokenDer = null;
        $tstInfo = null;

        if (isset($fields[1])) {
            if ($fields[1]->tag() !== DerElement::TAG_SEQUENCE) {
                throw new TimestampException('timeStampToken debe ser un ContentInfo (SEQUENCE)');
            }

            $tokenDer = $fields[1]->raw();
            $tstInfo = TstInfo::fromDer(self::extractEncapsulatedTstInfo($tokenDer));
        }

        return new self($status, $statusStrings, $failInfo, $failInfoBits, $tokenDer, $tstInfo, $sequence->raw());
    }

    public function status(): PkiStatus
    {
        return $this->status;
    }

    public function isGranted(): bool
    {
        return $this->status->isGranted();
    }

    /**
     * @return list<string>
     */
    public function statusStrings(): array
    {
        return $this->statusStrings;
    }

    /**
     * @return list<PkiFailureInfo>
     */
    public function failInfo(): array
    {
        return $this->failInfo;
    }

    /**
     * @return list<string> nombres de los bits de failInfo activos, para mostrar en la UI
     */
    public function failInfoLabels(): array
    {
        return array_map(static fn (PkiFailureInfo $info): string => $info->label(), $this->failInfo);
    }

    public function failInfoBitString(): ?string
    {
        return $this->failInfoBits;
    }

    /**
     * TimeStampToken (CMS SignedData) exactamente como lo emitió el PSC.
     */
    public function tokenDer(): ?string
    {
        return $this->tokenDer;
    }

    public function token(): ?TstInfo
    {
        return $this->tstInfo;
    }

    /**
     * DER completo de la respuesta.
     */
    public function raw(): string
    {
        return $this->raw;
    }

    /**
     * @return array{0: PkiStatus, 1: list<string>, 2: list<PkiFailureInfo>, 3: ?string}
     */
    private static function parseStatusInfo(DerElement $element): array
    {
        if ($element->tag() !== DerElement::TAG_SEQUENCE) {
            throw new TimestampException('PKIStatusInfo debe ser una SEQUENCE');
        }

        $fields = $element->children();

        if ($fields === []) {
            throw new TimestampException('PKIStatusInfo sin estado');
        }

        $status = PkiStatus::fromInt($fields[0]->unsignedInteger());
        $statusStrings = [];
        $failInfo = [];
        $failInfoBits = null;

        for ($i = 1, $n = count($fields); $i < $n; $i++) {
            $field = $fields[$i];

            if ($field->tag() === DerElement::TAG_SEQUENCE) {
                foreach ($field->children() as $text) {
                    if ($text->tag() !== DerElement::TAG_UTF8_STRING) {
                        throw new TimestampException('PKIFreeText sólo admite UTF8String');
                    }

                    $statusStrings[] = $text->value();
                }

                continue;
            }

            if ($field->tag() === DerElement::TAG_BIT_STRING) {
                $failInfoBits = $field->value();
                $failInfo = self::mapFailureBits($failInfoBits);

                continue;
            }

            throw new TimestampException(sprintf(
                'Campo inesperado en PKIStatusInfo: 0x%02X',
                $field->tag(),
            ));
        }

        return [$status, $statusStrings, $failInfo, $failInfoBits];
    }

    /**
     * @return list<PkiFailureInfo>
     */
    private static function mapFailureBits(string $bitStringContent): array
    {
        $info = [];

        foreach (PkiFailureInfo::bitPositions($bitStringContent) as $position) {
            $case = PkiFailureInfo::tryFrom($position);

            if ($case !== null) {
                $info[] = $case;
            }
        }

        return $info;
    }

    /**
     * Recorre ContentInfo > SignedData > encapContentInfo y devuelve el der del TSTInfo.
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
}
