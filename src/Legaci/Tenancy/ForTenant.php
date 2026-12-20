<?php

namespace Legaci\Tenancy;

/**
 * A job queued while acting for a tenant, stored with the tenant's ID so a
 * worker runs it for the same tenant.
 *
 * @internal
 */
final class ForTenant
{
    public function __construct(public readonly object $job, public readonly int|string $tenantId)
    {
    }
}
