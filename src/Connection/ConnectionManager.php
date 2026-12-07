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
     * @var array <string, class-string<Connector>>|Null vom PluginFinder befüllt bei bedarf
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
            return $this -> offen[$name] ??= false;
    }

    /**
     * @param string $name
     * @return string
     */
    public function treiber(string $name): string
    {
        $c = $this->$treiber[$name]
            ?? throw new ConfigFehler(["Treiber \"$name\" konnte nicht gefunden werden"]);
            try {
                return $c;
            } catch (Throwable $e) {
                error_log("Treiber \"$name\" konnte nicht gefunden werden: " . $e->getMessage());
                throw new ConfigFehler($name);
            }
    }

    private function aufbauen(string $name)
    {
        $c = $this->verbindungen[$name]
            ?? throw new ConfigFehler(["Verbindung \"$name\" ist nicht konfiguriert."]);
            
        $klasse = $this->ersetzen[$c['treiber']]
            ?? $this->connectoren()[$c['treiber']]
            ?? throw new ConfigFehler(["Treiber \"{$c['treiber']}\" ist nicht verfügbar."]);
            
        try {
            return (new $klasse()) -> verbinden($c);
        } catch (Throwable $e) {
            error_log("Verbindung \"$name\" fehlgeschlagen: " . $e->getMassage());
            throw new VerbundungFehlgeschlagen($name);
        }
    }

    private function connectoren(): array
    {
        return $this->connectoren ??= $this->finder?->finden(__DIR__ . '/../Connector', Connector::class) ?? [];
    }


}
?>