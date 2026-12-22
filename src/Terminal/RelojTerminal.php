<?php

declare(strict_types=1);

namespace OpenClockIn\Terminal;

use DateTimeImmutable;
use OpenClockIn\Instant;
use RuntimeException;

/**
 * El reloj del kiosko: la hora que se le pone a una marca cuando no hay red.
 *
 * La regla de la fracción VI es «la hora del último reloj de referencia sincronizado», y eso
 * es exactamente lo que hace esta clase:
 *
 *   ahora = referencia + (reloj_del_aparato_ahora − reloj_del_aparato_al_sincronizar)
 *
 * Es una corrección por **diferencia**, no por hora absoluta: si el aparato se desvía, la
 * marca sigue saliendo con la hora buena mientras el desvío no cambie. Y el desvío medido
 * (`desfaseSegundos()`) no se tira: se guarda con cada marca y acaba declarado en el registro.
 *
 * Si nunca se sincronizó, `ahora()` **no inventa**: lanza `SinReferenciaDeReloj` y quien
 * captura decide (se toma la hora del aparato tal cual y se declara que no hay referencia).
 *
 * El estado vive en un fichero del propio terminal (`reloj.json`): sobrevive a reinicios, que
 * es justo lo que hace falta después de un corte de energía.
 */
final class RelojTerminal
{
    public const FILE = 'reloj.json';

    public function __construct(
        private readonly string $path,
        private readonly RelojSistema $sistema,
    ) {
    }

    /** @return array{referencia: DateTimeImmutable, desfase_segundos: int, sincronizado_en: string}|null */
    public function estado(): ?array
    {
        if (! is_file($this->path)) {
            return null;
        }
        $crudo = file_get_contents($this->path);
        if ($crudo === false || trim($crudo) === '') {
            return null;
        }
        $datos = json_decode($crudo, true);
        if (! is_array($datos) || ! isset($datos['referencia'], $datos['sistema_en_sync'])) {
            return null;
        }

        return [
            'referencia' => Instant::fromCanonical((string) $datos['referencia']),
            'desfase_segundos' => (int) ($datos['desfase_segundos'] ?? 0),
            'sincronizado_en' => (string) ($datos['sincronizado_en'] ?? ''),
        ];
    }

    /** ¿Hay una referencia de reloj guardada de una sincronización anterior? */
    public function tieneReferencia(): bool
    {
        return $this->estado() !== null;
    }

    public function referencia(): ?DateTimeImmutable
    {
        return $this->estado()['referencia'] ?? null;
    }

    /** Desvío medido del reloj del aparato en la última sincronización (positivo = iba adelantado). */
    public function desfaseSegundos(): ?int
    {
        return $this->estado()['desfase_segundos'] ?? null;
    }

    /**
     * Sincroniza contra un instante de referencia (el que da el servidor).
     *
     * Devuelve el desvío medido: ése es el número que acabará en `punch_alternativo` y en el
     * documento exportado.
     *
     * @return array{desfase_segundos: int, referencia: string}
     */
    public function sincronizar(DateTimeImmutable $referencia): array
    {
        $ahoraDelAparato = $this->sistema->ahora();
        $desfase = $ahoraDelAparato->getTimestamp() - Instant::utc($referencia)->getTimestamp();

        $estado = [
            'referencia' => Instant::toCanonical($referencia),
            'sistema_en_sync' => Instant::toCanonical($ahoraDelAparato),
            'desfase_segundos' => $desfase,
            'sincronizado_en' => Instant::toCanonical(Instant::now()),
        ];

        $this->escribir($estado);

        return ['desfase_segundos' => $desfase, 'referencia' => $estado['referencia']];
    }

    /**
     * La hora que se le pone a la marca: referencia + tiempo transcurrido según el aparato.
     *
     * @throws SinReferenciaDeReloj si el terminal nunca se sincronizó
     */
    public function ahora(): DateTimeImmutable
    {
        $estado = $this->estado();
        if ($estado === null) {
            throw new SinReferenciaDeReloj(
                'el terminal no tiene ninguna referencia de reloj sincronizada: '
                . 'la marca se tomaría con la hora del aparato y sin poder declarar el desvío'
            );
        }

        $crudo = json_decode((string) file_get_contents($this->path), true);
        $sistemaEnSync = Instant::fromCanonical((string) $crudo['sistema_en_sync']);
        $transcurrido = $this->sistema->ahora()->getTimestamp() - $sistemaEnSync->getTimestamp();

        return $estado['referencia']->modify(sprintf('%+d seconds', $transcurrido));
    }

    /** @param array<string, mixed> $estado */
    private function escribir(array $estado): void
    {
        $directorio = dirname($this->path);
        if (! is_dir($directorio) && ! mkdir($directorio, 0o770, true) && ! is_dir($directorio)) {
            throw new RuntimeException('no se pudo crear el directorio del terminal: ' . $directorio);
        }

        // Escritura atómica: si se va la luz a mitad, el reloj anterior sigue entero.
        $temporal = $this->path . '.tmp';
        $json = json_encode($estado, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
        if (file_put_contents($temporal, $json) === false) {
            throw new RuntimeException('no se pudo escribir el reloj del terminal');
        }
        rename($temporal, $this->path);
    }
}
