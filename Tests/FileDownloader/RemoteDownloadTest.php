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

namespace Nzo\FileDownloaderBundle\Tests\FileDownloader;

use Nzo\FileDownloaderBundle\FileDownloader\FileDownloader;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpClient\AsyncDecoratorTrait;
use Symfony\Component\HttpClient\Exception\TransportException;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\AsyncContext;
use Symfony\Component\HttpClient\Response\AsyncResponse;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Contracts\HttpClient\ChunkInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

class RemoteDownloadTest extends TestCase
{
    private const URL = 'https://files.example.test/export';

    private string $directory;
    private string $destination;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/nzo-remote-' . bin2hex(random_bytes(8));
        $this->destination = $this->directory . '/export.csv';
        (new Filesystem())->mkdir($this->directory);
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->directory);
    }

    public function testTheBodyIsStreamedToDiskWithCustomHeaders(): void
    {
        $body = static function (): iterable {
            yield "id,name\n";
            yield "1,Alice\n";
        };
        $response = new MockResponse($body());
        $downloader = new FileDownloader($this->directory, new MockHttpClient($response));

        $this->assertTrue($downloader->downloadFileFromUrl(self::URL, $this->destination, ['Accept: text/csv'], 'ReportImporter/1.0'));

        $this->assertSame("id,name\n1,Alice\n", file_get_contents($this->destination));
        $this->assertSame('GET', $response->getRequestMethod());
        $this->assertContains('Accept: text/csv', $response->getRequestOptions()['headers']);
        $this->assertContains('User-Agent: ReportImporter/1.0', $response->getRequestOptions()['headers']);
        $this->assertSame(0, $response->getRequestOptions()['max_redirects']);
        $this->assertFalse($response->getRequestOptions()['buffer']);
    }

    public function testAnEmptyRemoteFileCanReplaceAnExistingFile(): void
    {
        file_put_contents($this->destination, 'old contents');
        $downloader = new FileDownloader($this->directory, new MockHttpClient(new MockResponse()));

        $this->assertTrue($downloader->downloadFileFromUrlWithCurl(self::URL, $this->destination));
        $this->assertSame('', file_get_contents($this->destination));
    }

    /** @dataProvider unsuccessfulResponses */
    public function testUnexpectedHttpStatusesLeaveTheDestinationUntouched(int $status): void
    {
        file_put_contents($this->destination, 'previous report');
        $response = new MockResponse('unexpected body', ['http_code' => $status]);
        $downloader = new FileDownloader($this->directory, new MockHttpClient($response));

        $this->assertFalse($downloader->downloadFileFromUrl(self::URL, $this->destination));
        $this->assertSame('previous report', file_get_contents($this->destination));
    }

    public static function unsuccessfulResponses(): iterable
    {
        yield 'partial response' => [206];
        yield 'redirect' => [302];
        yield 'not found' => [404];
        yield 'server error' => [500];
    }

    public function testInterruptedTransfersLeaveTheDestinationUntouchedAndRemoveTheTemporaryFile(): void
    {
        file_put_contents($this->destination, 'previous report');
        $interrupted = static function (): iterable {
            yield 'partial contents';

            throw new TransportException('Connection interrupted');
        };
        $downloader = new FileDownloader($this->directory, new MockHttpClient(new MockResponse($interrupted())));

        $this->assertFalse($downloader->downloadFileFromUrl(self::URL, $this->destination));
        $this->assertSame('previous report', file_get_contents($this->destination));
        $this->assertSame([], glob($this->directory . '/.nzo-download-*'));
    }

    /** @dataProvider failedDecoratedStreams */
    public function testAFailedDecoratedStreamDoesNotPublishItsFile(\Closure $passthru): void
    {
        file_put_contents($this->destination, 'previous report');
        $client = new class(new MockHttpClient(new MockResponse('partial contents')), $passthru) implements HttpClientInterface {
            use AsyncDecoratorTrait;

            public function __construct(HttpClientInterface $client, private readonly \Closure $passthru)
            {
                $this->client = $client;
            }

            public function request(string $method, string $url, array $options = []): AsyncResponse
            {
                return new AsyncResponse($this->client, $method, $url, $options, $this->passthru);
            }
        };
        $downloader = new FileDownloader($this->directory, $client);

        $this->assertFalse($downloader->downloadFileFromUrl(self::URL, $this->destination));
        $this->assertSame('previous report', file_get_contents($this->destination));
        $this->assertSame([], glob($this->directory . '/.nzo-download-*'));
    }

    public static function failedDecoratedStreams(): iterable
    {
        yield 'cancellation after a body chunk' => [static function (ChunkInterface $chunk, AsyncContext $context): \Generator {
            yield $chunk;

            if ('' !== $chunk->getContent()) {
                yield $context->cancel();
            }
        }];
        yield 'error recorded after the last chunk' => [static function (ChunkInterface $chunk, AsyncContext $context): \Generator {
            yield $chunk;

            if ($chunk->isLast()) {
                $context->setInfo('error', 'Transfer failed during finalization.');
            }
        }];
    }

    public function testAWriteFailureDoesNotLeaveATemporaryFile(): void
    {
        (new Filesystem())->mkdir($this->destination);
        $downloader = new FileDownloader($this->directory, new MockHttpClient(new MockResponse('report')));

        $this->assertFalse($downloader->downloadFileFromUrl(self::URL, $this->destination));
        $this->assertDirectoryExists($this->destination);
        $this->assertSame([], glob($this->directory . '/.nzo-download-*'));
    }

    public function testInvalidInputsDoNotStartARequest(): void
    {
        $client = new MockHttpClient();
        $downloader = new FileDownloader($this->directory, $client);

        $this->assertFalse($downloader->downloadFileFromUrl('ftp://files.example.test/export', $this->destination));
        $this->assertFalse($downloader->downloadFileFromUrl(self::URL, 'report.csv'));
        $this->assertFalse($downloader->downloadFileFromUrl(self::URL, $this->directory . '/missing/report.csv'));
        $this->assertFalse($downloader->downloadFileFromUrl(self::URL, $this->destination, ['Incomplete header']));
        $this->assertNull($downloader->getFileTypeWithoutDownload('/not-a-url'));
        $this->assertSame(0, $client->getRequestsCount());
        $this->assertFileDoesNotExist($this->destination);
    }

    public function testKnownUrlExtensionNeedsNoRequest(): void
    {
        $client = new MockHttpClient();
        $downloader = new FileDownloader($this->directory, $client);

        $this->assertSame('pdf', $downloader->getFileExtensionFromUrl('https://files.example.test/Guide.PDF?version=2'));
        $this->assertSame(0, $client->getRequestsCount());
    }

    public function testAnUnknownExtensionIsGuessedFromTheHeadResponse(): void
    {
        $head = new MockResponse('', ['response_headers' => ['cOnTeNt-TyPe: Application/PDF; charset=UTF-8']]);
        $downloader = new FileDownloader($this->directory, new MockHttpClient($head));

        $this->assertSame('pdf', $downloader->getFileExtensionFromUrl(self::URL));
        $this->assertSame('HEAD', $head->getRequestMethod());
        $this->assertSame(0, $head->getRequestOptions()['max_redirects']);
    }

    public function testMissingContentTypesAndFailedHeadRequestsReturnNull(): void
    {
        $client = new MockHttpClient([
            new MockResponse(),
            new MockResponse('', ['http_code' => 405, 'response_headers' => ['Content-Type: text/html']]),
        ]);
        $downloader = new FileDownloader($this->directory, $client);

        $this->assertNull($downloader->getFileTypeWithoutDownload(self::URL));
        $this->assertNull($downloader->getFileExtensionFromUrl(self::URL));
    }
}
