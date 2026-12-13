<?php

declare(strict_types=1);

namespace ParcelMap\Cli;

use Throwable;

/**
 * Dispatches `bin/console <command> [args]` to the matching Command.
 */
final class Application
{
    /** @var array<string, Command> */
    private array $commands = [];

    public function __construct(private readonly Output $output)
    {
    }

    public function add(Command $command): void
    {
        $this->commands[$command->name()] = $command;
    }

    /**
     * @param list<string> $argv raw process arguments, including the script name
     */
    public function run(array $argv): int
    {
        $name = $argv[1] ?? 'help';
        $args = array_slice($argv, 2);

        if (in_array($name, ['help', '--help', '-h'], true)) {
            $this->printHelp();

            return 0;
        }

        $command = $this->commands[$name] ?? null;

        if ($command === null) {
            $this->output->line(sprintf('Unknown command "%s".', $name));
            $this->output->line();
            $this->printHelp();

            return 1;
        }

        try {
            return $command->run($args, $this->output);
        } catch (Throwable $e) {
            $this->output->line(sprintf('Error: %s', $e->getMessage()));

            return 1;
        }
    }

    private function printHelp(): void
    {
        $this->output->line('Usage: php bin/console <command> [options]');
        $this->output->line();
        $this->output->line('Commands:');

        ksort($this->commands);

        foreach ($this->commands as $command) {
            $this->output->line(sprintf('  %-14s %s', $command->name(), $command->description()));
        }
    }
}
