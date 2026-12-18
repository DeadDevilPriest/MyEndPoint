<?php
declare(strict_types=1);

namespace Gateway\Connection;

use Gateway\Config\ConfigFehler;
use Gateway\Connector\Connector;
use Gateway\Plugin\PluginFinder;
use Throwable;

final class ConnectionManager
{
    //Arrays
    /**@var array<string, object> schon aufgebaute Verbundungen*/
    private array $offen = [];

    /**
     * @var array <string, class-string<Connector>>|null vom PluginFinder befüllt bei bedarf
     */
    private ?array $connector = null;
    /**
     * @param array<string, array<string, mixed>>    $verbindungen aus der Config (Name → Verbindungsconfig)
     * @param array<string, class-string<Connector>> $ersetzen     eigene Connectoren, haben Vorrang vor den gefundenen
     */

    public function __construct(
        private array $verbindungen,
        private ?PluginFinder $finder,
        private array $ersetzen = [],
    ){}

    public function get(string $name): object
    {
        return $this -> offen[$name] ??= $this->aufbauen($name);
    }

    /**
     * @param string $name zur Prüfung
     * @return bool als Antwort
     * Methode prüft ob die Verbindung konfiguriert ist oder nicht
     */
    public function hat(string $name): bool
    {
        return array_key_exists($name, $this -> verbindungen);
    }

    /**
     * @param string $name
     * @return string
     */
    public function treiber(string $name): string
    {
        $c = $this->verbindungen[$name]['treiber']
            ?? throw new ConfigFehler("Treiber \"$name\" konnte nicht gefunden werden");
        return $c;
    }

    private function aufbauen(string $name) : object
    {
        $c = $this->verbindungen[$name]
            ?? throw new ConfigFehler("Verbindung \"$name\" ist nicht konfiguriert.");
            
        $klasse = $this->ersetzen[$c['treiber']]
            ?? $this->connectoren()[$c['treiber']]
            ?? throw new ConfigFehler("Treiber \"{$c['treiber']}\" ist nicht verfügbar.");
            
        try {
            return (new $klasse()) -> verbinden($c);
        } catch (Throwable $e) {
            error_log("Verbindung \"$name\" fehlgeschlagen: " . $e->getMessage());
            throw new VerbindungFehlgeschlagen($name);
        }
    }

    private function connectoren(): array
    {
        return $this->connector ??= $this->finder?->finden(__DIR__ . '/../Connector', Connector::class) ?? [];
    }


}