<?php
declare(strict_types=1);

namespace Gateway\Tests\Mapping;

use Gateway\Mapping\TypeCaster;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Typerkennung und Umwandlung, ganz ohne Datenbank.
 * Java-Vergleich: ein JUnit-Test mit @ParameterizedTest und @MethodSource – hier heißt das DataProvider.
 */
final class TypeCasterTest extends TestCase
{
    /** @return array<string, array{string, array<string, mixed>}> Spaltentyp → erwartete Typinfo */
    public static function spaltentypen(): array
    {
        return [
            'int unsigned'    => ['int(10) unsigned', ['datentyp' => 'int', 'min' => 0, 'max' => 4294967295]],
            'smallint'        => ['smallint(6)', ['datentyp' => 'int', 'min' => -32768, 'max' => 32767]],
            'tinyint(1)'      => ['tinyint(1)', ['datentyp' => 'bool']],
            'boolean'         => ['boolean', ['datentyp' => 'bool']],
            'year'            => ['year', ['datentyp' => 'int', 'min' => 1901, 'max' => 2155]],
            'decimal'         => ['decimal(6,2)', ['datentyp' => 'decimal', 'stellen' => 6, 'nachkomma' => 2]],
            'double'          => ['double', ['datentyp' => 'float']],
            'varchar'         => ['varchar(50)', ['datentyp' => 'string', 'laenge' => 50]],
            'text'            => ['text', ['datentyp' => 'string', 'laenge' => 65535, 'bytes' => true]],
            'enum'            => ["enum('PKW','LKW')", ['datentyp' => 'string', 'werte' => ['PKW', 'LKW']]],
            'enum mit Quote'  => ["enum('it''s','ok')", ['datentyp' => 'string', 'werte' => ["it's", 'ok']]],
            'set'             => ["set('a','b')", ['datentyp' => 'string', 'werte' => ['a', 'b'], 'mehrfach' => true]],
            'date'            => ['date', ['datentyp' => 'datetime', 'format' => 'Y-m-d']],
            'datetime'        => ['datetime', ['datentyp' => 'datetime', 'format' => 'Y-m-d H:i:s']],
            'unbekannt'       => ['geometry', ['datentyp' => 'string']],
        ];
    }

    #[DataProvider('spaltentypen')]
    public function testFromSqlErkenntDenTyp(string $sqlTyp, array $erwartet): void
    {
        self::assertSame($erwartet, TypeCaster::fromSql($sqlTyp));
    }

    /** @return array<string, array{mixed, string, mixed}> Eingabe, Spaltentyp, erwartetes Ergebnis */
    public static function gueltigeWerte(): array
    {
        return [
            'Zahl als Text'      => ['110', 'int(10) unsigned', 110],
            'Zahl mit Vorzeichen' => ['+0110', 'int(10) unsigned', 110],
            'Zahl bleibt Zahl'   => [42, 'int(11)', 42],
            'bool ja'            => ['ja', 'tinyint(1)', 1],
            'bool false'         => ['false', 'tinyint(1)', 0],
            'bool true'          => [true, 'tinyint(1)', 1],
            'decimal Komma'      => ['12,50', 'decimal(6,2)', '12.5'],
            'decimal Punkt'      => ['12.50', 'decimal(6,2)', '12.5'],
            'float Komma'        => ['3,14', 'double', 3.14],
            'enum Großschreibung' => ['pkw', "enum('PKW','LKW')", 'PKW'],
            'Datum deutsch'      => ['18.12.2026', 'date', '2026-12-18'],
            'Datum ISO'          => ['2026-12-18', 'date', '2026-12-18'],
            'Zeitpunkt ohne Sekunden' => ['18.12.2026 16:05', 'datetime', '2026-12-18 16:05:00'],
            'null bleibt null'   => [null, 'int(11)', null],
        ];
    }

    #[DataProvider('gueltigeWerte')]
    public function testCastWandeltUm(mixed $eingabe, string $sqlTyp, mixed $erwartet): void
    {
        self::assertSame($erwartet, TypeCaster::cast($eingabe, TypeCaster::fromSql($sqlTyp)));
    }

    /** @return array<string, array{mixed, string, string}> Eingabe, Spaltentyp, Teil der Fehlermeldung */
    public static function ungueltigeWerte(): array
    {
        return [
            'Text statt Zahl'     => ['viel', 'int(11)', 'ganze Zahl erwartet'],
            'zu groß'             => [300, 'tinyint(3) unsigned', '0 bis 255'],
            'negativ bei unsigned' => ['-1', 'int(10) unsigned', '0 bis 4294967295'],
            'kein Ja/Nein'        => ['vielleicht', 'tinyint(1)', 'Ja/Nein erwartet'],
            'zu viele Nachkomma'  => ['1,234', 'decimal(6,2)', 'höchstens 2 Nachkommastellen'],
            'zu viele Vorkomma'   => ['123456', 'decimal(6,2)', 'höchstens 4 Stellen vor dem Komma'],
            'kein Datum'          => ['31.02.2026', 'date', ''],
            'Liste statt Wert'    => [[1, 2], 'int(11)', 'keine Liste'],
        ];
    }

    #[DataProvider('ungueltigeWerte')]
    public function testCastLehntAb(mixed $eingabe, string $sqlTyp, string $meldungEnthaelt): void
    {
        $this->expectException(InvalidArgumentException::class);
        if ($meldungEnthaelt !== '') {
            $this->expectExceptionMessage($meldungEnthaelt);
        }
        TypeCaster::cast($eingabe, TypeCaster::fromSql($sqlTyp));
    }
}
