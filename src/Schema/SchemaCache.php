<?php
declare(strict_types=1);

namespace Gateway\Schema;

/**
 * Hält das Schema aller Ressourcen in cache/schema.php. Ohne Cache liefen SHOW COLUMNS und die
 * INFORMATION_SCHEMA-Abfragen bei jedem Request. Neu einlesen: php bin/schema-aktualisieren.php
 *
 * Die Datei ist PHP (<?php return [...];), deshalb hält OPcache sie fertig im Speicher.
 * Achtung: OPcache merkt eine geänderte Datei erst nach opcache.revalidate_freq Sekunden (Standard 2).
 */
final class SchemaCache
{
    /** @var array<string, array{zeit: int, schema: array<string, mixed>}>|null null = noch nicht geladen */
    private ?array $alles = null;

    /**
     * @param string $datei   z. B. <projekt>/cache/schema.php
     * @param int    $maxAlter Sekunden, 0 = nie von selbst erneuern
     */
    public function __construct(
        private readonly string $datei,
        private readonly int $maxAlter,
    ) {
    }

    /**
     * Schema aus dem Cache. Fehlt es oder ist es zu alt: $lesen() aufrufen und speichern.
     * $lesen ist wie ein Supplier<Schema> in Java.
     *
     * @param string                              $schluessel ConnectionManager::schluessel() . '|' . quelle
     * @param callable(): array<string, mixed>     $lesen
     * @return array<string, mixed> Schema
     */
    public function holen(string $schluessel, callable $lesen): array
    {
        $alles   = $this->laden();
        $eintrag = $alles[$schluessel] ?? null;

        if ($eintrag !== null && ($this->maxAlter === 0 || time() - $eintrag['zeit'] < $this->maxAlter)) {
            return $eintrag['schema'];
        }

        $schema = $lesen();
        $alles[$schluessel] = ['zeit' => time(), 'schema' => $schema];
        $this->alles = $alles;
        $this->speichern($alles);

        return $schema;
    }

    /** Alles verwerfen, z. B. nach ALTER TABLE (bin/schema-aktualisieren.php). */
    public function leeren(): void
    {
        $this->alles = [];
        if (is_file($this->datei) && !@unlink($this->datei)) {
            error_log("Schema-Cache: $this->datei lässt sich nicht löschen.");
        }
    }

    /**
     * Die Cache-Datei einmal pro Request lesen.
     *
     * @return array<string, array{zeit: int, schema: array<string, mixed>}>
     */
    private function laden(): array
    {
        if ($this->alles !== null) {
            return $this->alles;
        }
        $inhalt = is_file($this->datei) ? @include $this->datei : [];

        return $this->alles = is_array($inhalt) ? $inhalt : [];
    }

    /**
     * Atomar speichern: erst eine Temp-Datei, dann rename(). Ein gleichzeitiger Request sieht
     * so entweder die alte oder die neue Datei, nie eine halbe. Geht das nicht: Warnung ins Log,
     * dann wird das Schema eben bei jedem Request neu gelesen.
     *
     * @param array<string, array{zeit: int, schema: array<string, mixed>}> $alles
     */
    private function speichern(array $alles): void
    {
        $ordner = dirname($this->datei);
        if (!is_dir($ordner) && !@mkdir($ordner, 0775, true) && !is_dir($ordner)) {
            error_log("Schema-Cache: Ordner $ordner lässt sich nicht anlegen.");
            return;
        }

        $temp = @tempnam($ordner, 'schema-');
        $text = "<?php\n// Erzeugt vom SchemaCache. Neu einlesen: php bin/schema-aktualisieren.php\nreturn "
              . var_export($alles, true) . ";\n";

        if ($temp === false || @file_put_contents($temp, $text) === false || !@rename($temp, $this->datei)) {
            if ($temp !== false && is_file($temp)) {
                @unlink($temp);
            }
            error_log("Schema-Cache: $this->datei lässt sich nicht schreiben.");
            return;
        }
        @chmod($this->datei, 0664);
        if (function_exists('opcache_invalidate')) {
            @opcache_invalidate($this->datei, true);
        }
    }
}
