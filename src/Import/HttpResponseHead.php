<?php

declare(strict_types=1);

namespace ParcelMap\Import;

use UnexpectedValueException;

/**
 * Status code and headers of an HTTP response.
 *
 * PHP's http stream wrapper hands the response head over as a plain list of
 * lines ("HTTP/1.1 200 OK", "Content-Type: ...", ...). When the request was
 * redirected, the list contains the head of every response in a row; the
 * last one belongs to the body we actually receive.
 */
final class HttpResponseHead
{
    /**
     * @param array<string, string> $headers keyed by lower-case header name
     */
    private function __construct(
        public readonly int $status,
        private readonly array $headers,
    ) {
    }

    /**
     * @param list<string> $lines the `wrapper_data` entry of stream_get_meta_data() for an http(s) stream
     */
    public static function fromLines(array $lines): self
    {
        $status = null;
        $headers = [];

        foreach ($lines as $line) {
            if (preg_match('~^HTTP/\S+\s+(\d{3})~', $line, $matches) === 1) {
                // A new status line starts a new response; forget the headers of the redirect before it.
                $status = (int) $matches[1];
                $headers = [];

                continue;
            }

            $colon = strpos($line, ':');

            if ($colon !== false) {
                $headers[strtolower(trim(substr($line, 0, $colon)))] = trim(substr($line, $colon + 1));
            }
        }

        if ($status === null) {
            throw new UnexpectedValueException('The response contains no HTTP status line.');
        }

        return new self($status, $headers);
    }

    /**
     * @param string $name header name in any letter case
     */
    public function header(string $name): ?string
    {
        return $this->headers[strtolower($name)] ?? null;
    }
}
