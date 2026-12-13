<?php

declare(strict_types=1);

namespace ParcelMap\Import;

use RuntimeException;
use UnexpectedValueException;

/**
 * Downloads files over HTTP(S) with PHP's own stream wrapper - no curl extension needed.
 *
 * Built to be gentle to the server it talks to:
 *
 * - Next to every downloaded file it keeps a small `<file>.meta.json` with the
 *   ETag and Last-Modified the server sent. The next request for the same file
 *   carries them as If-None-Match / If-Modified-Since, and the server answers
 *   "304 Not Modified" without sending the file when nothing changed.
 * - It identifies itself with a User-Agent.
 *
 * And to never leave a half-written file behind: the body is streamed to
 * `<file>.part` and renamed over the target only when it arrived complete.
 */
final class HttpDownloader implements Downloader
{
    /**
     * @param string|null $proxy address of an HTTP proxy such as "http://proxy.example:3128" (the usual content
     *                           of the HTTPS_PROXY environment variable); proxies that need a password are not supported
     */
    public function __construct(
        private readonly string $userAgent = 'ParcelMapImporter/1.0 (one-off sequential import of open data)',
        private readonly int $timeoutSeconds = 60,
        private readonly ?string $proxy = null,
    ) {
    }

    public function download(string $url, string $targetPath, bool $force = false): DownloadResult
    {
        $known = $force ? null : $this->readMetadata($targetPath, $url);

        $requestHeaders = ['User-Agent: ' . $this->userAgent];

        if (isset($known['etag'])) {
            $requestHeaders[] = 'If-None-Match: ' . $known['etag'];
        }

        if (isset($known['lastModified'])) {
            $requestHeaders[] = 'If-Modified-Since: ' . $known['lastModified'];
        }

        $http = [
            'method' => 'GET',
            'header' => $requestHeaders,
            'timeout' => $this->timeoutSeconds,
            // Without this, fopen() fails on any status other than 2xx and we could not tell 304 from 404.
            'ignore_errors' => true,
        ];

        if ($this->proxy !== null) {
            $http['proxy'] = $this->proxyAddress($url);
        }

        // Certificate verification is on by default and stays on.
        error_clear_last();
        $source = @fopen($url, 'rb', false, stream_context_create(['http' => $http]));

        if ($source === false) {
            // No connection at all: DNS, refused connection, TLS failure, timeout. PHP's warning says which.
            throw new DownloadException($url, error_get_last()['message'] ?? 'the connection could not be opened');
        }

        try {
            // Not $http_response_header: that magic variable is deprecated in newer PHP versions.
            $head = HttpResponseHead::fromLines(stream_get_meta_data($source)['wrapper_data'] ?? []);

            if ($head->status === 304 && $known !== null) {
                return new DownloadResult(false, $known['lastModified'] ?? null);
            }

            if ($head->status !== 200) {
                throw new DownloadException($url, 'expected status 200', $head->status);
            }

            $this->saveBody($source, $head, $url, $targetPath);
        } catch (UnexpectedValueException $e) {
            throw new DownloadException($url, $e->getMessage());
        } finally {
            fclose($source);
        }

        $this->writeMetadata($targetPath, $url, $head);

        return new DownloadResult(true, $head->header('Last-Modified'));
    }

    /**
     * @param resource $source the open response body
     */
    private function saveBody($source, HttpResponseHead $head, string $url, string $targetPath): void
    {
        $directory = dirname($targetPath);

        if (!is_dir($directory) && !@mkdir($directory, 0775, true) && !is_dir($directory)) {
            throw new RuntimeException('Cannot create the directory ' . $directory);
        }

        $partPath = $targetPath . '.part';
        $part = @fopen($partPath, 'wb');

        if ($part === false) {
            throw new RuntimeException('Cannot write ' . $partPath);
        }

        $bytes = stream_copy_to_stream($source, $part);
        fclose($part);

        // A stalled or dropped connection does not raise an error; the copy just ends early.
        // The timeout flag and the announced length are the two ways to notice.
        $expectedBytes = $head->header('Content-Length');
        $failure = match (true) {
            $bytes === false => 'the transfer failed',
            stream_get_meta_data($source)['timed_out'] => sprintf('no data for %d seconds', $this->timeoutSeconds),
            $expectedBytes !== null && (int) $expectedBytes !== $bytes => sprintf(
                'incomplete: received %d of %d bytes',
                $bytes,
                (int) $expectedBytes,
            ),
            default => null,
        };

        if ($failure !== null) {
            unlink($partPath);

            throw new DownloadException($url, $failure);
        }

        if (!rename($partPath, $targetPath)) {
            throw new RuntimeException('Cannot move the download to ' . $targetPath);
        }
    }

    /**
     * What we remember about the copy on disk. Null when there is no usable
     * copy, in which case the file is requested unconditionally.
     *
     * @return array{etag?: string, lastModified?: string}|null
     */
    private function readMetadata(string $targetPath, string $url): ?array
    {
        $metadataPath = $this->metadataPath($targetPath);

        if (!is_file($targetPath) || !is_file($metadataPath)) {
            return null;
        }

        $metadata = json_decode((string) file_get_contents($metadataPath), true);

        if (!is_array($metadata) || ($metadata['url'] ?? null) !== $url) {
            return null;
        }

        return array_filter([
            'etag' => $metadata['etag'] ?? null,
            'lastModified' => $metadata['lastModified'] ?? null,
        ], is_string(...));
    }

    private function writeMetadata(string $targetPath, string $url, HttpResponseHead $head): void
    {
        // Written after the file itself. If the process dies in between, the stale ETag does not
        // match on the server, which then simply sends the file again.
        file_put_contents($this->metadataPath($targetPath), json_encode([
            'url' => $url,
            'etag' => $head->header('ETag'),
            'lastModified' => $head->header('Last-Modified'),
        ], JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
    }

    private function metadataPath(string $targetPath): string
    {
        return $targetPath . '.meta.json';
    }

    /**
     * Converts "http://proxy.example:3128" to the "tcp://proxy.example:3128" form the stream wrapper expects.
     */
    private function proxyAddress(string $url): string
    {
        $parts = parse_url((string) $this->proxy);

        if (!is_array($parts) || !isset($parts['host'], $parts['port'])) {
            throw new DownloadException($url, sprintf(
                '"%s" is not a usable proxy address (expected the form http://host:port)',
                $this->proxy,
            ));
        }

        return sprintf('tcp://%s:%d', $parts['host'], $parts['port']);
    }
}
