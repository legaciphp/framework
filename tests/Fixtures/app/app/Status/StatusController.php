<?php

namespace App\Status;

use Legaci\Core\Application;
use Legaci\Routing\Attributes\Get;

final class StatusController
{
    #[Get('/', name: 'home')]
    public function index(): array
    {
        return ['name' => config('app.name'), 'version' => Application::VERSION];
    }
}
