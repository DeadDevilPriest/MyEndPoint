<?php
declare(strict_types=1);

namespace Gateway\Plugin;

use ReflectionClass;
use Throwable;

/**
 * Findet Bausteine (Connectoren, Codecs, Wächter), indem er einen Ordner durchsucht.
 * Neue Datei in den Ordner legen, fertig: Es gibt keine Liste, die man pflegen muss.
 *
 * Ähnlich wie das Component-Scanning in Spring, nur einfacher: Gesucht wird nach dem Dateinamen
 * (…Connector.php), geprüft wird mit Reflection, und das Ergebnis sind Klassen-NAMEN, keine Objekte.
 *
 * Das Ergebnis steht in cache/bausteine-<md5>.php, eine Datei pro Interface.
 *   automatischSuchen = true  (Entwicklung): neu suchen, sobald sich im Ordner etwas ändert
 *   automatischSuchen = false (Produktion):  nur auf Befehl, php bin/bausteine-aktualisieren.php
 */
final class PluginFinder
{
    /** @var array<string, array<string, class-string>> schon gelesene Ergebnisse dieses Requests */
    private array $gelesen = [];

    /**
     * @param string $cacheOrdner       z. B. <projekt>/cache
     * @param bool   $automatischSuchen Entwicklung: true, Produktion: false
     */
    public function __construct(
        private readonly string $cacheOrdner,
        private readonly bool $automatischSuchen,
    ) {
    }

    /**
     * Typ → Klasse, z. B. ['pdo' => 'Gateway\Connector\PdoConnector']. Aus dem Cache oder neu gesucht.
     *
     * @template T of object
     * @param string          $ordner    z. B. <projekt>/src/Connector
     * @param class-string<T> $interface z. B. Connector::class
     * @return array<string, class-string<T>>
     */
    public function finden(string $ordner, string $interface): array
    {
        if (isset($this->gelesen[$interface])) {
            return $this->gelesen[$interface];
        }

        $datei = $this->cacheDatei($interface);
        if (is_file($datei) && $this->cacheAktuell($datei, $ordner)) {
            $inhalt = @include $datei;
            if (is_array($inhalt)) {
                return $this->gelesen[$interface] = $inhalt;
            }
        }

        if (!$this->automatischSuchen) {
            error_log("PluginFinder: Cache für $interface fehlt. Bitte php bin/bausteine-aktualisieren.php aufrufen.");
        }

        return $this->neuSuchen($ordner, $interface);
    }

    /**
     * Sucht immer und schreibt den Cache. Für bin/bausteine-aktualisieren.php.
     *
     * @template T of object
     * @param class-string<T> $interface
     * @return array<string, class-string<T>>
     */
    public function neuSuchen(string $ordner, string $interface): array
    {
        $gefunden = $this->suchen($ordner, $interface)['gefunden'];
        $this->cacheSchreiben($this->cacheDatei($interface), $gefunden);

        return $this->gelesen[$interface] = $gefunden;
    }

    /**
     * Sucht, gibt aber nur die Meldungen zurück: doppelter typ(), Datei ohne gültigen Baustein,
     * fehlende Abhängigkeit. Für bin/config-pruefen.php und bin/bausteine-aktualisieren.php.
     *
     * @param class-string $interface
     * @return list<string>
     */
    public function pruefen(string $ordner, string $interface): array
    {
        return $this->suchen($ordner, $interface)['meldungen'];
    }

    /**
     * Die eigentliche Suche.
     *
     * @param class-string $interface
     * @return array{gefunden: array<string, class-string>, meldungen: list<string>}
     */
    private function suchen(string $ordner, string $interface): array
    {
        // 1. Endung = kurzer Name des Interfaces, Namespace = der des Interfaces
        //    Gateway\Connector\Connector → *Connector.php im Namespace Gateway\Connector
        $teil      = strrpos($interface, '\\');
        $namespace = $teil === false ? '' : substr($interface, 0, $teil + 1);
        $endung    = $teil === false ? $interface : substr($interface, $teil + 1);

        $dateien = glob(rtrim($ordner, '/\\') . "/*$endung.php") ?: [];
        sort($dateien);   // alphabetisch, damit bei doppeltem typ() immer dieselbe Klasse gewinnt

        $gefunden  = [];
        $meldungen = [];

        foreach ($dateien as $datei) {
            $name   = basename($datei);
            $klasse = $namespace . basename($datei, '.php');
            if (strcasecmp($klasse, $interface) === 0) {
                continue;   // Connector.php ist das Interface selbst
            }

            // 2. Laden über den Autoloader. Leere Datei oder falscher Klassenname → false.
            //    Ein Syntaxfehler in der Datei wirft einen ParseError, der darf die API nicht anhalten.
            try {
                if (!class_exists($klasse)) {
                    $meldungen[] = "$name enthält keine Klasse $klasse.";
                    continue;
                }
            } catch (Throwable $e) {
                $meldungen[] = "$name lässt sich nicht laden: " . $e->getMessage();
                continue;
            }

            // 3. Reflection: instanziierbar (nicht abstrakt) und setzt das Interface um?
            $info = new ReflectionClass($klasse);
            if (!$info->isInstantiable()) {
                $meldungen[] = "$name: $klasse ist abstrakt oder hat keinen öffentlichen Konstruktor.";
                continue;
            }
            if (!$info->implementsInterface($interface)) {
                $meldungen[] = "$name: $klasse setzt $endung nicht um.";
                continue;
            }

            // 4. typ() und verfuegbar() sind statisch: an der Klasse fragen, kein Objekt nötig
            try {
                $typ = $klasse::typ();
                if (!$klasse::verfuegbar()) {
                    $meldungen[] = "$name: Typ \"$typ\" nicht verfügbar, Abhängigkeit fehlt (z. B. eine PHP-Extension).";
                    continue;
                }
            } catch (Throwable $e) {
                $meldungen[] = "$name: typ() oder verfuegbar() wirft " . $e->getMessage();
                continue;
            }

            // 5. Doppelter Typ: die alphabetisch erste Datei gewinnt
            if (isset($gefunden[$typ])) {
                $meldungen[] = "$name: Typ \"$typ\" gibt es schon ({$gefunden[$typ]}), $klasse wird nicht benutzt.";
                continue;
            }
            $gefunden[$typ] = $klasse;
        }

        return ['gefunden' => $gefunden, 'meldungen' => $meldungen];
    }

    /** cache/bausteine-<md5 des Interface-Namens>.php, eine Datei pro Interface. */
    private function cacheDatei(string $interface): string
    {
        return rtrim($this->cacheOrdner, '/\\') . '/bausteine-' . md5($interface) . '.php';
    }

    /**
     * Darf der Cache benutzt werden?
     * Produktion: immer, solange es ihn gibt. Entwicklung: nur, wenn er neuer ist als der Ordner und jede Datei darin.
     * Die Zeit des Ordners ändert sich, wenn eine Datei hinzukommt, gelöscht oder umbenannt wird.
     * Die Zeit einer Datei ändert sich, wenn man sie bearbeitet (z. B. typ() ändert).
     */
    private function cacheAktuell(string $datei, string $ordner): bool
    {
        if (!$this->automatischSuchen) {
            return true;
        }

        $cacheZeit = (int) @filemtime($datei);
        $zeiten    = array_map(fn(string $d): int => (int) @filemtime($d), glob(rtrim($ordner, '/\\') . '/*.php') ?: []);
        $zeiten[]  = (int) @filemtime($ordner);

        // Echt größer: Wurde der Ordner in derselben Sekunde geändert, in der der Cache entstand, lieber neu suchen.
        return $cacheZeit > max($zeiten);
    }

    /**
     * Atomar speichern: erst eine Temp-Datei, dann rename(). Ein gleichzeitiger Request sieht so
     * entweder die alte oder die neue Datei, nie eine halbe. Geht das nicht: Warnung ins Log,
     * dann wird eben bei jedem Request gesucht.
     *
     * @param array<string, class-string> $daten
     */
    private function cacheSchreiben(string $datei, array $daten): void
    {
        $ordner = dirname($datei);
        if (!is_dir($ordner) && !@mkdir($ordner, 0775, true) && !is_dir($ordner)) {
            error_log("PluginFinder: Ordner $ordner lässt sich nicht anlegen.");
            return;
        }

        $temp = @tempnam($ordner, 'bausteine-');
        $text = "<?php\n// Erzeugt vom PluginFinder. Neu suchen: php bin/bausteine-aktualisieren.php\nreturn "
              . var_export($daten, true) . ";\n";

        if ($temp === false || @file_put_contents($temp, $text) === false || !@rename($temp, $datei)) {
            if ($temp !== false && is_file($temp)) {
                @unlink($temp);
            }
            error_log("PluginFinder: $datei lässt sich nicht schreiben.");
            return;
        }
        @chmod($datei, 0664);
        if (function_exists('opcache_invalidate')) {
            @opcache_invalidate($datei, true);
        }
    }
}
