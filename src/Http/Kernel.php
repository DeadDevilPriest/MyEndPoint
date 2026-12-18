<?php
declare(strict_types=1);

namespace Gateway\Http;

use Gateway\Codec\Codec;
use Gateway\Codec\CodecRegistry;
use Gateway\Config\ConfigLoader;
use Gateway\Config\ConfigValidator;
use Gateway\Connection\ConnectionManager;
use Gateway\Connector\Connector;
use Gateway\Driver\DriverFactory;
use Gateway\Http\Controller\Controller;
use Gateway\Http\Controller\LoginController;
use Gateway\Http\Controller\OverviewController;
use Gateway\Http\Controller\ResourceController;
use Gateway\Mapping\ReferenceChecker;
use Gateway\Plugin\PluginFinder;
use Gateway\Query\QueryParser;
use Gateway\Schema\SchemaCache;
use Gateway\Security\Kontext;
use Gateway\Security\TokenWaechter;
use RuntimeException;
use Throwable;

/**
 * Baut pro Request alle Dienste einmal zusammen und führt den Ablauf aus:
 *
 *   Config → Dienste → Request → Route → OPTIONS? → Body dekodieren → Methode
 *          → Anmeldung → Controller → CORS
 *
 * Der einzige Ort, an dem Dienste mit new verdrahtet werden. In Spring macht das der
 * ApplicationContext mit @Autowired, hier steht es von Hand in verdrahten().
 * Jede Klasse bekommt DIESELBE Instanz, z. B. denselben ConnectionManager: eine Datenbankverbindung pro Request.
 */
final class Kernel
{
    /** @var array<string, mixed> Config, nach konfigurieren() gesetzt, nur lesend */
    private array $config = [];

    private ErrorHandler $fehlerbehandlung;
    private PluginFinder $finder;
    private ConnectionManager $verbindungen;
    private DriverFactory $treiber;
    private CodecRegistry $codecs;

    /** @var list<string> Treiber mit Connector, die auch die DriverFactory kennt */
    private array $treiberVorhanden = [];

    /** @var array<string, class-string<Connector>> */
    private array $eigeneConnectoren = [];

    /** @var array<string, class-string<Codec>> */
    private array $eigeneCodecs = [];

    /** @param string $projektOrdner der Ordner mit config/, cache/ und src/ */
    public function __construct(private readonly string $projektOrdner)
    {
        $this->fehlerbehandlung = new ErrorHandler(false);   // bis die Config gelesen ist: debug aus
    }

    /**
     * Der ganze Ablauf. Wirft nichts nach außen: Jede Ausnahme wird zur Response, auch sie bekommt CORS.
     * Ausgegeben wird nichts, das macht api.php mit senden().
     *
     * @param Request|null $request null = aus $_SERVER und php://input lesen, mit dem Größenlimit aus der Config.
     *                              Tests geben einen fertigen Request herein.
     */
    public function handle(?Request $request = null): Response
    {
        try {
            $this->konfigurieren();
            $this->verdrahten();

            // Body größer als grenzen.maxAnfrageBytes → 413
            $request ??= Request::fromGlobals((int) ($this->config['grenzen']['maxAnfrageBytes'] ?? 5 * 1024 * 1024));

            $route = $this->routeFinden($request);

            if ($request->methode === 'OPTIONS') {
                return $this->cors($request, Response::leer(204));   // CORS-Vorabanfrage, vor Anmeldung und Datenbank
            }

            // Den Body EINMAL dekodieren, bevor die Methode feststeht: HTML-Formulare schicken _method im Body.
            // Leerer Body → keine Felder. Unbekannter Content-Type → 415
            $zeilen  = trim($request->body) === '' ? []
                : $this->codecs->fuerEingabe($request->contentType(), $request->body)->decode($request->body);
            $request = $request->mitZeilen($zeilen);
            // Formulare können nur GET/POST → gewünschte Methode aus _method, operation oder Header
            $request = $request->mitMethode($request->methodeBestimmen($zeilen[0] ?? []));

            $kontext = $this->sicherheit($request, $route);

            return $this->cors($request, $this->controllerFuer($route)->handle($request, $route, $kontext));
        } catch (Throwable $e) {
            $antwort = $this->fehlerbehandlung->handle($e);

            return $this->cors($request, $antwort);   // ohne Request (z. B. 413) nur Vary
        }
    }

    /**
     * config/.env + config/gateway.php laden und prüfen. Ist sie fehlerhaft, arbeitet die API gar nicht erst los:
     * 500, der Grund steht im Log (mit API_DEBUG=1 auch in der Antwort).
     */
    private function konfigurieren(): void
    {
        try {
            $config = ConfigLoader::load($this->projektOrdner . '/config');
        } catch (Throwable $e) {
            $meldung = $e instanceof RuntimeException
                ? $e->getMessage()                                  // z. B. "config/.env fehlt …"
                : 'config/gateway.php enthält einen Fehler: ' . $e->getMessage() . ' (Zeile ' . $e->getLine() . ')';
            error_log('Konfiguration: ' . $meldung);
            throw new HttpFehler(500, 'Konfiguration fehlerhaft. Details im Server-Log.');
        }

        $debug = ($config['debug'] ?? false) === true;
        $this->fehlerbehandlung = new ErrorHandler($debug);   // ab jetzt mit dem echten debug-Wert
        $this->fehlerbehandlung->registrieren();

        // Welche Treiber gibt es? Connector gefunden (src/Connector) oder in bausteine.ersetzen, und die
        // DriverFactory kennt ihn. Der PluginFinder sucht nur, wenn der Cache fehlt oder veraltet ist.
        $bausteine    = is_array($config['bausteine'] ?? null) ? $config['bausteine'] : [];
        $this->finder = new PluginFinder($this->projektOrdner . '/cache',
                                         ($bausteine['automatischSuchen'] ?? $debug) === true);
        $ersetzen = is_array($bausteine['ersetzen'] ?? null) ? $bausteine['ersetzen'] : [];
        $this->eigeneConnectoren = array_filter($ersetzen, fn(mixed $k): bool => is_string($k) && is_subclass_of($k, Connector::class));
        $this->eigeneCodecs      = array_filter($ersetzen, fn(mixed $k): bool => is_string($k) && is_subclass_of($k, Codec::class));
        $this->treiberVorhanden  = array_keys(array_intersect_key(
            $this->eigeneConnectoren + $this->finder->finden($this->projektOrdner . '/src/Connector', Connector::class),
            DriverFactory::TREIBER,
        ));

        $fehler = ConfigValidator::validate($config, $this->treiberVorhanden);
        if ($fehler !== []) {
            error_log('Konfiguration: ' . implode(' | ', $fehler));
            throw new HttpFehler(500, 'Konfiguration fehlerhaft. Details im Server-Log'
                . ($debug ? '.' : ' oder mit API_DEBUG=1 in der Antwort.'), $fehler);
        }
        $this->config = $config;
    }

    /**
     * Die Dienste in der Reihenfolge ihrer Abhängigkeiten. Keiner baut dabei schon eine Verbindung auf
     * oder durchsucht einen Ordner: Das passiert erst, wenn jemand es braucht ("lazy").
     */
    private function verdrahten(): void
    {
        $bausteine = $this->config['bausteine'] ?? [];

        // 1. PluginFinder: schon in konfigurieren(), weil die Prüfung die Treiber braucht
        $this->verbindungen = new ConnectionManager($this->config['verbindungen'], $this->finder, $this->eigeneConnectoren);
        $schemaCache        = new SchemaCache($this->projektOrdner . '/cache/schema.php',
                                              (int) ($this->config['schema']['cacheSekunden'] ?? 60));
        $this->codecs       = new CodecRegistry($this->finder, array_values($bausteine['abschalten'] ?? []), $this->eigeneCodecs);
        $this->treiber      = new DriverFactory($this->verbindungen, $schemaCache, $this->config['ressourcen']);
    }

    /**
     * Pfad → Route. Unbekannte Ressource → 404 mit der Liste der Ressourcen. Ist die Anmeldung an,
     * bekommt diese Liste nur, wer angemeldet ist: Ein Fremder erfährt sonst, welche Tabellen es gibt.
     */
    private function routeFinden(Request $request): Route
    {
        try {
            return (new Router($this->treiber->ressourcen()))->route($request);
        } catch (HttpFehler $e) {
            if ($this->anmeldungAktiv() && $request->methode !== 'OPTIONS') {
                $this->tokenWaechter()->pruefen($request, Kontext::anonym());   // 401 ohne gültigen Token
            }
            throw $e;
        }
    }

    /**
     * Wer fragt? Ohne Anmeldung immer anonym, und keine Sicherheitsklasse außer dem Kontext wird geladen.
     * POST /_login ist immer offen, sonst könnte sich niemand einen Token holen.
     * Ab S1 übernimmt das der SecurityCore mit allen Wächtern.
     */
    private function sicherheit(Request $request, Route $route): Kontext
    {
        $kontext = Kontext::anonym();
        if ($this->anmeldungAktiv() && $route->art !== 'login') {
            $this->tokenWaechter()->pruefen($request, $kontext);   // 401 ohne gültigen Token
        }
        return $kontext;
    }

    /** Erzeugt nur den einen Controller, der gebraucht wird. */
    private function controllerFuer(Route $route): Controller
    {
        return match ($route->art) {
            'ressource'  => new ResourceController(
                $this->treiber,
                $this->codecs,
                new QueryParser($this->config['grenzen']['limitStandard'], $this->config['grenzen']['limitMaximum']),
                new ReferenceChecker($this->treiber),
                $this->config['ressourcen'],
            ),
            'uebersicht' => new OverviewController($this->treiber),
            'login'      => new LoginController($this->config['sicherheit'] ?? [], $this->verbindungen,
                                                ($this->config['debug'] ?? false) === true),
            // _hilfe, _openapi und _convert kommen mit P3 und P4
            default      => throw new HttpFehler(404, "\"$route->art\" gibt es in dieser Version noch nicht."),
        };
    }

    /**
     * CORS: Nur Webseiten aus cors.erlaubteUrspruenge dürfen die API per JavaScript von einer ANDEREN
     * Adresse aus aufrufen. "*" wäre riskant: Jede Webseite, die jemand im internen Netz öffnet,
     * könnte sonst per JavaScript Daten lesen und ändern. Ein fremder Origin bekommt keine CORS-Header.
     */
    private function cors(?Request $request, Response $antwort): Response
    {
        $aktiv      = $this->anmeldungAktiv();
        $headerName = $aktiv ? (string) $this->config['sicherheit']['header']['name'] : '';

        $ursprung = $request?->header('origin') ?? '';
        if (in_array($ursprung, $this->config['cors']['erlaubteUrspruenge'] ?? [], true)) {
            $antwort->mitHeader('Access-Control-Allow-Origin', $ursprung)
                    ->mitHeader('Access-Control-Allow-Methods', 'GET, POST, PUT, PATCH, DELETE, OPTIONS')
                    ->mitHeader('Access-Control-Allow-Headers', 'Content-Type, X-HTTP-Method-Override'
                                                                 . ($aktiv ? ", $headerName" : ''))
                    ->mitHeader('Access-Control-Expose-Headers', 'Location');
        }

        // Die Antwort hängt vom Origin (und bei Anmeldung vom Token) ab → Caches dürfen sie nicht vermischen
        $antwort->mitHeader('Vary', $aktiv ? "Origin, $headerName" : 'Origin');
        if ($aktiv && $antwort->headerWert('Cache-Control') === null) {
            $antwort->mitHeader('Cache-Control', 'private');   // no-store vom LoginController bleibt
        }
        return $antwort;
    }

    private function anmeldungAktiv(): bool
    {
        return ($this->config['sicherheit']['aktiv'] ?? false) === true;
    }

    private function tokenWaechter(): TokenWaechter
    {
        return new TokenWaechter($this->config['sicherheit'], $this->verbindungen);
    }
}
