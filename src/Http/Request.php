<?php

declare(strict_types=1);

namespace ParcelMap\Http;

/**
 * The parts of an HTTP request the application cares about.
 *
 * Built from PHP's globals in production and by hand in tests.
 */
final class Request
{
    /**
     * @param array<string, mixed> $query parsed query string
     */
    public function __construct(
        public readonly string $method,
        public readonly string $path,
        public readonly array $query = [],
    ) {
    }

    public static function fromGlobals(): self
    {
        $path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);

        return new self(
            strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET'),
            is_string($path) ? rawurldecode($path) : '/',
            $_GET,
        );
    }

    /** Returns a query parameter as a string, or $default when missing or not a scalar. */
    public function query(string $name, ?string $default = null): ?string
    {
        $value = $this->query[$name] ?? null;

        return is_scalar($value) ? (string) $value : $default;
    }
}
