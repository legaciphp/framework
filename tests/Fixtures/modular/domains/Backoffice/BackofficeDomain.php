<?php

namespace Domains\Backoffice;

use Legaci\Modules\Domain;

final class BackofficeDomain extends Domain
{
    protected ?string $host = 'admin.example.test';

    protected array $dependsOn = [\Domains\Content\ContentDomain::class];
}
