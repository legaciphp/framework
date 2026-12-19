<?php

namespace Tests\Feature;

use Legaci\Core\Application;
use Legaci\Http\Input;
use Legaci\OpenApi\Generator;
use Legaci\Routing\Attributes\Post;
use Legaci\Routing\Router;
use Legaci\Sdk\TypeScriptGenerator;
use Legaci\Storage\Disk;
use Legaci\Storage\Storage;
use Legaci\Testing\MakesRequests;
use Legaci\Validation\Rules\FileType;
use Legaci\Validation\Rules\ListOf;
use Legaci\Validation\Rules\MaxFileSize;
use Legaci\Validation\Rules\Trim;
use League\Flysystem\Local\LocalFilesystemAdapter;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\File\UploadedFile;

final class AvatarInput implements Input
{
    public function __construct(
        #[FileType(['image/png', 'image/jpeg']), MaxFileSize(1)] public UploadedFile $avatar,
        #[Trim] public string $caption = '',
        #[ListOf(UploadedFile::class), FileType('text/*')] public array $notes = [],
    ) {
    }
}

final class AttachmentsInput implements Input
{
    public function __construct(#[ListOf(UploadedFile::class)] public array $files)
    {
    }
}

final class Avatar
{
    public function __construct(public string $path, public string $url, public string $caption, public int $size, public int $notes)
    {
    }
}

final class AvatarController
{
    #[Post('/avatars', name: 'avatars.store', status: 201)]
    public function store(AvatarInput $input, Disk $disk): Avatar
    {
        $path = $disk->putFile('avatars', $input->avatar);

        return new Avatar($path, $disk->url($path), $input->caption, $disk->size($path), count($input->notes));
    }

    #[Post('/attachments', name: 'attachments.store')]
    public function attach(AttachmentsInput $input): array
    {
        return ['count' => count($input->files)];
    }
}

class UploadTest extends TestCase
{
    private const PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==';

    use MakesRequests;

    private string $root;

    protected function createApplication(): Application
    {
        $this->root = sys_get_temp_dir().'/legaci-uploads-'.bin2hex(random_bytes(4));
        $app = new Application(sys_get_temp_dir().'/legaci-upload-test');
        config(['app.field_case' => 'snake', 'storage' => ['disks' => [
            'local' => ['driver' => 'local', 'root' => $this->root, 'url' => 'https://cdn.test/files'],
            'mirror' => ['adapter' => fn () => new LocalFilesystemAdapter($this->root.'/mirror')],
            'broken' => ['adapter' => fn () => 'not an adapter'],
        ]]]);
        $app->make(Router::class)->registerController(AvatarController::class);

        return $app;
    }

    public function test_an_upload_is_validated_by_its_bytes_and_stored_under_a_random_name(): void
    {
        $png = base64_decode(self::PNG);

        $avatar = $this->post('/avatars', [
            'avatar' => $this->fakeFile('Me Smiling.PNG', $png),
            'caption' => '  Hello  ',
            'notes' => [$this->fakeFile('a.txt', 'first'), $this->fakeFile('b.txt', 'second')],
        ])->assertCreated()->json();

        $this->assertMatchesRegularExpression('#^avatars/[0-9a-f]{40}\.png$#', $avatar['path']);
        $this->assertSame("https://cdn.test/files/{$avatar['path']}", $avatar['url']);
        $this->assertSame(['Hello', strlen($png), 2], [$avatar['caption'], $avatar['size'], $avatar['notes']]);
        $this->assertSame($png, file_get_contents("{$this->root}/{$avatar['path']}"));

        // The extension follows the bytes: a PNG named like a script, or a nameless Blob.
        $this->assertStringEndsWith('.png', $this->post('/avatars', ['avatar' => $this->fakeFile('shell.php', $png)])->json('path'));
        $this->assertStringEndsWith('.png', $this->post('/avatars', ['avatar' => $this->fakeFile('blob', $png)])->json('path'));
    }

    public function test_files_of_the_wrong_kind_or_size_or_sent_as_json_are_invalid(): void
    {
        $png = base64_decode(self::PNG);

        // The name and claimed type say PNG, but the bytes are text.
        $this->post('/avatars', ['avatar' => $this->fakeFile('fake.png', 'just text', 'image/png')])
            ->assertInvalid(['avatar' => 'Must be a file of type image/png, image/jpeg.']);
        $this->post('/avatars', ['avatar' => $this->fakeFile('big.png', $png.str_repeat("\0", 1024))])
            ->assertInvalid(['avatar' => 'Must be at most 1 KB.']);
        $this->post('/avatars', ['avatar' => $this->fakeFile('me.png', $png), 'notes' => [$this->fakeFile('a.txt', 'ok'), $this->fakeFile('b.png', $png)]])
            ->assertInvalid(['notes' => 'Must be a file of type text/*.']);
        $this->post('/avatars', ['avatar' => 'iVBORw0KGgo='])
            ->assertInvalid(['avatar' => 'Must be a file, sent as multipart/form-data.']);
        $this->post('/avatars', ['caption' => 'No file'])->assertInvalid(['avatar' => 'This field is required.']);
    }

    public function test_openapi_and_the_client_send_files_as_a_multipart_form(): void
    {
        $document = json_decode(json_encode($this->app()->make(Generator::class)->generate()), true);
        $body = $document['paths']['/avatars']['post']['requestBody']['content'];

        $this->assertSame(['multipart/form-data'], array_keys($body));
        $this->assertSame(['multipart/form-data'], array_keys($document['paths']['/attachments']['post']['requestBody']['content']));
        $this->assertSame(['type' => 'string', 'format' => 'binary'], $document['components']['schemas']['AvatarInput']['properties']['avatar']);
        $this->assertSame(['type' => 'array', 'items' => ['type' => 'string', 'format' => 'binary'], 'default' => []], $document['components']['schemas']['AvatarInput']['properties']['notes']);

        $client = $this->app()->make(TypeScriptGenerator::class)->generate();
        $this->assertStringContainsString("export interface AvatarInput {\n  avatar: Blob;\n  caption?: string;\n  notes?: Blob[];\n}", $client);
        $this->assertStringContainsString("this.#send<Avatar>('POST', `/avatars`, { body, form: true }", $client);
    }

    public function test_disks_come_from_config_with_adapters_for_anything_besides_local(): void
    {
        $storage = $this->app()->make(Storage::class);
        $storage->disk('mirror')->put('notes/today.txt', 'Hello');

        $this->assertSame('Hello', file_get_contents("{$this->root}/mirror/notes/today.txt"));
        $this->assertSame('https://cdn.test/files/a%20b/c%23d.png', $storage->disk()->url('a b/c#d.png'));

        $this->expectExceptionMessage("Storage disk [broken]'s adapter closure must return a League\\Flysystem\\FilesystemAdapter.");
        $storage->disk('broken');
    }
}
