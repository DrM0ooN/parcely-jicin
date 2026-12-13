<?php

declare(strict_types=1);

namespace ParcelMap\Cli;

/**
 * Minimal console writer. Commands talk to this instead of `echo`, so tests
 * can capture what a command printed by passing an in-memory stream.
 */
final class Output
{
    /** @param resource $stream */
    public function __construct(private $stream = STDOUT)
    {
    }

    public function line(string $text = ''): void
    {
        fwrite($this->stream, $text . PHP_EOL);
    }

    public function ok(string $text): void
    {
        $this->line('  [ OK ] ' . $text);
    }

    public function warn(string $text): void
    {
        $this->line('  [WARN] ' . $text);
    }

    public function fail(string $text): void
    {
        $this->line('  [FAIL] ' . $text);
    }
}
