<?php

namespace Domains\Content;

use Domains\Identity\IdentityDomain;
use Legaci\Modules\Domain;

final class ContentDomain extends Domain
{
    protected string $prefix = '/content';

    protected array $dependsOn = [IdentityDomain::class];
}
