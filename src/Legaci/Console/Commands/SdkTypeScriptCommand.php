<?php

namespace Legaci\Console\Commands;

use Legaci\Console\Command;
use Legaci\Sdk\TypeScriptGenerator;
use Symfony\Component\Console\Output\OutputInterface;

class SdkTypeScriptCommand extends Command
{
    protected string $signature = 'sdk:typescript {--output= : Write the client to this file instead of printing it} {--api-version= : The API version, the latest by default}';

    protected string $description = 'Generate a typed TypeScript client for the API';

    public function handle(TypeScriptGenerator $generator): int
    {
        $code = $generator->generate($this->option('api-version'));

        if ($path = $this->option('output')) {
            if (! is_dir(dirname($path))) {
                mkdir(dirname($path), 0755, true);
            }

            file_put_contents($path, $code);
            $this->info("TypeScript client written to [$path].");
        } else {
            $this->output->write($code, false, OutputInterface::OUTPUT_RAW);
        }

        return self::SUCCESS;
    }
}
