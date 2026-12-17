<?php

namespace Legaci\Support\Facades;

class Route extends Facade
{
    protected static function getFacadeAccessor(): string
    {
        return \Legaci\Routing\Router::class;
    }
}
