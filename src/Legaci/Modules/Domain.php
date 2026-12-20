<?php

namespace Legaci\Modules;

/**
 * A business domain: a folder in domains/ that groups related modules, such
 * as domains/Commerce/{Billing,Orders}. It may declare itself in
 * domains/<Name>/<Name>Domain.php, in namespace Domains\<Name>:
 *
 *     final class CommerceDomain extends Domain
 *     {
 *         protected string $prefix = '/commerce';
 *
 *         protected array $dependsOn = [IdentityDomain::class];
 *     }
 *
 * Its prefix, host, and middleware apply to all of its modules' routes, in
 * front of each module's own. A module may depend on a module in another
 * domain only when its domain lists that domain in $dependsOn. Events cross
 * domains freely. A domain without a class has no prefix and no dependencies.
 */
class Domain
{
    /** URI prefix for the routes of every module in the domain. */
    protected string $prefix = '';

    /** Serve the domain's routes only on this host, unless a module sets its own. */
    protected ?string $host = null;

    /** @var list<string> Middleware for every route in the domain. */
    protected array $middleware = [];

    /** @var list<class-string<Domain>> Domains whose modules this domain's modules may depend on. */
    protected array $dependsOn = [];

    final public function __construct(private string $name)
    {
    }

    /**
     * The folder name, such as "Commerce".
     */
    public function name(): string
    {
        return $this->name;
    }

    public function prefix(): string
    {
        return $this->prefix;
    }

    public function host(): ?string
    {
        return $this->host;
    }

    public function middleware(): array
    {
        return $this->middleware;
    }

    /**
     * @return list<string> Domain names, such as "Identity"
     */
    public function dependsOn(): array
    {
        return array_map(fn (string $class) => substr((string) strrchr('\\'.$class, '\\'), 1, -strlen('Domain')), $this->dependsOn);
    }
}
