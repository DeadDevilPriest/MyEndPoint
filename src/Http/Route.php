<?php
declare(strict_types=1);

namespace Gateway\Http;

/**
 * Ergebnis des Routers, ein Werteobjekt.
 *
 * null heißt "nicht angegeben" und ist etwas anderes als ein leerer Text.
 * Die id bleibt Text: Ob '5' oder 'abc' passt, entscheidet später der Treiber.
 */
final class Route
{
    /**
     * @param string      $art       uebersicht, ressource, login, hilfe, openapi oder convert
     * @param string|null $ressource Name aus "ressourcen", klein geschrieben
     * @param string|null $id        zweites Segment, noch ungeprüft
     * @param string|null $thema     bei "hilfe": Ressource oder filter, formate, fehler
     */
    public function __construct(
        public readonly string $art,
        public readonly ?string $ressource = null,
        public readonly ?string $id = null,
        public readonly ?string $thema = null,
    ) {
    }

    /** Wurde eine ID in der Adresse angegeben? */
    public function mitId(): bool
    {
        return $this->id !== null;
    }
}
