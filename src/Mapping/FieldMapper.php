<?php
declare(strict_types=1);

namespace Gateway\Mapping;

use Gateway\Http\HttpFehler;
use InvalidArgumentException;

/**
 * Übersetzt zwischen API-Namen und Spalten und prüft jede Eingabe gegen das Schema.
 * Alle Fehler einer Eingabe werden gesammelt und zusammen gemeldet.
 *
 * In P2 sind API-Name und Spalte gleich (nur Groß-/Kleinschreibung egal). Umbenennen, Aliase,
 * versteckte und nurLesen-/nurSchreiben-Felder kommen mit P3 über $feldConfig.
 */
final class FieldMapper
{
    /** @var array<string, array<string, mixed>> Spalte → Feldinfo */
    private readonly array $felder;

    /**
     * @param array{quelle: string, pk: ?string, felder: array<string, array<string, mixed>>, beschreibung: ?string} $schema
     * @param array<string, array<string, mixed>> $feldConfig ressourcen.<name>.felder (ab P3)
     */
    public function __construct(
        private readonly array $schema,
        private readonly array $feldConfig = [],
    ) {
        $this->felder = $schema['felder'];
    }

    /**
     * Ungeprüfte Eingabe → Zeile mit echten Spaltennamen und umgewandelten Werten.
     * Verweise prüft danach der ReferenceChecker.
     *
     * @param array<string, mixed> $daten
     * @param bool                 $neu   true beim Anlegen (Pflichtfelder müssen da sein)
     * @return array<string, int|float|string|null>
     * @throws HttpFehler 400 "Ungültige Eingaben." mit allen Meldungen
     */
    public function eingabe(array $daten, bool $neu): array
    {
        $zeile     = [];
        $fehler    = [];
        $unbekannt = false;
        $gemeldet  = [];   // Felder mit eigener Meldung – nicht zusätzlich als "fehlt" melden

        foreach (self::ohneSteuerfelder($daten) as $name => $wert) {
            $name   = (string) $name;
            $spalte = $this->spalte($name);
            if ($spalte === null) {
                $fehler[]  = "Unbekanntes Feld \"$name\".";
                $unbekannt = true;
                continue;
            }
            $feld = $this->felder[$spalte];
            if (!$neu && $feld['pk']) {
                $fehler[] = "Der Primärschlüssel \"$spalte\" kann nicht geändert werden.";
                continue;
            }
            if (is_array($wert)) {
                $fehler[] = "Feld \"$spalte\" muss ein einzelner Wert sein, keine Liste.";
                $gemeldet[$spalte] = true;
                continue;
            }
            if (is_string($wert)) {
                $wert = trim($wert);                     // Texte werden getrimmt
            }
            if ($wert === '' && $feld['null']) {
                $wert = null;                            // leeres Formularfeld → NULL
            }

            // Typ prüfen und umwandeln, z. B. "4,2" → 4.2, "ja" → 1, "24.12.2026" → "2026-12-24".
            // Ein leeres Pflichtfeld meldet weiter unten die Pflichtfeld-Prüfung.
            if ($wert !== null && !($wert === '' && $feld['pflicht'])) {
                try {
                    $wert = TypeCaster::cast($wert, $feld);
                } catch (InvalidArgumentException $e) {
                    $fehler[] = "Feld \"$spalte\": " . $e->getMessage() . '.';
                    $gemeldet[$spalte] = true;
                    continue;
                }
            }
            $zeile[$spalte] = $wert;
        }

        // Pflichtfelder: beim Anlegen müssen sie da sein, beim Ändern dürfen sie nicht geleert werden
        foreach ($this->felder as $spalte => $feld) {
            if (!$feld['pflicht'] || isset($gemeldet[$spalte])) {
                continue;
            }
            $vorhanden = array_key_exists($spalte, $zeile);
            $leer      = $vorhanden && ($zeile[$spalte] === null || $zeile[$spalte] === '');
            if (($neu && !$vorhanden) || $leer) {
                $fehler[] = "Pflichtfeld \"$spalte\" fehlt.";
            }
        }

        if ($unbekannt) {
            $fehler[] = 'Erlaubte Felder: ' . implode(', ', array_keys($this->felder));
        }
        if ($fehler !== []) {
            throw new HttpFehler(400, 'Ungültige Eingaben.', $fehler);
        }

        return $zeile;
    }

    /**
     * Spalten → API-Namen, versteckte und nurSchreiben-Felder entfernen (P3). In P2 unverändert.
     *
     * @param array<string, mixed> $zeile
     * @return array<string, mixed>
     */
    public function ausgabe(array $zeile): array
    {
        return $zeile;
    }

    /** API-Name → echte Spalte, Groß-/Kleinschreibung egal: 'fahrzeug_name' → 'Fahrzeug_Name'. null = unbekannt */
    public function spalte(string $name): ?string
    {
        if (isset($this->felder[$name])) {
            return $name;
        }
        foreach (array_keys($this->felder) as $spalte) {
            if (strcasecmp((string) $spalte, $name) === 0) {
                return (string) $spalte;
            }
        }

        return null;
    }

    /**
     * Einen einzelnen Filterwert prüfen wie ein Eingabefeld.
     *
     * @throws InvalidArgumentException 'Filter "Leistung": ganze Zahl von 0 bis 65535 erwartet.'
     */
    public function filterWert(string $spalte, mixed $wert): int|float|string|null
    {
        if (is_string($wert)) {
            $wert = trim($wert);
        }
        try {
            return TypeCaster::cast($wert, $this->felder[$spalte]);
        } catch (InvalidArgumentException $e) {
            throw new InvalidArgumentException("Filter \"$spalte\": " . $e->getMessage() . '.', 0, $e);
        }
    }

    /**
     * Sichtbare Felder unter ihren API-Namen (Übersicht, Hilfe, OpenAPI).
     *
     * @return array<string, array<string, mixed>>
     */
    public function felder(): array
    {
        return $this->felder;
    }

    /** API-Name des Primärschlüssels (für Location), z. B. 'FID'. */
    public function pk(): ?string
    {
        return $this->schema['pk'];
    }

    /**
     * Entfernt Steuerfelder: _method, operation und alles, was mit _ beginnt.
     *
     * @param array<array-key, mixed> $daten
     * @return array<array-key, mixed>
     */
    public static function ohneSteuerfelder(array $daten): array
    {
        return array_filter(
            $daten,
            fn($schluessel): bool => !str_starts_with((string) $schluessel, '_') && $schluessel !== 'operation',
            ARRAY_FILTER_USE_KEY
        );
    }
}
