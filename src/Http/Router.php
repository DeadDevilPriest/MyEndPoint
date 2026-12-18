<?php
declare(strict_types=1);

namespace Gateway\Http;

/**
 * Macht aus dem Pfad eine Route. Die Datenbank kennt er nicht.
 *
 * Java-Vergleich: das, was in Spring die @RequestMapping-Auswertung macht.
 */
final class Router
{
    /** Feste Namen, die mit _ beginnen. Deshalb darf keine Ressource mit _ beginnen. */
    private const RESERVIERT = [
        '_login'   => 'login',
        '_hilfe'   => 'hilfe',
        '_openapi' => 'openapi',
        '_convert' => 'convert',
    ];

    private const AUFBAU = 'Aufbau: api.php/<ressource> oder api.php/<ressource>/<id>';

    /**
     * @param list<string> $ressourcen Namen aus der Config, klein geschrieben
     */
    public function __construct(private readonly array $ressourcen)
    {
    }

    /**
     * @throws HttpFehler 404 bei unbekannter Ressource oder zu vielen Segmenten
     */
    public function route(Request $request): Route
    {
        $segmente = $this->segmente($request->pfad, $request->skript);
        $hilfe    = array_key_exists('_hilfe', $request->parameter);

        if (count($segmente) > 2) {
            throw new HttpFehler(404, 'Unbekannter Pfad. ' . self::AUFBAU);
        }

        if ($segmente === []) {
            return new Route($hilfe ? 'hilfe' : 'uebersicht');
        }

        // Reservierte Namen: _login, _hilfe, _openapi, _convert
        if (str_starts_with($segmente[0], '_')) {
            $art = $this->reserviert(strtolower($segmente[0]))
                ?? throw new HttpFehler(404, "Unbekannter Pfad \"$segmente[0]\". " . self::AUFBAU);

            if ($art === 'hilfe') {
                $thema = isset($segmente[1]) ? strtolower($segmente[1]) : null;
                // Hilfe zu einer Ressource ist durch die Wächter dieser Ressource geschützt
                $ressource = $thema !== null && in_array($thema, $this->ressourcen, true) ? $thema : null;

                return new Route('hilfe', $ressource, null, $thema);
            }
            if (isset($segmente[1])) {
                throw new HttpFehler(404, "Unter \"$segmente[0]\" gibt es keine weiteren Pfade.");
            }

            return new Route($art);
        }

        $ressource = strtolower($segmente[0]);
        if (!in_array($ressource, $this->ressourcen, true)) {
            throw new HttpFehler(404, "Unbekannte Ressource \"$ressource\".",
                ['Verfügbar: ' . implode(', ', $this->ressourcen)]);
        }

        if ($hilfe) {
            return new Route('hilfe', $ressource, null, $ressource);
        }

        return new Route('ressource', $ressource, $segmente[1] ?? null);
    }

    /**
     * Der Pfad nach dem Skript, ohne leere Teile.
     * /MyEndPoint/api/fahrzeuge/5/ → ['fahrzeuge', '5']
     *
     * @return list<string>
     */
    private function segmente(string $pfad, string $skript): array
    {
        $ordner = rtrim(str_replace('\\', '/', dirname($skript)), '/');   // /MyEndPoint

        // Den längsten passenden Anfang abschneiden: mit Endung, ohne Endung, nur der Ordner
        $rest = $pfad;
        foreach ([$skript, (string) preg_replace('/\.php$/', '', $skript), $ordner] as $anfang) {
            if ($pfad === $anfang || str_starts_with($pfad, $anfang . '/')) {
                $rest = substr($pfad, strlen($anfang));
                break;
            }
        }

        return array_values(array_filter(explode('/', $rest), fn(string $teil): bool => $teil !== ''));
    }

    /** _login → login, _hilfe → hilfe, _openapi → openapi, _convert → convert, sonst null */
    private function reserviert(string $segment): ?string
    {
        return self::RESERVIERT[$segment] ?? null;
    }
}
