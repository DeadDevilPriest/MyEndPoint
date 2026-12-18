<?php
declare(strict_types=1);

namespace Gateway\Http\Controller;

use Gateway\Http\HttpFehler;
use Gateway\Http\Request;
use Gateway\Http\Response;
use Gateway\Http\Route;
use Gateway\Security\Kontext;

/**
 * Gemeinsame Schnittstelle aller Controller. Der Kernel ruft jeden gleich auf, ohne zu wissen,
 * welcher es ist (Polymorphie wie bei einem Java-Interface, z. B. einem @RestController-Typ).
 */
interface Controller
{
    /**
     * @param Request $request was gefragt wurde (Body schon dekodiert, Methode schon bestimmt)
     * @param Route   $route   welche Ressource, welche ID
     * @param Kontext $kontext wer fragt
     * @throws HttpFehler bei jedem Fehler, den der Client verursacht hat
     */
    public function handle(Request $request, Route $route, Kontext $kontext): Response;
}
