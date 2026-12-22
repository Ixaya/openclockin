<?php

declare(strict_types=1);

/*
 * This file is part of OpenClockIn.
 * Copyright (C) 2026 Ixaya.
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OpenClockIn\Seal;

use OpenClockIn\SealRecord;

/**
 * De dónde sale una constancia de tiempo.
 *
 * Existe porque «el PSC» no es uno: los doce prestadores acreditados por la Secretaría de
 * Economía hablan el mismo protocolo (RFC 3161), y mañana puede haber un anclaje público al
 * lado. Lo que el producto necesita de todos ellos es lo mismo y cabe en cuatro preguntas:
 * quién eres, con qué política sellas, con qué cadena se te verifica y dame el token de esta
 * huella.
 *
 * Lo que **no** entra aquí: la marca. Un proveedor sella una huella; a quién pertenece esa
 * huella es asunto del libro. El `punchUid` viaja sólo para que el sello sepa a qué marca
 * quedó atado; ningún proveedor lo interpreta ni lo manda fuera.
 *
 * La política y `certReq` no son parámetros de la llamada a propósito: son del proveedor
 * registrado (migración `0007`), no de quien llama. Si la política se pudiera pedir por
 * argumento, cualquiera podría sellar con un OID que no está en el registro y la fila del
 * sello diría una cosa y el token otra.
 */
interface SealingProvider
{
    /** Código del proveedor (`sealing_provider.code`), que se copia a cada sello emitido. */
    public function code(): string;

    /** Política que se pide (`reqPolicy`). Nula si el proveedor no tiene una declarada. */
    public function policyOid(): ?string;

    /**
     * Cadena de certificados (PEM) con la que se verifica la firma de este proveedor.
     *
     * Se devuelve para que el sello la guarde consigo: un sello emitido por A tiene que
     * seguir verificándose con la cadena de A aunque la instancia pase a sellar con B.
     */
    public function caChainPem(): ?string;

    /**
     * Pide el sello de una huella y comprueba que el token es de verdad el de esa huella.
     *
     * @param string $punchUid marca a la que quedará atada la constancia (no se envía)
     * @param string $recordHashHex SHA-256 de la marca, en hex minúsculas
     * @param string|null $nonce fijado sólo en pruebas; en producción es aleatorio
     */
    public function seal(string $punchUid, string $recordHashHex, ?string $nonce = null): SealOutcome;
}
