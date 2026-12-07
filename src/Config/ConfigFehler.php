<?php
declare(strict_types=1);

namespace Gateway\Config;

use RuntimeException;
final class ConfigFehler extends RuntimeException
{
    /** @var list<string> $fehler */
    private array $fehler = [];

    public function __construct(array ...$fehler){
        parent::__construct(implode(" | ", $fehler));
        $this->fehler = $fehler;
    }

    /** @return list<string>*/
    public function fehler(): array{
        return $this->fehler;
    }
}