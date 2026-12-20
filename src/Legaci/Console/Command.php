<?php

namespace Legaci\Console;

use Legaci\Core\Application;
use Symfony\Component\Console\Command\Command as SymfonyCommand;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * A Symfony console command defined by a $signature such as
 * "mail:send {user : The user ID} {--queue=default}" and a handle() method
 * whose dependencies are injected.
 */
abstract class Command extends SymfonyCommand
{
    protected string $signature = '';

    protected string $description = '';

    protected Application $app;

    protected InputInterface $input;

    protected SymfonyStyle $output;

    public function __construct()
    {
        parent::__construct(strtok($this->signature, " \t\n") ?: null);

        $this->setDescription($this->description);
        $this->configureUsingSignature();
    }

    public function setLegaci(Application $app): void
    {
        $this->app = $app;
    }

    protected function configureUsingSignature(): void
    {
        preg_match_all('/\{\s*(.*?)\s*\}/s', $this->signature, $matches);

        foreach ($matches[1] as $token) {
            [$token, $description] = array_map('trim', array_pad(explode(' : ', $token, 2), 2, ''));

            if (str_starts_with($token, '--')) {
                $this->addOptionFromToken(substr($token, 2), $description);
            } else {
                $this->addArgumentFromToken($token, $description);
            }
        }
    }

    protected function addArgumentFromToken(string $token, string $description): void
    {
        $parts = explode('=', $token, 2);
        [$token, $default] = [$parts[0], $parts[1] ?? null];
        $mode = $default !== null || str_contains($token, '?') ? InputArgument::OPTIONAL : InputArgument::REQUIRED;

        if (str_contains($token, '*')) {
            $mode |= InputArgument::IS_ARRAY;
            $default = $default === null ? null : [$default];
        }

        $this->addArgument(trim($token, '?*'), $mode, $description, $default);
    }

    protected function addOptionFromToken(string $token, string $description): void
    {
        $parts = explode('=', $token, 2);
        [$token, $default] = [$parts[0], $parts[1] ?? null];
        $shortcut = null;
        $name = $token;

        if (str_contains($token, '|')) {
            [$shortcut, $name] = explode('|', $token, 2);
        }

        $mode = $default === null ? InputOption::VALUE_NONE : InputOption::VALUE_OPTIONAL;

        $this->addOption($name, $shortcut, $mode, $description, $default === '' ? null : $default);
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $this->input = $input;
        $this->output = new SymfonyStyle($input, $output);

        return (int) ($this->app->call([$this, 'handle']) ?? self::SUCCESS);
    }

    public function argument(?string $key = null): mixed
    {
        return $key === null ? $this->input->getArguments() : $this->input->getArgument($key);
    }

    public function option(?string $key = null): mixed
    {
        return $key === null ? $this->input->getOptions() : $this->input->getOption($key);
    }

    public function line(string $message): void
    {
        $this->output->writeln($message);
    }

    public function info(string $message): void
    {
        $this->output->writeln("<info>$message</info>");
    }

    public function comment(string $message): void
    {
        $this->output->writeln("<comment>$message</comment>");
    }

    public function error(string $message): void
    {
        $this->output->writeln("<error>$message</error>");
    }

    public function table(array $headers, array $rows): void
    {
        $this->output->table($headers, $rows);
    }
}
