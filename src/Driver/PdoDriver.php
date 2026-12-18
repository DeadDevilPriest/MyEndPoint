<?php
declare(strict_types=1);

namespace Gateway\Driver;

use Gateway\Connection\ConnectionManager;
use Gateway\Http\HttpFehler;
use Gateway\Mapping\TypeCaster;
use Gateway\Query\Query;
use Gateway\Schema\SchemaCache;
use InvalidArgumentException;
use LogicException;
use PDO;
use PDOException;
use PDOStatement;
use Throwable;

/**
 * Alles SQL für MariaDB und MySQL. Werte gehen nur über Prepared Statements (?),
 * Tabellen- und Spaltennamen kommen nur aus Config und Schema und stehen in Backticks.
 */
final class PdoDriver implements Driver
{
    /** MySQL-Fehlercode → [HTTP-Status, Meldung]. Zweites Netz hinter FieldMapper und ReferenceChecker. */
    public const FEHLER = [
        1048 => [400, 'Ein Pflichtfeld ist leer.'],
        1062 => [409, 'Ein Datensatz mit diesem Wert existiert bereits.'],
        1264 => [400, 'Eine Zahl liegt außerhalb des erlaubten Bereichs.'],
        1265 => [400, 'Ein Wert passt nicht zum Spaltentyp.'],
        1292 => [400, 'Ein Datum oder eine Uhrzeit ist ungültig.'],
        1366 => [400, 'Ein Wert passt nicht zum Spaltentyp.'],
        1406 => [400, 'Ein Text ist zu lang.'],
        1451 => [409, 'Der Datensatz wird noch von einer anderen Tabelle verwendet.'],
        1452 => [400, 'Ein Verweis zeigt auf einen Datensatz, den es nicht gibt.'],
    ];

    private readonly string $quelle;

    /**
     * @param ConnectionManager     $verbindungen die Verbindung wird erst beim ersten Zugriff aufgebaut
     * @param string                $verbindung   Name der Verbindung
     * @param string                $ressource    Name der Ressource, z. B. 'fahrzeuge'
     * @param array<string, mixed>  $config       Ressourcenconfig (verbindung, quelle, …)
     * @param array<string, string> $quellen      Ressource → Tabelle, alle Ressourcen dieser Verbindung
     * @param SchemaCache           $cache
     */
    public function __construct(
        private readonly ConnectionManager $verbindungen,
        private readonly string $verbindung,
        private readonly string $ressource,
        array $config,
        private readonly array $quellen,
        private readonly SchemaCache $cache,
    ) {
        $this->quelle = (string) $config['quelle'];
    }

    public function schema(): array
    {
        return $this->cache->holen(
            $this->verbindungen->schluessel($this->verbindung) . '|' . $this->quelle,
            fn(): array => $this->schemaLesen(),
        );
    }

    public function find(Query $query): array
    {
        $werte = [];
        $von   = ' FROM ' . $this->bezeichner($this->quelle) . $this->where($query->filter, $werte);

        // limit und offset sind im Query schon als ganze Zahlen geprüft → dürfen direkt ins SQL
        $daten  = $this->ausfuehren('SELECT *' . $von . $this->orderBy($query->sort)
                                    . " LIMIT $query->limit OFFSET $query->offset", $werte)->fetchAll();
        $gesamt = (int) $this->ausfuehren('SELECT COUNT(*)' . $von, $werte)->fetchColumn();

        return ['daten' => $daten, 'gesamt' => $gesamt];
    }

    public function get(string $id): ?array
    {
        $pk   = $this->pk();
        $wert = $this->idPruefen($id);
        if ($wert === null) {
            return null;   // "5abc" bei einer int-Spalte: diesen Datensatz kann es nicht geben
        }
        $zeile = $this->ausfuehren(
            'SELECT * FROM ' . $this->bezeichner($this->quelle) . ' WHERE ' . $this->bezeichner($pk) . ' = ?',
            [$wert]
        )->fetch();

        return $zeile === false ? null : $zeile;
    }

    public function create(array $zeile): array
    {
        $pk = $this->pk();   // ohne Primärschlüssel kein Anlegen, sonst fände man den Datensatz nicht wieder

        $spalten     = implode(', ', array_map(fn($s): string => $this->bezeichner((string) $s), array_keys($zeile)));
        $platzhalter = implode(', ', array_fill(0, count($zeile), '?'));
        $this->ausfuehren('INSERT INTO ' . $this->bezeichner($this->quelle) . " ($spalten) VALUES ($platzhalter)",
                          array_values($zeile));

        // ID: selbst mitgeschickt oder von MySQL vergeben (AUTO_INCREMENT). lastInsertId() ist immer Text
        $neueId = isset($zeile[$pk]) ? (string) $zeile[$pk] : (string) $this->pdo()->lastInsertId();

        return $this->get($neueId) ?? throw new HttpFehler(404, "Datensatz \"$neueId\" nicht gefunden.");
    }

    public function update(string $id, array $zeile): array
    {
        $pk   = $this->pk();
        $wert = $this->idPruefen($id) ?? throw new HttpFehler(404, "Datensatz \"$id\" nicht gefunden.");

        if ($zeile !== []) {
            $setzen = implode(', ', array_map(fn($s): string => $this->bezeichner((string) $s) . ' = ?',
                                              array_keys($zeile)));
            $this->ausfuehren('UPDATE ' . $this->bezeichner($this->quelle) . " SET $setzen WHERE "
                              . $this->bezeichner($pk) . ' = ?', [...array_values($zeile), $wert]);
        }

        // rowCount() hilft nicht: MySQL meldet 0, wenn sich kein Wert geändert hat
        return $this->get($id) ?? throw new HttpFehler(404, "Datensatz \"$id\" nicht gefunden.");
    }

    public function delete(string $id): bool
    {
        $pk   = $this->pk();
        $wert = $this->idPruefen($id);
        if ($wert === null) {
            return false;
        }

        return $this->ausfuehren('DELETE FROM ' . $this->bezeichner($this->quelle) . ' WHERE '
                                 . $this->bezeichner($pk) . ' = ?', [$wert])->rowCount() > 0;
    }

    public function count(array $gleich): int
    {
        $teile = [];
        foreach (array_keys($gleich) as $spalte) {
            $teile[] = $this->bezeichner((string) $spalte) . ' = ?';
        }
        $where = $teile === [] ? '' : ' WHERE ' . implode(' AND ', $teile);

        return (int) $this->ausfuehren('SELECT COUNT(*) FROM ' . $this->bezeichner($this->quelle) . $where,
                                       array_values($gleich))->fetchColumn();
    }

    public function faehigkeiten(): array
    {
        return ['transaktionen' => true];
    }

    // ── intern ──────────────────────────────────────────────────────────

    private function pdo(): PDO
    {
        $pdo = $this->verbindungen->get($this->verbindung);

        return $pdo instanceof PDO ? $pdo
            : throw new LogicException("Verbindung \"$this->verbindung\" ist keine PDO-Verbindung.");
    }

    /**
     * Prepare + execute in einem, mit Fehlerübersetzung. Jede Abfrage läuft hier durch.
     *
     * @param list<mixed> $werte
     */
    private function ausfuehren(string $sql, array $werte = []): PDOStatement
    {
        try {
            $abfrage = $this->pdo()->prepare($sql);
            $abfrage->execute($werte);
            return $abfrage;
        } catch (PDOException $e) {
            throw $this->fehlerUebersetzen($e);
        }
    }

    /** Name der Primärschlüssel-Spalte. Zugriffe per ID brauchen genau eine. */
    private function pk(): string
    {
        return $this->schema()['pk']
            ?? throw new HttpFehler(500, "Tabelle \"$this->quelle\" braucht genau einen Primärschlüssel für Zugriffe per ID.");
    }

    /**
     * SHOW FULL COLUMNS + TypeCaster::fromSql(). Danach ergänzt verweiseLesen() die Verweise.
     *
     * @return array{quelle: string, pk: ?string, felder: array<string, array<string, mixed>>, beschreibung: ?string}
     */
    private function schemaLesen(): array
    {
        $felder = [];
        foreach ($this->ausfuehren('SHOW FULL COLUMNS FROM ' . $this->bezeichner($this->quelle)) as $s) {
            $auto = str_contains((string) $s['Extra'], 'auto_increment');
            $felder[(string) $s['Field']] = [
                'typ'     => $s['Type'],                 // so, wie die Datenbank ihn meldet, z. B. int(11)
            ] + TypeCaster::fromSql((string) $s['Type']) + [ // einheitlich: datentyp, min, max, laenge, werte …
                'pk'      => $s['Key'] === 'PRI',        // Primärschlüssel
                'auto'    => $auto,                      // AUTO_INCREMENT: vergibt MySQL selbst
                'null'    => $s['Null'] === 'YES',       // darf leer (NULL) sein
                // Pflicht = darf nicht NULL sein, hat keinen Standardwert und wird nicht automatisch vergeben
                'pflicht' => $s['Null'] === 'NO' && $s['Default'] === null && !$auto,
                'verweis' => null,                       // → verweiseLesen()
                // P3: $s['Comment'] wird zur beschreibung
            ];
        }
        $felder = $this->verweiseLesen($felder);

        $pks = array_keys(array_filter($felder, fn(array $f): bool => $f['pk']));

        return [
            'quelle'       => $this->quelle,
            'pk'           => count($pks) === 1 ? (string) $pks[0] : null,   // keiner oder zusammengesetzt → null
            'felder'       => $felder,
            'beschreibung' => null,                                           // P3: Tabellenkommentar
        ];
    }

    /**
     * Fremdschlüssel aus INFORMATION_SCHEMA, danach die Namensregel: Eine Spalte, die so heißt wie
     * der Primärschlüssel einer anderen Tabelle, verweist auf diese (fahrzeuge.FTID → fahrzeugtypen).
     *
     * @param array<string, array<string, mixed>> $felder
     * @return array<string, array<string, mixed>>
     */
    private function verweiseLesen(array $felder): array
    {
        $tabellenKlein = array_map('strtolower', $this->quellen);   // Windows speichert Tabellennamen klein

        $verweise = $this->ausfuehren(
            'SELECT COLUMN_NAME, REFERENCED_TABLE_NAME, REFERENCED_COLUMN_NAME
               FROM INFORMATION_SCHEMA.KEY_COLUMN_USAGE
              WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND REFERENCED_TABLE_NAME IS NOT NULL',
            [$this->quelle]
        );
        foreach ($verweise as $v) {
            $ressource = array_search(strtolower((string) $v['REFERENCED_TABLE_NAME']), $tabellenKlein, true);
            if ($ressource !== false && isset($felder[$v['COLUMN_NAME']])) {
                $felder[$v['COLUMN_NAME']]['verweis'] = [
                    'ressource' => (string) $ressource,
                    'spalte'    => (string) $v['REFERENCED_COLUMN_NAME'],
                ];
            }
        }

        $namen = $this->primaerschluesselNamen();
        foreach ($felder as $name => $f) {
            $ziel = $namen[strtolower((string) $name)] ?? null;
            if ($ziel !== null && !$f['pk'] && $f['verweis'] === null) {
                $felder[$name]['verweis'] = $ziel;
            }
        }

        return $felder;
    }

    /**
     * Primärschlüssel aller Tabellen in $quellen, klein geschrieben, für die Namensregel.
     * ['ftid' => ['ressource' => 'fahrzeugtypen', 'spalte' => 'FTID'], …]
     * Ohne oder mit zusammengesetztem Schlüssel fehlt die Tabelle. Heißen zwei gleich (z. B. "id"), fallen beide weg.
     *
     * @return array<string, array{ressource: string, spalte: string}>
     */
    private function primaerschluesselNamen(): array
    {
        $proTabelle = [];
        $abfrage = $this->ausfuehren(
            "SELECT TABLE_NAME, COLUMN_NAME FROM INFORMATION_SCHEMA.KEY_COLUMN_USAGE
              WHERE TABLE_SCHEMA = DATABASE() AND CONSTRAINT_NAME = 'PRIMARY'"
        );
        foreach ($abfrage as $z) {
            $proTabelle[strtolower((string) $z['TABLE_NAME'])][] = (string) $z['COLUMN_NAME'];
        }

        $namen   = [];
        $doppelt = [];
        foreach ($this->quellen as $ressource => $tabelle) {
            $pk = $proTabelle[strtolower($tabelle)] ?? [];
            if (count($pk) !== 1) {
                continue;
            }
            $schluessel = strtolower($pk[0]);
            if (isset($namen[$schluessel])) {
                $doppelt[] = $schluessel;
            }
            $namen[$schluessel] = ['ressource' => (string) $ressource, 'spalte' => $pk[0]];
        }
        foreach ($doppelt as $schluessel) {
            unset($namen[$schluessel]);
        }

        return $namen;
    }

    /**
     * ID mit dem TypeCaster auf den Typ des Primärschlüssels bringen. '5abc' bei int → null (→ 404).
     */
    private function idPruefen(string $id): int|float|string|null
    {
        $schema = $this->schema();
        try {
            return TypeCaster::cast($id, $schema['felder'][$this->pk()]);
        } catch (InvalidArgumentException) {
            return null;
        }
    }

    /**
     * WHERE mit ?-Platzhaltern. Füllt gleichzeitig $werte (Übergabe per Referenz, das & ).
     * In Java würde man stattdessen ein kleines Objekt mit SQL und Werten zurückgeben.
     *
     * @param list<array{feld: string, op: string, wert: mixed}> $filter
     * @param list<mixed>                                        $werte
     */
    private function where(array $filter, array &$werte): string
    {
        $teile = [];
        foreach ($filter as $b) {
            $spalte = $this->bezeichner($b['feld']);
            switch ($b['op']) {
                case 'eq':
                    $teile[] = "$spalte = ?";
                    $werte[] = $b['wert'];
                    break;
                case 'like':
                    // * ist der Platzhalter. % und _ sind bei LIKE Sonderzeichen → maskieren
                    $teile[] = "$spalte LIKE ?";
                    $werte[] = str_replace(['\\', '%', '_', '*'], ['\\\\', '\\%', '\\_', '%'], (string) $b['wert']);
                    break;
                default:
                    // ne, gt, gte, lt, lte, in kommen mit P3
                    throw new LogicException("Filter-Operator \"{$b['op']}\" gibt es noch nicht.");
            }
        }

        return $teile === [] ? '' : ' WHERE ' . implode(' AND ', $teile);
    }

    /**
     * Ohne Angabe nach dem Primärschlüssel, damit Seiten (limit/offset) stabil bleiben.
     *
     * @param list<array{feld: string, absteigend: bool}> $sort
     */
    private function orderBy(array $sort): string
    {
        $teile = [];
        foreach ($sort as $s) {
            $teile[] = $this->bezeichner($s['feld']) . ($s['absteigend'] ? ' DESC' : ' ASC');
        }
        if ($teile === []) {
            foreach ($this->schema()['felder'] as $name => $f) {
                if ($f['pk']) {
                    $teile[] = $this->bezeichner((string) $name) . ' ASC';
                }
            }
        }

        return $teile === [] ? '' : ' ORDER BY ' . implode(', ', $teile);
    }

    /** Name in Backticks, ` verdoppelt: Fahrzeug_Name → `Fahrzeug_Name` */
    private function bezeichner(string $name): string
    {
        return '`' . str_replace('`', '``', $name) . '`';
    }

    /**
     * Bekannter MySQL-Code (errorInfo[1], nicht getCode(): das ist der SQLSTATE '23000') → HttpFehler,
     * die PDOException hängt als Ursache dran (ihre Meldung zeigt der ErrorHandler nur bei debug).
     * Sonst die Ausnahme unverändert (→ 500).
     */
    private function fehlerUebersetzen(PDOException $e): Throwable
    {
        $code = (int) ($e->errorInfo[1] ?? 0);
        if (!isset(self::FEHLER[$code])) {
            return $e;
        }
        [$status, $meldung] = self::FEHLER[$code];

        return new HttpFehler($status, $meldung, [], [], $e);
    }
}
