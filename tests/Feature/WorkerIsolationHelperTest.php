<?php

namespace Tests\Feature;

use Legaci\Core\Application;
use Legaci\Http\Request;
use Legaci\Routing\Router;
use Legaci\Testing\ChecksWorkerIsolation;
use PHPUnit\Framework\ExpectationFailedException;
use PHPUnit\Framework\TestCase;

class SignedInUser
{
    public ?string $name = null;
}

class WorkerIsolationHelperTest extends TestCase
{
    use ChecksWorkerIsolation;

    /** Binds SignedInUser as a singleton (leaks) or scoped (isolated). */
    private bool $leaky = false;

    protected function createApplication(): Application
    {
        $app = new Application(sys_get_temp_dir().'/legaci-isolation-test');
        $this->leaky ? $app->singleton(SignedInUser::class) : $app->scoped(SignedInUser::class);

        // Remembers the first user it sees, as a careless "current user" service would.
        $app->make(Router::class)->get('/me', function (Request $request, SignedInUser $user) {
            $user->name ??= $request->headers->get('X-User');

            return ['name' => $user->name];
        });

        return $app;
    }

    public function test_it_passes_when_per_request_state_is_scoped(): void
    {
        $this->assertRequestsAreIsolated(
            $this->request('/me', ['X-User' => 'ada']),
            $this->request('/me', ['X-User' => 'grace']),
        );
    }

    public function test_it_fails_when_a_singleton_carries_one_users_data_into_the_next_request(): void
    {
        $this->leaky = true;

        try {
            $this->assertRequestsAreIsolated(
                $this->request('/me', ['X-User' => 'ada']),
                $this->request('/me', ['X-User' => 'grace']),
            );
        } catch (ExpectationFailedException $e) {
            $this->assertStringContainsString('leaked state', $e->getMessage());
            // Grace got Ada's name back.
            $this->assertStringContainsString('"name":"grace"', $e->getComparisonFailure()->getExpectedAsString());
            $this->assertStringContainsString('"name":"ada"', $e->getComparisonFailure()->getActualAsString());

            return;
        }

        $this->fail('The helper missed a leak.');
    }
}
