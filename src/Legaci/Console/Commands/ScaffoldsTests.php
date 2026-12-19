<?php

namespace Legaci\Console\Commands;

/**
 * Writes test classes for the make: commands, on the app's Tests\TestCase
 * when it has one, as the starter does, or else on MakesRequests directly.
 */
trait ScaffoldsTests
{
    /**
     * @param  string  $path  Where the test will be written
     * @param  list<string>  $uses  Classes the test imports besides its base
     * @param  string  $doc  The class doc comment's text, one line per line
     * @param  string  $methods  The test methods, indented by four spaces
     */
    protected function testClass(string $path, string $namespace, string $class, array $uses, string $doc, string $methods): string
    {
        $setup = '';

        if (is_file($this->app->basePath('tests/TestCase.php'))) {
            $uses[] = 'Tests\\TestCase';
        } else {
            array_push($uses, 'Legaci\\Core\\Application', 'Legaci\\Testing\\MakesRequests', 'PHPUnit\\Framework\\TestCase');
            $bootstrap = str_repeat('/..', substr_count(substr(dirname($path), strlen($this->app->basePath())), DIRECTORY_SEPARATOR)).'/bootstrap/app.php';
            $setup = <<<PHP
                    use MakesRequests;

                    protected function createApplication(): Application
                    {
                        return require __DIR__.'$bootstrap';
                    }


                PHP;
        }

        sort($uses);
        $imports = implode("\n", array_map(fn (string $use) => "use $use;", array_unique($uses)));
        $doc = implode("\n", array_map(fn (string $line) => rtrim(" * $line"), explode("\n", $doc)));

        return <<<PHP
            <?php

            namespace $namespace;

            $imports

            /**
            $doc
             */
            class $class extends TestCase
            {
            $setup$methods
            }

            PHP;
    }
}
