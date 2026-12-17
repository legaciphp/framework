<?php

namespace Legaci\Support\Facades;

class App extends Facade
{
    protected static function getFacadeAccessor(): string
    {
        return 'app';
    }
}
