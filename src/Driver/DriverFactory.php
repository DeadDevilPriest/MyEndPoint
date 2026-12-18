<?php
declare(strict_types=1);

namespace Gateway\Driver;

use Gateway\Config\ConfigFehler;
use Gateway\Connection\ConnectionManager;
use Gateway\Schema\SchemaCache;

/**
 * Gibt den Treiber für eine Ressource zurück: "gib mir den Treiber für fahrzeuge",
 * nicht "baue die Verbindung auf". Eine Verbindung baut dabei niemand auf.
 * Ab P4 kommt ?CodecRegistry $codecs als vierter Konstruktor-Parameter dazu (für den FileDriver).
 */
final class DriverFactory
{
    /** Treiber fest eingetragen (KLASSENPLAN.md, Abschnitt 20). mongo und datei kommen mit P4. */
    public const TREIBER = [
        'pdo' => PdoDriver::class,
    ];

    /** @var array<string, Driver> '<ressource>|<verbindung>' → Treiber dieses Requests */
    private array $treiber = [];

    /**
     * @param array<string, array<string, mixed>> $ressourcen aus der Config (Name → Ressourcenconfig)
     */
    public function __construct(
        private readonly ConnectionManager $verbindungen,
        private readonly SchemaCache $schemaCache,
        private readonly array $ressourcen,
    ) {
    }

    /**
     * Treiber für eine Ressource, pro Request wiederverwendet.
     *
     * @param string|null $verbindung ersetzt die Verbindung der Ressource (eigene Datenbank pro Kunde, S3b)
     * @throws ConfigFehler unbekannte Ressource oder unbekannter Treiber
     */
    public function fuer(string $ressource, ?string $verbindung = null): Driver
    {
        $config = $this->ressourcen[$ressource]
            ?? throw new ConfigFehler("Unbekannte Ressource \"$ressource\".");
        $verbindung ??= (string) $config['verbindung'];

        return $this->treiber["$ressource|$verbindung"] ??= $this->erzeugen($ressource, $verbindung);
    }

    /** @return list<string> alle Ressourcennamen */
    public function ressourcen(): array
    {
        return array_map('strval', array_keys($this->ressourcen));
    }

    /**
     * Schema aller Ressourcen (Übersicht, Hilfe, OpenAPI, ReferenceChecker). Kommt meist aus dem Cache.
     *
     * @return array<string, array<string, mixed>> Ressource → Schema
     */
    public function schemaAlle(?string $verbindung = null): array
    {
        $alle = [];
        foreach ($this->ressourcen() as $ressource) {
            $alle[$ressource] = $this->fuer($ressource, $verbindung)->schema();
        }

        return $alle;
    }

    private function erzeugen(string $ressource, string $verbindung): Driver
    {
        $treiber = $this->verbindungen->treiber($verbindung);
        $klasse  = self::TREIBER[$treiber]
            ?? throw new ConfigFehler("Unbekannter Treiber \"$treiber\" bei Verbindung \"$verbindung\".");

        // Alle Ressourcen auf DERSELBEN Verbindung mit ihrer Tabelle, für Verweise und die Namensregel
        $eigene  = (string) $this->ressourcen[$ressource]['verbindung'];
        $quellen = [];
        foreach ($this->ressourcen as $name => $config) {
            if (($config['verbindung'] ?? null) === $eigene) {
                $quellen[(string) $name] = (string) $config['quelle'];
            }
        }

        return new $klasse($this->verbindungen, $verbindung, $ressource, $this->ressourcen[$ressource],
                           $quellen, $this->schemaCache);
    }
}
