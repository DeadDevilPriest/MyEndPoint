<?php
declare(strict_types=1);

namespace Gateway\Mapping;

use Gateway\Driver\DriverFactory;
use Gateway\Http\HttpFehler;

/**
 * Prüft Verweise beim Speichern und Löschen. Fragt dafür den Treiber der Zielressource
 * (Driver::count()) statt direkt per SQL, deshalb geht das mit jedem Backend.
 */
final class ReferenceChecker
{
    public function __construct(private readonly DriverFactory $treiber)
    {
    }

    /**
     * Gibt es zu jedem Verweis den Ziel-Eintrag? z. B. FTID 3 in fahrzeugtypen.
     *
     * @param array<string, mixed> $zeile echte Spaltennamen, schon umgewandelt
     * @throws HttpFehler 400 "Ungültige Eingaben." mit allen fehlenden Verweisen
     */
    public function beimSpeichern(string $ressource, array $zeile, ?string $verbindung = null): void
    {
        $felder = $this->treiber->fuer($ressource, $verbindung)->schema()['felder'];
        $fehler = [];

        foreach ($zeile as $spalte => $wert) {
            $verweis = $felder[$spalte]['verweis'] ?? null;
            if ($verweis === null || $wert === null || $wert === '') {
                continue;
            }
            $anzahl = $this->treiber->fuer($verweis['ressource'], $verbindung)->count([$verweis['spalte'] => $wert]);
            if ($anzahl === 0) {
                $fehler[] = "Feld \"$spalte\": Eintrag \"$wert\" gibt es in \"{$verweis['ressource']}\" nicht.";
            }
        }

        if ($fehler !== []) {
            throw new HttpFehler(400, 'Ungültige Eingaben.', $fehler);
        }
    }

    /**
     * Wird der Datensatz noch verwendet? z. B. ein Fahrzeugtyp, den noch Fahrzeuge haben.
     *
     * @param array<string, mixed> $zeile der Datensatz, der gelöscht werden soll
     * @throws HttpFehler 409 beim ersten Treffer
     */
    public function beimLoeschen(string $ressource, array $zeile, ?string $verbindung = null): void
    {
        foreach ($this->verweiseAuf($ressource, $verbindung) as $v) {
            $anzahl = $this->treiber->fuer($v['ressource'], $verbindung)->count([$v['spalte'] => $zeile[$v['ziel']] ?? null]);
            if ($anzahl > 0) {
                throw new HttpFehler(409, "Der Datensatz wird noch in \"{$v['ressource']}\" verwendet "
                    . "(Spalte {$v['spalte']}, Anzahl: $anzahl).");
            }
        }
    }

    /**
     * Alle Felder anderer Ressourcen, die auf diese verweisen.
     * fahrzeugtypen → [['ressource' => 'fahrzeuge', 'spalte' => 'FTID', 'ziel' => 'FTID']]
     *
     * @return list<array{ressource: string, spalte: string, ziel: string}>
     */
    private function verweiseAuf(string $ressource, ?string $verbindung): array
    {
        $treffer = [];
        foreach ($this->treiber->schemaAlle($verbindung) as $andere => $schema) {
            foreach ($schema['felder'] as $spalte => $feld) {
                if (($feld['verweis']['ressource'] ?? null) === $ressource) {
                    $treffer[] = ['ressource' => $andere, 'spalte' => (string) $spalte, 'ziel' => $feld['verweis']['spalte']];
                }
            }
        }

        return $treffer;
    }
}
