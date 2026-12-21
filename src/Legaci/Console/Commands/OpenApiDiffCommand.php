<?php

namespace Legaci\Console\Commands;

use Legaci\Console\Command;
use Legaci\OpenApi\Change;
use Legaci\OpenApi\Diff;
use Legaci\OpenApi\Generator;

class OpenApiDiffCommand extends Command
{
    protected string $signature = 'openapi:diff {base : The OpenAPI document clients were built from, such as one openapi:export wrote at the last release} {--against= : Compare with this document instead of the app\'s own} {--api-version= : The API version, the latest by default}';

    protected string $description = 'List the changes since an OpenAPI document, and fail when one can break its clients';

    public function handle(Generator $generator, Diff $diff): int
    {
        $base = $this->read((string) $this->argument('base'));

        if ($base === null) {
            return self::FAILURE;
        }

        $against = $this->option('against');
        $current = $against === null
            ? json_decode((string) json_encode($generator->generate($this->option('api-version'))), true)
            : $this->read((string) $against);

        if ($current === null) {
            return self::FAILURE;
        }

        $changes = $diff->compare($base, $current);
        $groups = [
            Change::BREAKING => 'Breaking changes',
            Change::SUNSET => 'Removed after their sunset',
            Change::COMPATIBLE => 'Compatible changes',
        ];

        foreach ($groups as $kind => $title) {
            $group = array_filter($changes, fn (Change $change) => $change->kind === $kind);

            if ($group !== []) {
                $kind === Change::BREAKING ? $this->error("$title:") : $this->info("$title:");

                foreach ($group as $change) {
                    $this->line("  $change");
                }

                $this->line('');
            }
        }

        $breaking = count(array_filter($changes, fn (Change $change) => $change->kind === Change::BREAKING));

        if ($breaking > 0) {
            $this->error($breaking === 1 ? '1 change can break existing clients.' : "$breaking changes can break existing clients.");

            return self::FAILURE;
        }

        $this->info($changes === [] ? 'No changes.' : 'Existing clients keep working.');

        return self::SUCCESS;
    }

    private function read(string $path): ?array
    {
        $document = is_file($path) ? json_decode((string) file_get_contents($path), true) : null;

        if (! is_array($document) || ! isset($document['paths'])) {
            $this->error("[$path] isn't an OpenAPI document; write one with php legaci openapi:export --output=$path.");

            return null;
        }

        return $document;
    }
}
