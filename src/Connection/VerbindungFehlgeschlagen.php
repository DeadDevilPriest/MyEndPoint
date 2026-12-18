<?php
declare(strict_types=1);
namespace Gateway\Connection;

use RuntimeException;

final class VerbindungFehlgeschlagen extends RuntimeException
{
    private string $verbindungsfehler;
    /**
     * @param string $name
     */
    public function __construct(string $name)
    {
        parent::__construct("Verbindung \"$name\" fehlgeschlagen.");
        $this->verbindungsfehler = $name;
    }


}