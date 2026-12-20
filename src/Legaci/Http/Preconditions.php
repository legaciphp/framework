<?php

namespace Legaci\Http;

use Legaci\Http\Exceptions\HttpException;
use Symfony\Component\HttpFoundation\JsonResponse;

/**
 * Stops a write that would overwrite a change the client hasn't seen. A
 * GET answers with an ETag; a client sends it back in If-Match, and the
 * action checks it against the resource as it is now:
 *
 *     #[Put('/notes/{id}', name: 'notes.update')]
 *     public function update(int $id, UpdateNoteInput $input, Preconditions $preconditions): Note
 *     {
 *         $preconditions->check($this->notes->find($id));   // 412 when the note changed since
 *         // ...
 *     }
 *
 * The ETag of a value is the one a GET returning it sends, so pass the same
 * object the GET route returns.
 */
final class Preconditions
{
    public function __construct(private Request $request, private Json $json)
    {
    }

    /**
     * Answer 412 when If-Match names no ETag of $current. Without If-Match,
     * the write goes ahead, unless $required, which answers 428 instead.
     */
    public function check(mixed $current, bool $required = false): void
    {
        $ifMatch = $this->request->headers->get('If-Match');

        if ($ifMatch === null) {
            if ($required) {
                throw new HttpException(428, 'Send the If-Match header with the ETag from your last read of this resource.');
            }

            return;
        }

        $tags = array_map('trim', explode(',', $ifMatch));

        if (! in_array('*', $tags, true) && ! in_array($this->etag($current), $tags, true)) {
            throw new HttpException(412, 'The resource changed since you read it; read it again, then retry with its new ETag.');
        }
    }

    /**
     * The strong ETag a GET returning $value sends, such as "\"3f9a…\"".
     */
    public function etag(mixed $value): string
    {
        return self::tagFor((string) (new JsonResponse($this->json->normalize($value)))->getContent());
    }

    /**
     * The strong ETag of a response body.
     */
    public static function tagFor(string $content): string
    {
        return '"'.hash('xxh128', $content).'"';
    }
}
