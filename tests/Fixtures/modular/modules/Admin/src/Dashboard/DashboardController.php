<?php

namespace Admin\Dashboard;

use Legaci\Routing\Attributes\Get;

final class DashboardController
{
    #[Get('/dashboard')]
    public function __invoke(): array
    {
        return ['admin' => true];
    }
}
