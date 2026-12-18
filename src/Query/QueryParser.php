<?php
declare(strict_types=1);

namespace Gateway\Query;

use Gateway\Http\HttpFehler;
use Gateway\Mapping\FieldMapper;
use InvalidArgumentException;

/**
 * Macht aus den URL-Parametern eine Query. Alle Fehler werden gesammelt und zusammen gemeldet.
 *
 *   ?FTID=3                          → Filter FTID eq 3
 *   ?fahrzeug_name=VW*               → Filter Fahrzeug_Name like 'VW*'
 *   ?sort=-Leistung&limit=2&offset=4 → Leistung absteigend, limit 2, offset 4
 */
final class QueryParser
{
    /** Steuerparameter. Alles andere (außer Namen mit _ am Anfang) ist ein Filter. */
    public const STEUER = ['limit', 'offset', 'sort', 'fields', 'format'];

    public function __construct(
        private readonly int $limitStandard,
        private readonly int $limitMaximum,
    ) {
    }

    /**
     * @param array<string, mixed> $parameter URL-Parameter (und bei GET die Formularfelder)
     * @throws HttpFehler 400 "Ungültige Parameter." mit allen Meldungen
     */
    public function parse(array $parameter, FieldMapper $mapper): Query
    {
        $fehler = [];
        $limit  = $this->limitStandard;
        $offset = 0;
        $sort   = $parameter['sort'] ?? '';

        try {
            $limit = $this->zahl($parameter['limit'] ?? $this->limitStandard, 1, $this->limitMaximum, 'limit');
        } catch (InvalidArgumentException $e) {
            $fehler[] = $e->getMessage();
        }
        try {
            $offset = $this->zahl($parameter['offset'] ?? 0, 0, PHP_INT_MAX, 'offset');
        } catch (InvalidArgumentException $e) {
            $fehler[] = $e->getMessage();
        }
        if (!is_string($sort)) {
            $fehler[] = 'sort muss ein Text sein, z. B. sort=name,-leistung';
            $sort     = '';
        }

        // Filter: alles außer den Steuerparametern und Namen mit _ am Anfang
        $filter = [];
        foreach ($parameter as $name => $wert) {
            $name = (string) $name;
            if (in_array($name, self::STEUER, true) || str_starts_with($name, '_')) {
                continue;
            }
            try {
                $bedingung = $this->bedingung($name, $wert, $mapper);
                if ($bedingung !== null) {
                    $filter[] = $bedingung;
                }
            } catch (InvalidArgumentException $e) {
                $fehler[] = $e->getMessage();
            }
        }

        $sortierung = $this->sortierung($sort, $mapper, $fehler);

        if ($fehler !== []) {
            throw new HttpFehler(400, 'Ungültige Parameter.', $fehler);
        }

        return new Query($filter, $sortierung, $limit, $offset);
    }

    /**
     * limit und offset prüfen: '20' geht, '20.5', 'abc' und '' nicht.
     *
     * @throws InvalidArgumentException mit fertiger Meldung
     */
    private function zahl(mixed $wert, int $min, int $max, string $name): int
    {
        $zahl = filter_var($wert, FILTER_VALIDATE_INT, ['options' => ['min_range' => $min, 'max_range' => $max]]);
        if ($zahl === false) {
            throw new InvalidArgumentException($max === PHP_INT_MAX
                ? "$name muss eine ganze Zahl ab $min sein."
                : "$name muss eine ganze Zahl von $min bis $max sein.");
        }

        return $zahl;
    }

    /**
     * 'Marke,-Leistung' → Marke aufsteigend, Leistung absteigend. Unbekannte Namen landen in $fehler.
     *
     * @param list<string> $fehler wird ergänzt (Übergabe per Referenz)
     * @return list<array{feld: string, absteigend: bool}>
     */
    private function sortierung(string $sort, FieldMapper $mapper, array &$fehler): array
    {
        $ergebnis = [];
        foreach (explode(',', $sort) as $teil) {
            $teil = trim($teil);
            $name = ltrim($teil, '-');
            if ($name === '') {
                continue;
            }
            $spalte = $mapper->spalte($name);
            if ($spalte === null) {
                $fehler[] = "Unbekannte Sortierspalte \"$name\".";
                continue;
            }
            $ergebnis[] = ['feld' => $spalte, 'absteigend' => str_starts_with($teil, '-')];
        }

        return $ergebnis;
    }

    /**
     * Ein Filter. null = leerer Wert, also kein Filter (leeres Formularfeld).
     *
     * @return array{feld: string, op: string, wert: mixed}|null
     * @throws InvalidArgumentException mit fertiger Meldung
     */
    private function bedingung(string $feld, mixed $wert, FieldMapper $mapper): ?array
    {
        $spalte = $mapper->spalte($feld);
        if ($spalte === null) {
            throw new InvalidArgumentException("Unbekannter Filter \"$feld\". Erlaubt: "
                . implode(', ', array_keys($mapper->felder())));
        }
        // P3: ?Leistung[gt]=100 kommt als ['gt' => '100'] an und wird zu op gt
        if (!is_scalar($wert) && $wert !== null) {
            throw new InvalidArgumentException("Filter \"$spalte\" muss ein einzelner Wert sein.");
        }

        $wert = is_bool($wert) ? (string) (int) $wert : trim((string) $wert);
        if ($wert === '') {
            return null;
        }
        // * ist der Platzhalter. Der Wert bleibt Text: '11*' ist keine Zahl
        if (str_contains($wert, '*')) {
            return ['feld' => $spalte, 'op' => 'like', 'wert' => $wert];
        }

        return ['feld' => $spalte, 'op' => 'eq', 'wert' => $mapper->filterWert($spalte, $wert)];
    }
}
