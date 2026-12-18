<?php
declare(strict_types=1);

namespace Gateway\Codec;

use Gateway\Config\ConfigFehler;
use Gateway\Http\HttpFehler;
use Gateway\Plugin\PluginFinder;

/**
 * Wählt den Codec zum Content-Type (Eingabe) und zum Accept-Header oder ?format= (Ausgabe).
 * Ersetzt eingabeLesen() aus api.php. Java-Vergleich: die Content Negotiation in Spring MVC.
 *
 * Welche Codecs es gibt, sucht der PluginFinder in src/Codec. Jeder Codec wird höchstens
 * einmal erzeugt und dann wiederverwendet.
 */
final class CodecRegistry
{
    /** Ohne Content-Type, als Formular oder als Text: Body mit { oder [ am Anfang ist trotzdem JSON. */
    private const UNKLAR = ['', 'application/x-www-form-urlencoded', 'text/plain'];

    /** @var array<string, class-string<Codec>>|null Typ → Klasse, erst bei Bedarf */
    private ?array $klassen = null;

    /** @var array<string, Codec> schon erzeugte Codecs */
    private array $erzeugt = [];

    /**
     * @param PluginFinder|null                  $finder     null = nur $ersetzen (Tests)
     * @param list<string>                       $abschalten gefunden, aber nicht anbieten (bausteine.abschalten)
     * @param array<string, class-string<Codec>> $ersetzen   eigene Codecs, haben Vorrang (bausteine.ersetzen)
     */
    public function __construct(
        private readonly ?PluginFinder $finder,
        private readonly array $abschalten = [],
        private readonly array $ersetzen = [],
    ) {
    }

    /**
     * Der Codec, der den Body lesen kann.
     *
     *   Content-Type: application/json             → json
     *   Content-Type: multipart/form-data           → formular
     *   ohne Content-Type, Body {"Marke": "VW"}      → json   (curl -d ohne -H schickt "Formular")
     *   ohne Content-Type, Body Marke=VW             → formular
     *
     * @param string $contentType Request::contentType(), ohne "; charset=…"
     * @throws HttpFehler 415, wenn kein Codec den Content-Type liest
     */
    public function fuerEingabe(string $contentType, string $body): Codec
    {
        $sieht = str_starts_with(ltrim($body), '{') || str_starts_with(ltrim($body), '[');
        if (in_array($contentType, self::UNKLAR, true)) {
            if ($sieht && $this->gibt('json')) {
                return $this->nachTyp('json');
            }
            if ($contentType !== 'application/x-www-form-urlencoded' && $this->gibt('formular')) {
                return $this->nachTyp('formular');   // wie bisher: ohne Angabe ist es ein Formular
            }
        }

        // application/vnd.api+json, application/problem+json … sind auch JSON
        if (str_ends_with($contentType, '+json')) {
            $contentType = 'application/json';
        }
        foreach ($this->alle() as $codec) {
            if ($codec->liest() && in_array($contentType, $codec->mimeTypes(), true)) {
                return $codec;
            }
        }

        throw new HttpFehler(415, ($contentType === '' ? 'Ohne Content-Type' : "Content-Type \"$contentType\"")
            . ' wird nicht unterstützt.',
            ['Angenommen werden: ' . implode(', ', $this->mimeListe(fn(Codec $c): bool => $c->liest())) . '.']);
    }

    /**
     * Der erste Codec aus der Liste, der schreiben kann. Ein Kurzname (csv) wird mit typ()
     * verglichen, ein MIME-Type (text/csv) mit mimeTypes(). * / * oder eine leere Liste → JSON.
     *
     * @param list<string> $akzeptiert Request::akzeptiert(), z. B. ['text/csv', 'application/json']
     * @throws HttpFehler 406, wenn keiner passt
     */
    public function fuerAusgabe(array $akzeptiert): Codec
    {
        if ($akzeptiert === []) {
            return $this->nachTyp('json');
        }

        foreach ($akzeptiert as $wunsch) {
            if ($wunsch === '*/*') {
                return $this->nachTyp('json');
            }
            foreach ($this->alle() as $typ => $codec) {
                if (!$codec->schreibt()) {
                    continue;
                }
                $passt = match (true) {
                    !str_contains($wunsch, '/')    => $wunsch === $typ,   // ?format=json
                    str_ends_with($wunsch, '/*')   => $this->mitPrefix($codec, substr($wunsch, 0, -1)),   // application/*
                    default                        => in_array($wunsch, $codec->mimeTypes(), true),
                };
                if ($passt) {
                    return $codec;
                }
            }
        }

        $moeglich = [];
        foreach ($this->alle() as $typ => $codec) {
            if ($codec->schreibt()) {
                $moeglich[] = "$typ (" . $codec->mimeTypes()[0] . ')';
            }
        }
        throw new HttpFehler(406, 'Gewünschtes Format "' . implode(', ', $akzeptiert) . '" gibt es nicht.',
            ['Möglich: ' . implode(', ', $moeglich) . '. Auswahl mit ?format=… oder dem Accept-Header.']);
    }

    /**
     * Alle verfügbaren Codecs, Typ → Objekt (für _hilfe/formate).
     *
     * @return array<string, Codec>
     */
    public function alle(): array
    {
        $alle = [];
        foreach (array_keys($this->codecs()) as $typ) {
            $alle[$typ] = $this->nachTyp($typ);
        }
        return $alle;
    }

    /**
     * Codec über seinen Kurznamen, z. B. 'csv' für den FileDriver.
     *
     * @throws ConfigFehler wenn es ihn nicht gibt: dann steht in der Config ein Format, das es nicht gibt
     */
    public function nachTyp(string $typ): Codec
    {
        if (isset($this->erzeugt[$typ])) {
            return $this->erzeugt[$typ];
        }
        $klasse = $this->codecs()[$typ]
            ?? throw new ConfigFehler("Unbekanntes Format \"$typ\". Vorhanden: "
                . (implode(', ', array_keys($this->codecs())) ?: 'keins'));

        return $this->erzeugt[$typ] = new $klasse();
    }

    private function gibt(string $typ): bool
    {
        return isset($this->codecs()[$typ]);
    }

    private function mitPrefix(Codec $codec, string $prefix): bool
    {
        foreach ($codec->mimeTypes() as $mime) {
            if (str_starts_with($mime, $prefix)) {
                return true;
            }
        }
        return false;
    }

    /**
     * @param callable(Codec): bool $filter
     * @return list<string>
     */
    private function mimeListe(callable $filter): array
    {
        $liste = [];
        foreach ($this->alle() as $codec) {
            if ($filter($codec)) {
                array_push($liste, ...$codec->mimeTypes());
            }
        }
        return $liste;
    }

    /**
     * Einmal vom PluginFinder, dann abschalten herausnehmen und ersetzen einsetzen.
     *
     * @return array<string, class-string<Codec>>
     */
    private function codecs(): array
    {
        if ($this->klassen === null) {
            $gefunden      = $this->finder?->finden(__DIR__, Codec::class) ?? [];
            $this->klassen = array_diff_key($this->ersetzen + $gefunden, array_flip($this->abschalten));
        }
        return $this->klassen;
    }
}
