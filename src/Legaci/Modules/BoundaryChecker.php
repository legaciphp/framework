<?php

namespace Legaci\Modules;

use FilesystemIterator;
use PhpToken;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * Checks that modules use each other only through what they publish. A
 * module may use another module's Events\ classes and its <Name>Module
 * class freely, its Contracts\ classes only after listing it in $dependsOn,
 * and nothing else. A module may depend on a module in another domain only
 * when its domain lists that domain. kernel/ may use no module, and neither
 * modules nor domains may depend on each other in a cycle.
 *
 * It reads class names from the source (imports, qualified names, and
 * fully qualified names), so it needs no running app and loads no code.
 */
final class BoundaryChecker
{
    /**
     * @param  array<string, array{path: string, dependsOn: list<string>, domain?: string}>  $modules  By module name, which is also its namespace
     * @param  string|null  $kernel  The kernel/ directory
     * @param  array<string, list<string>>  $domains  Each domain's name to the domains it depends on
     * @return list<string> One message per problem, each starting with "file:line: " when it has one
     */
    public function check(array $modules, ?string $kernel = null, array $domains = []): array
    {
        $problems = [];

        foreach ($domains as $name => $dependsOn) {
            foreach ($dependsOn as $dependency) {
                if (! isset($domains[$dependency])) {
                    $problems[] = "The $name domain depends on $dependency, which isn't a domain.";
                }
            }
        }

        foreach ($modules as $name => $module) {
            foreach ($module['dependsOn'] as $dependency) {
                if (! isset($modules[$dependency])) {
                    $problems[] = "$name depends on $dependency, which isn't a module.";

                    continue;
                }

                $from = $module['domain'] ?? null;
                $to = $modules[$dependency]['domain'] ?? null;

                if ($from !== $to && ! in_array($to, $domains[$from] ?? [], true)) {
                    $problems[] = "$name depends on $dependency, but the $from domain doesn't list the $to domain in \$dependsOn.";
                }
            }
        }

        foreach ($this->cycles(array_map(fn (array $dependsOn) => ['dependsOn' => $dependsOn], $domains)) as $cycle) {
            $problems[] = 'Domains depend on each other in a cycle: '.implode(' -> ', $cycle).'.';
        }

        foreach ($this->cycles($modules) as $cycle) {
            $problems[] = 'Modules depend on each other in a cycle: '.implode(' -> ', $cycle).'.';
        }

        foreach ($modules as $name => $module) {
            foreach ($this->files($module['path']) as $file) {
                foreach ($this->references($file) as [$class, $line]) {
                    $target = strstr($class, '\\', true);

                    if ($target === false || $target === $name || ! isset($modules[$target])) {
                        continue;
                    }

                    $rest = substr($class, strlen($target) + 1);

                    if ($rest === $target.'Module' || str_starts_with($rest, 'Events\\')) {
                        continue;
                    }

                    if (str_starts_with($rest, 'Contracts\\')) {
                        if (! in_array($target, $module['dependsOn'], true)) {
                            $problems[] = "$file:$line: $name uses $class but doesn't list {$target}Module in \$dependsOn.";
                        }

                        continue;
                    }

                    $problems[] = "$file:$line: $name uses $class, which is internal to $target. Use its Contracts or Events instead.";
                }
            }
        }

        foreach ($kernel === null ? [] : $this->files($kernel) as $file) {
            foreach ($this->references($file) as [$class, $line]) {
                $target = strstr($class, '\\', true);

                if ($target !== false && isset($modules[$target])) {
                    $problems[] = "$file:$line: kernel/ uses $class, but kernel/ may not use any module.";
                }
            }
        }

        return array_values(array_unique($problems));
    }

    /**
     * @return list<list<string>> Each cycle as module names, ending where it started
     */
    private function cycles(array $modules): array
    {
        $cycles = [];
        $done = [];

        $visit = function (string $name, array $path) use (&$visit, &$cycles, &$done, $modules): void {
            /** @var list<string> $path */
            if (($at = array_search($name, $path, true)) !== false) {
                $cycles[] = [...array_slice($path, $at), $name];

                return;
            }

            if (isset($done[$name]) || ! isset($modules[$name])) {
                return;
            }

            foreach ($modules[$name]['dependsOn'] as $dependency) {
                $visit($dependency, [...$path, $name]);
            }

            $done[$name] = true;
        };

        foreach (array_keys($modules) as $name) {
            $visit($name, []);
        }

        return $cycles;
    }

    /**
     * @return list<string>
     */
    private function files(string $directory): array
    {
        if (! is_dir($directory)) {
            return [];
        }

        $files = [];

        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS)) as $file) {
            if ($file->getExtension() === 'php') {
                $files[] = $file->getPathname();
            }
        }

        sort($files);

        return $files;
    }

    /**
     * Every class name a file refers to, fully resolved, with its line.
     *
     * @return list<array{string, int}>
     */
    private function references(string $file): array
    {
        $tokens = array_values(array_filter(PhpToken::tokenize((string) file_get_contents($file)), fn (PhpToken $token) => ! $token->isIgnorable()));
        $count = count($tokens);
        $namespace = '';
        $aliases = [];
        $references = [];
        $depth = 0;

        for ($i = 0; $i < $count; $i++) {
            $token = $tokens[$i];

            if ($token->is(['{', T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES])) {
                $depth++;
            } elseif ($token->is('}')) {
                $depth--;
            } elseif ($token->is(T_NAMESPACE) && $tokens[$i + 1]->is([T_STRING, T_NAME_QUALIFIED])) {
                $namespace = $tokens[++$i]->text;
                $aliases = [];
            } elseif ($token->is(T_USE) && $depth === 0 && ! $tokens[$i + 1]->is('(')) {
                // An import; "use (" is a closure's, which names no class.
                $i = $this->readImports($tokens, $i + 1, $aliases, $references);
            } elseif ($token->is(T_NAME_FULLY_QUALIFIED)) {
                $references[] = [ltrim($token->text, '\\'), $token->line];
            } elseif ($token->is(T_NAME_QUALIFIED)) {
                [$first, $rest] = explode('\\', $token->text, 2);
                $references[] = [isset($aliases[$first]) ? $aliases[$first].'\\'.$rest : ltrim("$namespace\\{$token->text}", '\\'), $token->line];
            } elseif ($token->is(T_STRING) && $depth > 0 && $tokens[$i - 1]->is(T_USE) && $namespace !== '') {
                // A trait in the class body: resolve it like any short name.
                $references[] = [$aliases[$token->text] ?? "$namespace\\{$token->text}", $token->line];
            }
        }

        return $references;
    }

    /**
     * Read one import statement, "use A\B, C\{D, E as F};", starting after "use".
     *
     * @param  list<PhpToken>  $tokens
     * @param  array<string, string>  $aliases
     * @param  list<array{string, int}>  $references
     * @return int The index of the statement's ";"
     */
    private function readImports(array $tokens, int $i, array &$aliases, array &$references): int
    {
        if ($tokens[$i]->is([T_FUNCTION, T_CONST])) {
            while (! $tokens[$i]->is(';')) {
                $i++;
            }

            return $i;
        }

        $prefix = '';

        for (; ! $tokens[$i]->is(';'); $i++) {
            $token = $tokens[$i];

            if (! $token->is([T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED])) {
                if ($token->is('}')) {
                    $prefix = '';
                }

                continue;
            }

            $name = ltrim($token->text, '\\');

            if ($tokens[$i + 1]->is(T_NS_SEPARATOR) && $tokens[$i + 2]->is('{')) {
                $prefix = $name.'\\';
                $i += 2;

                continue;
            }

            $class = $prefix.$name;
            $alias = substr((string) strrchr('\\'.$class, '\\'), 1);

            if ($tokens[$i + 1]->is(T_AS)) {
                $alias = $tokens[$i + 2]->text;
                $i += 2;
            }

            $aliases[$alias] = $class;
            $references[] = [$class, $token->line];
        }

        return $i;
    }
}
