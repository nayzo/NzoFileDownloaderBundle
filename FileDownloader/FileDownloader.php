<?php

/*
 * This file is part of the NzoFileDownloaderBundle package.
 *
 * (c) Ala Eddine Khefifi <alakfpro@gmail.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

declare(strict_types=1);

namespace Nzo\FileDownloaderBundle\FileDownloader;

use Symfony\Component\Filesystem\Path;
use Symfony\Component\HttpClient\HttpClient;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\File\Exception\FileNotFoundException;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\Mime\MimeTypes;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

class FileDownloader
{
    public const PUBLIC_DIR = '/public/';

    private readonly string $publicDir;

    public function __construct(string $projectDir, private readonly ?HttpClientInterface $httpClient = null)
    {
        $this->publicDir = $projectDir . self::PUBLIC_DIR;
    }

    public function readFile(string $path): BinaryFileResponse
    {
        return $this->createFileResponse($path, false, HeaderUtils::DISPOSITION_INLINE);
    }

    public function readFileFromAbsolutePath(string $path): BinaryFileResponse
    {
        return $this->createFileResponse($path, true, HeaderUtils::DISPOSITION_INLINE);
    }

    public function downloadFile(string $path, ?string $newName = null): BinaryFileResponse
    {
        return $this->createFileResponse($path, false, HeaderUtils::DISPOSITION_ATTACHMENT, $newName);
    }

    public function downloadFileFromAbsolutePath(string $path, ?string $newName = null): BinaryFileResponse
    {
        return $this->createFileResponse($path, true, HeaderUtils::DISPOSITION_ATTACHMENT, $newName);
    }

    /**
     * @param array<array-key, string|string[]> $headers
     */
    public function downloadFileFromUrl(
        string $url,
        string $fullDistPathWithFileName,
        array $headers = [],
        ?string $customUser = '',
    ): bool {
        if (!self::isHttpUrl($url) || !self::isLocalPath($fullDistPathWithFileName) || !Path::isAbsolute($fullDistPathWithFileName)) {
            return false;
        }

        foreach ($headers as $name => $value) {
            if (\is_int($name) && (!\is_string($value) || !str_contains($value, ':'))) {
                return false;
            }
        }

        $directory = @realpath(\dirname($fullDistPathWithFileName));
        if (false === $directory || !is_dir($directory)) {
            return false;
        }

        $response = $temporaryFile = $stream = null;

        try {
            $client = $this->httpClient ?? HttpClient::create();
            if (null !== $customUser && '' !== $customUser) {
                $client = $client->withOptions(['headers' => ['User-Agent' => $customUser]]);
            }

            $response = $client->request('GET', $url, ['headers' => $headers, 'max_redirects' => 0, 'buffer' => false]);
            if (Response::HTTP_OK !== $response->getStatusCode()) {
                return false;
            }

            $temporaryFile = @tempnam($directory, '.nzo-download-');
            // PHP can fall back to the system temporary directory if this directory is not writable.
            if (false === $temporaryFile || $directory !== \dirname($temporaryFile)) {
                return false;
            }

            $stream = @fopen($temporaryFile, 'wb');
            if (false === $stream) {
                return false;
            }

            $completed = false;
            foreach ($client->stream($response) as $chunk) {
                $content = $chunk->getContent();
                if (\strlen($content) !== @fwrite($stream, $content)) {
                    return false;
                }

                $completed = $chunk->isLast();
            }

            // A decorator can yield a last chunk when canceling or report an error after it.
            if (!$completed || $response->getInfo('canceled') || null !== $response->getInfo('error')) {
                return false;
            }

            if (!@fflush($stream) || !@fclose($stream) || !@rename($temporaryFile, $fullDistPathWithFileName)) {
                return false;
            }

            $temporaryFile = null;

            return true;
        } catch (TransportExceptionInterface|\InvalidArgumentException) {
            return false;
        } finally {
            $response?->cancel();
            if (\is_resource($stream)) {
                @fclose($stream);
            }
            if (\is_string($temporaryFile) && is_file($temporaryFile)) {
                @unlink($temporaryFile);
            }
        }
    }

    public function downloadFileFromUrlWithCurl(string $url, string $filePathDest): bool
    {
        return $this->downloadFileFromUrl($url, $filePathDest);
    }

    public function getFileExtensionFromUrl(string $url): ?string
    {
        if (!self::isHttpUrl($url)) {
            return null;
        }

        $mime = MimeTypes::getDefault();
        $path = parse_url($url, \PHP_URL_PATH);
        $extension = \is_string($path) ? strtolower(pathinfo($path, \PATHINFO_EXTENSION)) : '';
        if ([] !== $mime->getMimeTypes($extension)) {
            return $extension;
        }

        $type = $this->getFileTypeWithoutDownload($url);

        return null === $type ? null : ($mime->getExtensions($type)[0] ?? null);
    }

    public function downloadStreamedResponse(StreamedResponse $streamedResponse, string $fileName): StreamedResponse
    {
        $streamedResponse->headers->set('Content-Disposition', self::makeDisposition(HeaderUtils::DISPOSITION_ATTACHMENT, $fileName));
        $streamedResponse->headers->set('X-Content-Type-Options', 'nosniff');
        if (!$streamedResponse->headers->has('Content-Type')) {
            $streamedResponse->headers->set('Content-Type', 'application/octet-stream');
        }

        return $streamedResponse;
    }

    public function getFileTypeWithoutDownload(string $url): ?string
    {
        if (!self::isHttpUrl($url)) {
            return null;
        }

        $response = null;

        try {
            $client = $this->httpClient ?? HttpClient::create();
            $response = $client->request('HEAD', $url, ['max_redirects' => 0]);
            $status = $response->getStatusCode();
            if ($status < 200 || $status >= 300) {
                return null;
            }

            $header = $response->getHeaders(false)['content-type'][0] ?? '';
            $type = strtolower(trim(explode(';', $header, 2)[0]));

            return 1 === preg_match('@^[\w!#$%&\'+.^`|~-]+/[\w!#$%&\'+.^`|~-]+$@D', $type) ? $type : null;
        } catch (TransportExceptionInterface|\InvalidArgumentException) {
            return null;
        } finally {
            $response?->cancel();
        }
    }

    private function createFileResponse(string $path, bool $absolute, string $disposition, ?string $name = null): BinaryFileResponse
    {
        $file = $this->resolveFile($path, $absolute);
        $response = new BinaryFileResponse($file, headers: ['Cache-Control' => 'no-cache, private'], public: false);
        $response->headers->set('Content-Disposition', self::makeDisposition($disposition, $name ?? basename($path)));
        $response->headers->set('Content-Type', $response->getFile()->getMimeType() ?? 'application/octet-stream');
        $response->headers->set('X-Content-Type-Options', 'nosniff');

        return $response;
    }

    private function resolveFile(string $path, bool $absolute): string
    {
        if (!self::isLocalPath($path) || $absolute !== Path::isAbsolute($path)) {
            throw new FileNotFoundException($path);
        }

        if ($absolute) {
            $file = @realpath($path);
        } else {
            $root = @realpath($this->publicDir);
            if (false === $root || !is_dir($root)) {
                throw new FileNotFoundException($path);
            }

            $prefix = rtrim($root, \DIRECTORY_SEPARATOR) . \DIRECTORY_SEPARATOR;
            $file = @realpath($prefix . $path);
            if (false === $file || !str_starts_with($file, $prefix)) {
                throw new FileNotFoundException($path);
            }
        }

        if (false === $file || !is_file($file) || !is_readable($file)) {
            throw new FileNotFoundException($path);
        }

        return $file;
    }

    private static function makeDisposition(string $disposition, string $name): string
    {
        if ('' === trim($name) || '.' === $name || '..' === $name
            || 0 !== preg_match('~[\p{Cc}/\\\\]~u', $name)
        ) {
            throw new \InvalidArgumentException('The download filename must be a plain UTF-8 filename without path separators or control characters.');
        }

        $fallback = preg_replace('/[^\x20-\x7E]|%/u', '_', $name) ?? 'download';

        return HeaderUtils::makeDisposition($disposition, $name, $fallback);
    }

    private static function isLocalPath(string $path): bool
    {
        return '' !== $path && !str_contains($path, "\0") && !str_contains($path, '://');
    }

    private static function isHttpUrl(string $url): bool
    {
        if (1 === preg_match('/[\x00-\x20\x7F\\\\]/', $url)) {
            return false;
        }

        $parts = parse_url($url);

        return false !== $parts
            && \in_array(strtolower($parts['scheme'] ?? ''), ['http', 'https'], true)
            && '' !== ($parts['host'] ?? '')
            && !isset($parts['user']);
    }
}
