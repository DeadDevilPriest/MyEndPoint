<?php
declare(strict_types=1);

namespace Gateway\Config;

use RuntimeException;

/**
 * Die Konfiguration ist fehlerhaft. Wird im ErrorHandler zu 500, die Liste steht nur bei debug in der Antwort.
 */
final class ConfigFehler extends RuntimeException
{
    /** @var list<string> */
    private array $fehler;

    /**
     * Variadisch wie String... in Java: new ConfigFehler('a') oder new ConfigFehler(...$liste).
     */
    public function __construct(string ...$fehler)
    {
        parent::__construct(implode(' | ', $fehler));
        $this->fehler = array_values($fehler);
    }

    /** @return list<string> */
    public function fehler(): array
    {
        return $this->fehler;
    }
}
