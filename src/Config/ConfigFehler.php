<?php
namespace Gateway\Config;

use RuntimeException;
final class ConfigFehler extends RuntimeException
{
    /** @var Fehlerliste */
    private list<string> $fehler = [];

    public function __construct(string ...$fehler){
        $this->fehler = $fehler;
    }

    public function fehler(): list<string>{
        return $this->$fehler;
    }
}