<?php

namespace Legaci\Validation\Rules;

use Attribute;
use finfo;
use Symfony\Component\HttpFoundation\File\UploadedFile;

/**
 * Accepts uploaded files whose content is one of these types, such as
 * #[FileType(['image/png', 'image/jpeg'])] or #[FileType('image/*')]. The
 * type is read from the file's bytes, not from its name or what the client
 * claimed. On a list of files, every file must match.
 */
#[Attribute(Attribute::TARGET_PARAMETER | Attribute::TARGET_PROPERTY)]
final class FileType implements Rule
{
    /** @var list<string> */
    public readonly array $types;

    /**
     * @param  string|list<string>  $types
     */
    public function __construct(string|array $types, public ?string $message = null)
    {
        $this->types = array_values((array) $types);
    }

    public function validate(mixed $value): ?string
    {
        foreach (is_array($value) ? $value : [$value] as $file) {
            if (! $file instanceof UploadedFile || ! $this->matches((string) (new finfo(FILEINFO_MIME_TYPE))->file($file->getPathname()))) {
                return $this->message ?? 'Must be a file of type '.implode(', ', $this->types).'.';
            }
        }

        return null;
    }

    private function matches(string $type): bool
    {
        foreach ($this->types as $allowed) {
            if ($allowed === $type || (str_ends_with($allowed, '/*') && str_starts_with($type, substr($allowed, 0, -1)))) {
                return true;
            }
        }

        return false;
    }
}
