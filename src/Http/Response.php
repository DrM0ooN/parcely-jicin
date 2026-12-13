<?php

declare(strict_types=1);

namespace ParcelMap\Http;

/**
 * An HTTP response as a plain value: handlers return it, the front
 * controller sends it. Keeping the two apart makes handlers testable.
 */
final class Response
{
    /**
     * @param array<string, string> $headers
     */
    public function __construct(
        public readonly int $status,
        public readonly string $body = '',
        public readonly array $headers = [],
    ) {
    }

    /**
     * @param array<string, string> $headers
     */
    public static function json(mixed $data, int $status = 200, array $headers = []): self
    {
        $body = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);

        return new self($status, $body, ['Content-Type' => 'application/json; charset=utf-8'] + $headers);
    }

    public static function error(int $status, string $message): self
    {
        return self::json(['error' => $message], $status);
    }

    /**
     * A map tile in the Mapbox Vector Tile format.
     *
     * The body is sent gzip-compressed as it comes from the tile cache; every
     * browser accepts that, and MapLibre asks for nothing else. An empty
     * string is a tile with nothing in it and is answered with 204 No Content,
     * which MapLibre treats as an empty tile.
     *
     * @param bool $cacheForever true when the URL names the data version the tile was built from: the same
     *                           URL can then never mean other content, and the browser may keep it for good
     */
    public static function vectorTile(string $compressedTile, bool $cacheForever): self
    {
        $headers = ['Cache-Control' => $cacheForever ? 'public, max-age=31536000, immutable' : 'no-store'];

        if ($compressedTile === '') {
            return new self(204, '', $headers);
        }

        return new self(200, $compressedTile, [
            'Content-Type' => 'application/vnd.mapbox-vector-tile',
            'Content-Encoding' => 'gzip',
            'Content-Length' => (string) strlen($compressedTile),
        ] + $headers);
    }

    public function send(): void
    {
        http_response_code($this->status);

        foreach ($this->headers as $name => $value) {
            header($name . ': ' . $value);
        }

        echo $this->body;
    }
}
