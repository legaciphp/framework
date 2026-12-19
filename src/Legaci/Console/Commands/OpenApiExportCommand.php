<?php

namespace Legaci\Console\Commands;

use Legaci\Console\Command;
use Legaci\OpenApi\Generator;
use Symfony\Component\Console\Output\OutputInterface;

class OpenApiExportCommand extends Command
{
    protected string $signature = 'openapi:export {--output= : Write the document to this file instead of printing it} {--api-version= : The API version, the latest by default}';

    protected string $description = 'Export the OpenAPI document for every registered route';

    public function handle(Generator $generator): int
    {
        $json = json_encode($generator->generate($this->option('api-version')), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n";

        if ($path = $this->option('output')) {
            file_put_contents($path, $json);
            $this->info("OpenAPI document written to [$path].");
        } else {
            $this->output->write($json, false, OutputInterface::OUTPUT_RAW);
        }

        return self::SUCCESS;
    }
}
