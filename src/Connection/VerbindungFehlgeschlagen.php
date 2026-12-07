<?php

namespace Gateway\Connection;

class VerbindungFehlgeschlagen extends \Exception
{

    /**
     * @param string $name
     */
    public function __construct(string $name)
    {
    }
}