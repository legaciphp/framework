<?php

namespace Legaci\Support\Facades;

class Artisan extends Facade
{
    protected static function getFacadeAccessor(): string
    {
        return \Legaci\Console\Kernel::class;
    }
}
