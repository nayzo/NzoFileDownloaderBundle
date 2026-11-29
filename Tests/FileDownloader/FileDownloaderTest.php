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
use Symfony\Component\HttpFoundation\File\Exception\FileNotFoundException;
use Symfony\Component\HttpFoundation\StreamedResponse;

class FileDownloaderTest extends TestCase
{
    private string $projectDir;
    private FileDownloader $downloader;

    protected function setUp(): void
    {
        $this->projectDir = sys_get_temp_dir() . '/nzo-files-' . bin2hex(random_bytes(8));
        $this->downloader = new FileDownloader($this->projectDir);
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->projectDir);
    }

    public function testReadFileStreamsItsContentsInline(): void
    {
        $this->put('public/manuals/guide.txt', 'Text of the guide');

        $response = $this->downloader->readFile('manuals/guide.txt');

        $this->assertFalse($response->getContent());
        $this->assertSame('inline; filename=guide.txt', $response->headers->get('Content-Disposition'));
        $this->assertSame('text/plain', $response->headers->get('Content-Type'));
        $this->assertSame('no-cache, private', $response->headers->get('Cache-Control'));
        $this->assertSame('nosniff', $response->headers->get('X-Content-Type-Options'));
        $this->expectOutputString('Text of the guide');
        $response->sendContent();
    }

    public function testAnAbsoluteFileCanBeReadOrRenamedForDownload(): void
    {
        $path = $this->put('private/records.txt', 'private data');
        $inline = $this->downloader->readFileFromAbsolutePath($path);
        $attachment = $this->downloader->downloadFileFromAbsolutePath($path, 'record export');

        $this->assertSame($path, $inline->getFile()->getRealPath());
        $this->assertSame('inline; filename=records.txt', $inline->headers->get('Content-Disposition'));
        $this->assertSame('attachment; filename="record export"', $attachment->headers->get('Content-Disposition'));
        $this->assertSame('no-cache, private', $attachment->headers->get('Cache-Control'));
    }

    /** @dataProvider smallFiles */
    public function testSmallFilesAreNotMistakenForMissingFiles(string $content): void
    {
        $this->put('public/small.txt', $content);
        $response = $this->downloader->downloadFile('small.txt');

        $this->assertSame('attachment; filename=small.txt', $response->headers->get('Content-Disposition'));
        $this->expectOutputString($content);
        $response->sendContent();
    }

    public static function smallFiles(): iterable
    {
        yield 'empty' => [''];
        yield 'zero' => ['0'];
    }

    public function testDownloadUsesAnAsciiFallbackAndAUtf8Filename(): void
    {
        $this->put('public/data.txt', 'records');

        $response = $this->downloader->downloadFile('data.txt', 'résumé 100%.txt');

        $this->assertSame('attachment; filename="r_sum_ 100_.txt"; filename*=utf-8\'\'r%C3%A9sum%C3%A9%20100%25.txt', $response->headers->get('Content-Disposition'));
    }

    public function testTheDefaultFilenameCanBeNonAscii(): void
    {
        $this->put('public/équipe.txt', 'team');

        $response = $this->downloader->readFile('équipe.txt');

        $this->assertSame('inline; filename=_quipe.txt; filename*=utf-8\'\'%C3%A9quipe.txt', $response->headers->get('Content-Disposition'));
    }

    /** @dataProvider invalidNames */
    public function testInvalidAttachmentNamesAreRejected(string $name): void
    {
        $this->expectException(\InvalidArgumentException::class);

        $this->downloader->downloadStreamedResponse(new StreamedResponse(), $name);
    }

    public static function invalidNames(): iterable
    {
        yield 'empty' => [''];
        yield 'directory name' => ['reports/table.csv'];
        yield 'Windows directory name' => ['reports\\table.csv'];
        yield 'line break' => ["report\r\n.csv"];
        yield 'Unicode control character' => ["report\u{0085}.csv"];
        yield 'invalid UTF-8' => ["report\xFF.csv"];
    }

    public function testStreamedAttachmentKeepsTheStatusAndContentType(): void
    {
        $stream = new StreamedResponse(static function (): void {
            echo "id,name\n42,Alice\n";
        }, 202, ['Content-Type' => 'text/csv; charset=UTF-8']);

        $response = $this->downloader->downloadStreamedResponse($stream, 'report.csv');

        $this->assertSame($stream, $response);
        $this->assertSame(202, $response->getStatusCode());
        $this->assertSame('text/csv; charset=UTF-8', $response->headers->get('Content-Type'));
        $this->assertSame('attachment; filename=report.csv', $response->headers->get('Content-Disposition'));
        $this->expectOutputString("id,name\n42,Alice\n");
        $response->sendContent();
    }

    public function testStreamedAttachmentDefaultsToBinaryContent(): void
    {
        $response = $this->downloader->downloadStreamedResponse(new StreamedResponse(), 'report');

        $this->assertSame('application/octet-stream', $response->headers->get('Content-Type'));
    }

    /** @dataProvider unavailablePaths */
    public function testPublicMethodsRejectFilesNotUnderThePublicDirectory(string $path): void
    {
        $this->put('public/nested/guide.txt', 'public');
        $this->put('public-backup/guide.txt', 'private');

        $this->expectException(FileNotFoundException::class);

        $this->downloader->readFile($path);
    }

    public static function unavailablePaths(): iterable
    {
        yield 'outside the public directory' => ['../public-backup/guide.txt'];
        yield 'directory' => ['nested'];
        yield 'missing' => ['missing.txt'];
        yield 'empty' => [''];
        yield 'invalid path' => ["nested/guide.txt\0"];
    }

    public function testPublicMethodsRejectAnAbsolutePath(): void
    {
        $path = $this->put('public/report.txt', 'report');

        $this->expectException(FileNotFoundException::class);

        $this->downloader->downloadFile($path);
    }

    public function testAbsoluteMethodsRejectRelativePaths(): void
    {
        $this->expectException(FileNotFoundException::class);

        $this->downloader->readFileFromAbsolutePath('composer.json');
    }

    public function testPublicMethodsRejectSymlinksThatLeaveThePublicDirectory(): void
    {
        $outside = $this->put('private/report.txt', 'private');
        (new Filesystem())->mkdir($this->projectDir . '/public');
        (new Filesystem())->symlink($outside, $this->projectDir . '/public/report.txt');

        $this->expectException(FileNotFoundException::class);

        $this->downloader->downloadFile('report.txt');
    }

    public function testPublicMethodsAllowSymlinksThatStayInsideThePublicDirectory(): void
    {
        $inside = $this->put('public/reports/summary.txt', 'public');
        (new Filesystem())->symlink($inside, $this->projectDir . '/public/report.txt');

        $response = $this->downloader->readFile('report.txt');

        $this->assertSame($inside, $response->getFile()->getRealPath());
        $this->assertSame('inline; filename=report.txt', $response->headers->get('Content-Disposition'));
    }

    private function put(string $path, string $content): string
    {
        $file = $this->projectDir . '/' . $path;
        (new Filesystem())->dumpFile($file, $content);

        return $file;
    }
}
