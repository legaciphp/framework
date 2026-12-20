<?php

namespace Tests\Feature;

use Legaci\Core\Application;
use Legaci\Http\Input;
use Legaci\Http\Preconditions;
use Legaci\OpenApi\Generator;
use Legaci\Routing\Attributes\Get;
use Legaci\Routing\Attributes\Post;
use Legaci\Routing\Attributes\Put;
use Legaci\Routing\Router;
use Legaci\Testing\MakesRequests;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\JsonResponse;

final class Memo
{
    public function __construct(public int $id, public string $body)
    {
    }
}

final class MemoInput implements Input
{
    public function __construct(public string $body)
    {
    }
}

final class MemoController
{
    /** @var array<int, Memo> */
    public static array $memos = [];

    #[Get('/memos/{id}', name: 'memos.show', errors: [404])]
    public function show(int $id): Memo
    {
        return self::$memos[$id] ?? abort(404);
    }

    #[Get('/cached-memos/{id}', name: 'memos.cached')]
    public function cached(int $id): JsonResponse
    {
        return new JsonResponse(['id' => $id], 200, ['Cache-Control' => 'public, max-age=60']);
    }

    #[Post('/memos', name: 'memos.store')]
    public function store(MemoInput $input): Memo
    {
        return self::$memos[3] = new Memo(3, $input->body);
    }

    #[Put('/memos/{id}', name: 'memos.update')]
    public function update(int $id, MemoInput $input, Preconditions $preconditions): Memo
    {
        $preconditions->check(self::$memos[$id]);

        return self::$memos[$id] = new Memo($id, $input->body);
    }

    #[Put('/strict-memos/{id}', name: 'memos.update_strict')]
    public function updateStrict(int $id, MemoInput $input, Preconditions $preconditions): Memo
    {
        $preconditions->check(self::$memos[$id], required: true);

        return self::$memos[$id] = new Memo($id, $input->body);
    }
}

class ConditionalRequestsTest extends TestCase
{
    use MakesRequests;

    protected function createApplication(): Application
    {
        MemoController::$memos = [1 => new Memo(1, 'first'), 2 => new Memo(2, 'second')];
        $app = new Application(sys_get_temp_dir().'/legaci-conditional-test');
        $app->make(Router::class)->registerController(MemoController::class);

        return $app;
    }

    public function test_a_get_answers_with_an_etag_that_differs_per_resource(): void
    {
        $first = $this->get('/memos/1')->assertOk()->response->getEtag();
        $second = $this->get('/memos/2')->assertOk()->response->getEtag();

        $this->assertMatchesRegularExpression('/^"[0-9a-f]{32}"$/', (string) $first);
        $this->assertNotSame($first, $second);
    }

    public function test_the_etag_is_written_exactly_as_symfony_would_write_it(): void
    {
        // The kernel writes the header itself to skip a slow Cache-Control rebuild; if
        // Symfony's header bag ever changes, this catches the difference.
        foreach (['/memos/1', '/cached-memos/1'] as $uri) {
            $response = $this->withoutContractChecks()->get($uri)->response;
            $expected = clone $response;
            $expected->headers->remove('ETag');
            $expected->headers->set('ETag', (string) $response->getEtag());

            $this->assertSame($expected->headers->allPreserveCase(), $response->headers->allPreserveCase(), $uri);
        }

        $this->assertSame('max-age=60, public', $response->headers->get('Cache-Control'), 'The action\'s own Cache-Control is kept.');
    }

    public function test_a_matching_if_none_match_answers_304_without_a_body(): void
    {
        $etag = $this->get('/memos/1')->response->getEtag();

        $response = $this->get('/memos/1', [], ['If-None-Match' => $etag])->assertStatus(304);

        $this->assertSame('', $response->response->getContent());
        $this->assertSame($etag, $response->response->getEtag());
    }

    public function test_a_stale_if_none_match_answers_the_full_body(): void
    {
        $etag = $this->get('/memos/1')->response->getEtag();
        MemoController::$memos[1] = new Memo(1, 'edited');

        $this->get('/memos/1', [], ['If-None-Match' => $etag])->assertOk()->assertJsonPath('body', 'edited');
    }

    public function test_errors_and_writes_carry_no_etag(): void
    {
        $this->get('/memos/9')->assertNotFound()->assertHeaderMissing('ETag');
        $this->post('/memos', ['body' => 'third'])->assertHeaderMissing('ETag');
    }

    public function test_a_write_with_the_current_etag_goes_ahead(): void
    {
        $etag = $this->get('/memos/1')->response->getEtag();

        $this->put('/memos/1', ['body' => 'edited'], ['If-Match' => $etag])->assertOk()->assertJsonPath('body', 'edited');
    }

    public function test_a_write_with_a_stale_etag_answers_412_and_changes_nothing(): void
    {
        $etag = $this->get('/memos/1')->response->getEtag();
        MemoController::$memos[1] = new Memo(1, 'someone else');

        $this->put('/memos/1', ['body' => 'mine'], ['If-Match' => $etag])->assertStatus(412);
        $this->assertSame('someone else', MemoController::$memos[1]->body);
    }

    public function test_if_match_takes_a_list_or_a_wildcard(): void
    {
        $etag = $this->get('/memos/1')->response->getEtag();

        $this->put('/memos/1', ['body' => 'a'], ['If-Match' => '"stale", '.$etag])->assertOk();
        $this->put('/memos/1', ['body' => 'b'], ['If-Match' => '*'])->assertOk();
    }

    public function test_a_write_without_if_match_goes_ahead_unless_it_is_required(): void
    {
        $this->put('/memos/1', ['body' => 'a'])->assertOk();
        $this->put('/strict-memos/1', ['body' => 'b'])->assertStatus(428);

        $etag = $this->get('/memos/1')->response->getEtag();
        $this->put('/strict-memos/1', ['body' => 'b'], ['If-Match' => $etag])->assertOk();
    }

    public function test_openapi_lists_412_and_428_only_for_actions_that_check_preconditions(): void
    {
        $paths = $this->app()->make(Generator::class)->generate()['paths'];

        $this->assertArrayHasKey('412', $paths['/memos/{id}']['put']['responses']);
        $this->assertArrayHasKey('428', $paths['/memos/{id}']['put']['responses']);
        $this->assertArrayNotHasKey('412', $paths['/memos/{id}']['get']['responses']);
        $this->assertArrayNotHasKey('412', $paths['/memos']['post']['responses']);
    }
}
