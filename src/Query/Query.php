<?php
declare(strict_types=1);

namespace Gateway\Query;

/**
 * Eine Listenabfrage, unabhängig vom Backend. Werteobjekt: alles schon geprüft.
 *
 * @phpstan-type Bedingung array{feld: string, op: string, wert: int|float|string|null|list<int|float|string|null>}
 * @phpstan-type Sortierung array{feld: string, absteigend: bool}
 */
final class Query
{
    /**
     * @param list<array{feld: string, op: string, wert: mixed}> $filter Felder als echte Spalten, Werte umgewandelt
     * @param list<array{feld: string, absteigend: bool}>        $sort
     * @param int                                                $limit  1 bis limitMaximum
     * @param int                                                $offset ab 0
     * @param list<string>|null                                  $felder nur diese Felder (?fields=, P3). null = alle
     */
    public function __construct(
        public readonly array $filter = [],
        public readonly array $sort = [],
        public readonly int $limit = 100,
        public readonly int $offset = 0,
        public readonly ?array $felder = null,
    ) {
    }

    /**
     * Seitenangaben für die Antwort. $gesamt kennt erst der Treiber nach der Abfrage.
     *
     * @return array{gesamt: int, limit: int, offset: int}
     */
    public function seite(int $gesamt): array
    {
        return ['gesamt' => $gesamt, 'limit' => $this->limit, 'offset' => $this->offset];
    }
}
