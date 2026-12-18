<?php
declare(strict_types=1);

namespace Gateway\Http;

/**
 * Alles, was vom Client kommt, als unveränderliches Objekt.
 *
 * Außer fromGlobals() liest kein Teil der API $_SERVER, $_GET, $_POST oder php://input.
 * "Änderungen" ergeben eine Kopie (mitMethode(), mitZeilen()), wie die with…-Methoden
 * unveränderlicher Klassen in Java.
 */
final class Request
{
    /** Methoden, die ein Formular per _method, operation oder Header wünschen darf. */
    private const ERLAUBTE_METHODEN = [
        'GET'    => 'GET',
        'POST'   => 'POST',
        'PUT'    => 'PUT',
        'UPDATE' => 'PUT',
        'PATCH'  => 'PATCH',
        'DELETE' => 'DELETE',
    ];

    /**
     * @param string                              $methode   groß geschrieben, HEAD ist schon GET
     * @param string                              $pfad      URL-Pfad ohne Query, dekodiert
     * @param string                              $skript    SCRIPT_NAME, z. B. /MyEndPoint/api.php
     * @param array<string, string|array<mixed>>  $parameter Query-Parameter ($_GET)
     * @param array<string, string>               $header    alle Header, Namen klein geschrieben
     * @param string                              $body      roher Body
     * @param bool                                $https     über HTTPS aufgerufen?
     * @param string                              $clientIp  REMOTE_ADDR
     * @param list<array<string, mixed>>          $zeilen    der dekodierte Body, gesetzt über mitZeilen()
     */
    public function __construct(
        public readonly string $methode,
        public readonly string $pfad,
        public readonly string $skript,
        public readonly array $parameter = [],
        public readonly array $header = [],
        public readonly string $body = '',
        public readonly bool $https = false,
        public readonly string $clientIp = '',
        public readonly array $zeilen = [],
    ) {
    }

    /**
     * Baut den Request aus den Superglobals.
     *
     * @throws HttpFehler 413, wenn der Body größer als $maxBytes ist
     */
    public static function fromGlobals(int $maxBytes): self
    {
        $server = $_SERVER;

        $methode = strtoupper((string) ($server['REQUEST_METHOD'] ?? 'GET'));
        if ($methode === 'HEAD') {
            $methode = 'GET';   // wie GET, den Inhalt verwirft der Webserver
        }

        $pfad = rawurldecode((string) (parse_url((string) ($server['REQUEST_URI'] ?? '/'), PHP_URL_PATH) ?: '/'));

        // Header: HTTP_ACCEPT_LANGUAGE → accept-language. CONTENT_TYPE und CONTENT_LENGTH
        // legt PHP ohne HTTP_ ab. REDIRECT_HTTP_* (Apache/FastCGI, z. B. Authorization
        // über die .htaccess) zählt nur, wenn es den Header nicht direkt gibt.
        $header     = [];
        $umgeleitet = [];
        foreach ($server as $schluessel => $wert) {
            if (!is_string($schluessel) || !is_scalar($wert)) {
                continue;
            }
            if (str_starts_with($schluessel, 'HTTP_')) {
                $header[self::headerName(substr($schluessel, 5))] = (string) $wert;
            } elseif (str_starts_with($schluessel, 'REDIRECT_HTTP_')) {
                $umgeleitet[self::headerName(substr($schluessel, 14))] = (string) $wert;
            } elseif ($schluessel === 'CONTENT_TYPE' || $schluessel === 'CONTENT_LENGTH') {
                $header[self::headerName($schluessel)] = (string) $wert;
            }
        }
        $header += $umgeleitet;   // += übernimmt nur Schlüssel, die noch fehlen

        // Größe: erst Content-Length (schnell, noch vor dem Lesen), dann höchstens $maxBytes + 1 lesen
        $zuGross = new HttpFehler(413, 'Die Anfrage ist zu groß.', [
            'Erlaubt sind höchstens ' . number_format($maxBytes, 0, ',', '.') . ' Bytes.',
        ]);
        $laenge = $header['content-length'] ?? '';
        if (ctype_digit($laenge) && (int) $laenge > $maxBytes) {
            throw $zuGross;
        }
        $strom = fopen('php://input', 'rb');
        $body  = $strom === false ? '' : (string) stream_get_contents($strom, $maxBytes + 1);
        if ($strom !== false) {
            fclose($strom);
        }
        if (strlen($body) > $maxBytes) {
            throw $zuGross;
        }

        // multipart/form-data: PHP hat php://input schon verbraucht und $_POST gefüllt.
        // Als a=1&b=2 nachbauen, damit später jeder Codec nur Text bekommt.
        if (str_starts_with(strtolower($header['content-type'] ?? ''), 'multipart/form-data')) {
            $body = http_build_query($_POST);
        }

        $https = !empty($server['HTTPS']) && $server['HTTPS'] !== 'off';

        return new self(
            methode:   $methode,
            pfad:      $pfad,
            skript:    (string) ($server['SCRIPT_NAME'] ?? ''),
            parameter: $_GET,
            header:    $header,
            body:      $body,
            https:     $https,
            clientIp:  (string) ($server['REMOTE_ADDR'] ?? ''),
        );
    }

    /** Header ohne Rücksicht auf Groß-/Kleinschreibung. '' wenn er fehlt. */
    public function header(string $name): string
    {
        return $this->header[strtolower($name)] ?? '';
    }

    /** MIME-Type ohne "; charset=…", klein: 'application/json; charset=utf-8' → 'application/json' */
    public function contentType(): string
    {
        return strtolower(trim(explode(';', $this->header('content-type'))[0]));
    }

    /**
     * Gewünschte Formate: zuerst ?format=, dann der Accept-Header nach q-Wert.
     * Accept: text/csv;q=0.9, application/json → ['application/json', 'text/csv']
     *
     * @return list<string>
     */
    public function akzeptiert(): array
    {
        $formate = [];

        $format = $this->parameter['format'] ?? '';
        if (is_string($format) && trim($format) !== '') {
            $formate[] = strtolower(trim($format));
        }

        $gewichtet = [];
        foreach (explode(',', $this->header('accept')) as $teil) {
            $angaben = array_map('trim', explode(';', $teil));
            $typ     = strtolower(array_shift($angaben));
            if ($typ === '') {
                continue;
            }
            $q = 1.0;   // ohne Angabe gilt q=1
            foreach ($angaben as $angabe) {
                if (str_starts_with(strtolower($angabe), 'q=')) {
                    $q = (float) substr($angabe, 2);
                }
            }
            if ($q > 0) {
                $gewichtet[] = ['typ' => $typ, 'q' => $q];
            }
        }
        // usort ist seit PHP 8.0 stabil: gleicher q-Wert → Reihenfolge wie im Header
        usort($gewichtet, fn(array $a, array $b): int => $b['q'] <=> $a['q']);

        foreach ($gewichtet as $eintrag) {
            if (!in_array($eintrag['typ'], $formate, true)) {
                $formate[] = $eintrag['typ'];
            }
        }

        return $formate;
    }

    /**
     * Bei POST die gewünschte Methode aus _method, operation oder X-HTTP-Method-Override.
     * HTML-Formulare können nur GET und POST. UPDATE wird zu PUT.
     *
     * @param array<string, mixed> $felder die gesendeten Felder
     * @throws HttpFehler 400 bei einer unbekannten Operation
     */
    public function methodeBestimmen(array $felder): string
    {
        if ($this->methode !== 'POST') {
            return $this->methode;
        }

        $override = $this->header('x-http-method-override');
        $wunsch   = $felder['_method'] ?? $felder['operation'] ?? ($override !== '' ? $override : 'POST');
        $methode  = is_string($wunsch) ? (self::ERLAUBTE_METHODEN[strtoupper(trim($wunsch))] ?? null) : null;

        return $methode ?? throw new HttpFehler(
            400,
            'Unbekannte Operation. Erlaubt: GET, POST, PUT (oder UPDATE), PATCH, DELETE.'
        );
    }

    /** Kopie mit der Methode aus methodeBestimmen(). */
    public function mitMethode(string $methode): self
    {
        return new self($methode, $this->pfad, $this->skript, $this->parameter, $this->header,
                        $this->body, $this->https, $this->clientIp, $this->zeilen);
    }

    /**
     * Kopie mit dem dekodierten Body, damit ihn kein Controller ein zweites Mal dekodieren muss.
     *
     * @param list<array<string, mixed>> $zeilen
     */
    public function mitZeilen(array $zeilen): self
    {
        return new self($this->methode, $this->pfad, $this->skript, $this->parameter, $this->header,
                        $this->body, $this->https, $this->clientIp, $zeilen);
    }

    /**
     * Adresse der API für Links und Location, z. B. http://localhost/MyEndPoint/api.php.
     * Der Host kommt vom Client: nur für Links nutzen, nie für eine Sicherheitsentscheidung.
     */
    public function basisUrl(): string
    {
        $host = $this->header('host');

        return ($this->https ? 'https' : 'http') . '://' . ($host !== '' ? $host : 'localhost') . $this->skript;
    }

    /** ACCEPT_LANGUAGE → accept-language */
    private static function headerName(string $serverName): string
    {
        return strtolower(str_replace('_', '-', $serverName));
    }
}
