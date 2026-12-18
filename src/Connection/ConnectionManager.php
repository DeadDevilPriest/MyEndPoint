<?php
declare(strict_types=1);

namespace Gateway\Connection;

use Gateway\Config\ConfigFehler;
use Gateway\Connector\Connector;
use Gateway\Plugin\PluginFinder;
use Throwable;

/**
 * Baut Verbindungen auf, erst wenn ein Treiber sie braucht, und höchstens eine pro Request
 * und Verbindungsname. Abfragen stellt er keine. Ersetzt db() und loginDb() aus api.php.
 */
final class ConnectionManager
{
    /** @var array<string, object> schon aufgebaute Verbindungen dieses Requests */
    private array $offen = [];

    /** @var array<string, class-string<Connector>>|null vom PluginFinder, erst bei Bedarf */
    private ?array $connectoren = null;

    /**
     * @param array<string, array<string, mixed>>    $verbindungen aus der Config (Name → Verbindungsconfig)
     * @param PluginFinder|null                      $finder       null = nur $ersetzen (P2 Schritt 1, Tests)
     * @param array<string, class-string<Connector>> $ersetzen     eigene Connectoren, haben Vorrang vor den gefundenen
     */
    public function __construct(
        private readonly array $verbindungen,
        private readonly ?PluginFinder $finder,
        private readonly array $ersetzen = [],
    ) {
    }

    /**
     * Die Verbindung (PDO, MongoDB\Database oder SplFileInfo). Beim ersten Aufruf aufbauen, danach wiederverwenden.
     *
     * @throws ConfigFehler             Name oder Treiber unbekannt
     * @throws VerbindungFehlgeschlagen Datenbank nicht erreichbar
     */
    public function get(string $name): object
    {
        return $this->offen[$name] ??= $this->aufbauen($name);
    }

    /** Ist die Verbindung konfiguriert? Baut nichts auf. */
    public function hat(string $name): bool
    {
        return array_key_exists($name, $this->verbindungen);
    }

    /** Der treiber aus der Config, z. B. 'pdo'. Für die DriverFactory, ohne Verbindung aufzubauen. */
    public function treiber(string $name): string
    {
        $treiber = $this->config($name)['treiber'] ?? null;

        return is_string($treiber) ? $treiber
            : throw new ConfigFehler("Verbindung \"$name\" hat keinen treiber.");
    }

    /**
     * Eindeutiger Name für Caches, OHNE Benutzer und Passwort:
     *   pdo|mysql:host=127.0.0.1;dbname=fahrzeugverwaltung
     *   mongo|mongodb://db1|fahrzeuge
     *   datei|C:/xampp/daten
     */
    public function schluessel(string $name): string
    {
        $c     = $this->config($name);
        $teile = [$this->treiber($name)];

        if (isset($c['dsn'])) {
            $teile[] = (string) $c['dsn'];
        }
        if (isset($c['uri'])) {
            // mongodb://anna:geheim@db1 → mongodb://db1
            $teile[] = (string) preg_replace('#^([a-z0-9+.-]+://)[^@/]*@#i', '$1', (string) $c['uri']);
        }
        if (isset($c['datenbank'])) {
            $teile[] = (string) $c['datenbank'];
        }
        if (isset($c['ordner'])) {
            $teile[] = str_replace('\\', '/', (string) $c['ordner']);
        }

        return implode('|', $teile);
    }

    /** Alle offenen Verbindungen verwerfen (Worker-Modus, Tests). PHP schließt sie, sobald niemand mehr darauf zeigt. */
    public function schliessen(): void
    {
        $this->offen = [];
    }

    /** @return array<string, mixed> */
    private function config(string $name): array
    {
        $config = $this->verbindungen[$name] ?? null;

        return is_array($config) ? $config
            : throw new ConfigFehler("Unbekannte Verbindung \"$name\". Vorhanden: "
                . implode(', ', array_keys($this->verbindungen)));
    }

    private function aufbauen(string $name): object
    {
        $c = $this->config($name);

        // 1. Gleiche Config schon offen (z. B. "login" ohne LOGIN_DB_NAME)? Dann mitbenutzen.
        foreach ($this->offen as $offenerName => $verbindung) {
            if ($this->verbindungen[$offenerName] === $c) {
                return $verbindung;
            }
        }

        // 2. Connector wählen: ersetzen vor gefunden
        $treiber = $this->treiber($name);
        $klasse  = $this->ersetzen[$treiber]
            ?? $this->connectoren()[$treiber]
            ?? throw new ConfigFehler("Unbekannter Treiber \"$treiber\" bei Verbindung \"$name\". Vorhanden: "
                . (implode(', ', array_keys($this->ersetzen + $this->connectoren())) ?: 'keiner')
                . '. Fehlt eine PHP-Extension? php bin/bausteine-aktualisieren.php zeigt den Grund.');

        // 3. Verbinden. Nur getMessage() loggen und die ursprüngliche Ausnahme NICHT weitergeben:
        //    In ihrem Stacktrace stünde das Passwort.
        try {
            return (new $klasse())->verbinden($c);
        } catch (Throwable $e) {
            error_log("Verbindung \"$name\": " . $e->getMessage());
            throw new VerbindungFehlgeschlagen($name);
        }
    }

    /**
     * Fragt den PluginFinder einmal. Ohne Finder gilt nur $ersetzen.
     *
     * @return array<string, class-string<Connector>>
     */
    private function connectoren(): array
    {
        return $this->connectoren ??= $this->finder?->finden(__DIR__ . '/../Connector', Connector::class) ?? [];
    }
}
