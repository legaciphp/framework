<?php

namespace Legaci\Tenancy;

/**
 * The tenant a request, job, or command acts for: its row's ID, the key
 * requests name it by, such as a slug, and the rest of its row.
 */
final class Tenant
{
    /**
     * @param  array<string, mixed>  $attributes  Its row in the tenants table
     */
    public function __construct(
        public readonly int|string $id,
        public readonly string $key,
        public readonly array $attributes = [],
    ) {
    }
}
