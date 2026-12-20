<?php

namespace Legaci\Tenancy;

use Closure;
use Legaci\Auth\Auth;
use Legaci\Http\Exceptions\HttpException;
use Legaci\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Route middleware, aliased "tenant": finds the tenant the request names,
 * as config('tenancy.identify') says, and acts for it for the rest of the
 * request. A request that names none is answered 400, and an unknown
 * tenant 404. A signed-in user must be a member, or is answered 403;
 * that's checked here and again by "auth", so either may come first.
 * With "claim", put "auth" first, since the token names the tenant.
 */
class IdentifyTenant
{
    public function __construct(protected Tenancy $tenancy, protected Auth $auth)
    {
    }

    public function handle(Request $request, Closure $next): Response
    {
        $key = match ($this->tenancy->identifiedBy()) {
            'header' => $request->headers->get($this->tenancy->header()),
            'subdomain' => $this->subdomain($request->getHost()),
            'path' => $request->attributes->get('_route_params', [])['tenant'] ?? null,
            'claim' => $this->auth->claim('tenant'),
            default => throw new \LogicException("Unknown tenancy.identify [{$this->tenancy->identifiedBy()}]; use header, subdomain, path, or claim."),
        };

        if (! is_scalar($key) || (string) $key === '') {
            throw new HttpException(400, match ($this->tenancy->identifiedBy()) {
                'header' => "Name the tenant in the {$this->tenancy->header()} header.",
                'subdomain' => 'Use a tenant\'s subdomain.',
                'claim' => 'The token names no tenant.',
                default => 'Name the tenant in the path.',
            });
        }

        $this->tenancy->set($this->tenancy->find((string) $key) ?? throw new HttpException(404, 'Tenant not found.'));
        $this->tenancy->authorize($this->auth);

        return $next($request);
    }

    /**
     * "acme" from "acme.example.com"; null for the bare domain, another
     * domain, or a deeper subdomain.
     */
    private function subdomain(string $host): ?string
    {
        $suffix = '.'.strtolower($this->tenancy->domain());
        $host = strtolower($host);

        if (! str_ends_with($host, $suffix)) {
            return null;
        }

        $label = substr($host, 0, -strlen($suffix));

        return $label !== '' && ! str_contains($label, '.') ? $label : null;
    }
}
