<?php
declare(strict_types=1);

namespace Gateway\Http\Controller;

use Gateway\Driver\DriverFactory;
use Gateway\Http\HttpFehler;
use Gateway\Http\Request;
use Gateway\Http\Response;
use Gateway\Http\Route;
use Gateway\Mapping\FieldMapper;
use Gateway\Security\Kontext;

/**
 * GET api.php ohne Ressource: alle Ressourcen mit URL und Feldern (Datentyp, Grenzen, Pflicht, Verweise).
 * So kann jeder Client nachsehen, was es gibt. Mit Anmeldung steht dazu, wer angemeldet ist.
 * Die Schemas kommen aus dem SchemaCache, die Übersicht braucht also meist keine Datenbankabfrage.
 */
final class OverviewController implements Controller
{
    public function __construct(private readonly DriverFactory $treiber)
    {
    }

    public function handle(Request $request, Route $route, Kontext $kontext): Response
    {
        if ($request->methode !== 'GET') {
            throw new HttpFehler(405, 'Auf der Übersicht ist nur GET erlaubt.', [], ['Allow' => 'GET, OPTIONS']);
        }

        $uebersicht = [];
        foreach ($this->treiber->ressourcen() as $name) {
            $mapper = new FieldMapper($this->treiber->fuer($name)->schema());
            $uebersicht[$name] = ['url' => $request->basisUrl() . "/$name", 'felder' => $mapper->felder()];
        }

        $wer = $kontext->principal();
        $angemeldet = $wer->istAnonym() ? [] : ['angemeldet' => ['name' => $wer->name, 'email' => $wer->email]];

        return Response::json(200, $angemeldet + ['ressourcen' => $uebersicht]);
    }
}
