<?php
declare(strict_types=1);

namespace Gateway\Driver;

use Gateway\Http\HttpFehler;
use Gateway\Query\Query;

/**
 * Abfragen an ein Backend, jeweils für EINE Ressource. Arbeitet mit echten Spaltennamen
 * und übersetzt seine Fehler in HttpFehler. Java-Vergleich: ein Repository in Spring Data.
 *
 * Zeile  = array<string, int|float|string|null>
 * Schema = array{quelle: string, pk: ?string, felder: array<string, array<string, mixed>>, beschreibung: ?string}
 */
interface Driver
{
    /**
     * Felder, Typen, Primärschlüssel, Verweise.
     *
     * @return array{quelle: string, pk: ?string, felder: array<string, array<string, mixed>>, beschreibung: ?string}
     */
    public function schema(): array;

    /**
     * Liste mit Filter, Sortierung und Seite.
     *
     * @return array{daten: list<array<string, mixed>>, gesamt: int}
     */
    public function find(Query $query): array;

    /**
     * null = gibt es nicht, auch bei einer ID mit falschem Typ.
     *
     * @return array<string, mixed>|null
     */
    public function get(string $id): ?array;

    /**
     * @param array<string, mixed> $zeile schon geprüft, echte Spaltennamen
     * @return array<string, mixed> der gespeicherte Datensatz mit neuer ID
     */
    public function create(array $zeile): array;

    /**
     * @param array<string, mixed> $zeile nur die Felder, die sich ändern
     * @return array<string, mixed> der Datensatz nach dem Ändern
     * @throws HttpFehler 404, wenn es die ID nicht gibt
     */
    public function update(string $id, array $zeile): array;

    /** false = gab es nicht. */
    public function delete(string $id): bool;

    /**
     * Anzahl der Datensätze mit genau diesen Werten (für die Verweis-Prüfung).
     *
     * @param array<string, mixed> $gleich Spalte → Wert
     */
    public function count(array $gleich): int;

    /**
     * Was kann das Backend? z. B. ['transaktionen' => true]. transaktion() kommt mit P3.
     *
     * @return array<string, bool>
     */
    public function faehigkeiten(): array;
}
