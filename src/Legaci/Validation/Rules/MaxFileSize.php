<?php

namespace Legaci\Validation\Rules;

use Attribute;
use Symfony\Component\HttpFoundation\File\UploadedFile;

/**
 * Limits an uploaded file's size in kilobytes: #[MaxFileSize(2048)] allows
 * up to 2 MB. On a list of files, it limits each file. PHP's own
 * upload_max_filesize and post_max_size still apply first.
 */
#[Attribute(Attribute::TARGET_PARAMETER | Attribute::TARGET_PROPERTY)]
final class MaxFileSize implements Rule
{
    public function __construct(public int $kilobytes, public ?string $message = null)
    {
    }

    public function validate(mixed $value): ?string
    {
        foreach (is_array($value) ? $value : [$value] as $file) {
            if ($file instanceof UploadedFile && (int) $file->getSize() > $this->kilobytes * 1024) {
                return $this->message ?? "Must be at most {$this->kilobytes} KB.";
            }
        }

        return null;
    }
}
