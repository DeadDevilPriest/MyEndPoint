<?php

namespace Gateway\Connector;

interface Connector
{
    public static function typ(): string;
    public static function verfuegbar(): boolean;
    public function verbinden(array $config): object;
}