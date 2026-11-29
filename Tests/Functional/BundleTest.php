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

namespace Nzo\FileDownloaderBundle\Tests\Functional;

use Nzo\FileDownloaderBundle\FileDownloader\FileDownloader;
use Nzo\FileDownloaderBundle\Tests\Functional\Fixtures\TestKernel;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Request;

class BundleTest extends TestCase
{
    private TestKernel $kernel;

    protected function setUp(): void
    {
        $this->kernel = new TestKernel(sys_get_temp_dir() . '/nzo-file-kernel-' . bin2hex(random_bytes(8)));
        (new Filesystem())->dumpFile($this->kernel->getProjectDir() . '/public/reports/annual.txt', 'report 42');
    }

    protected function tearDown(): void
    {
        $this->kernel->shutdown();
        (new Filesystem())->remove($this->kernel->getProjectDir());
    }

    public function testControllerReceivesTheDownloaderAndServesAFile(): void
    {
        $request = Request::create('/reports/annual');
        $response = $this->kernel->handle($request);

        $this->assertInstanceOf(BinaryFileResponse::class, $response);
        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('attachment; filename=annual-report.txt', $response->headers->get('Content-Disposition'));
        $this->assertSame('9', $response->headers->get('Content-Length'));
        $this->assertSame('no-cache, private', $response->headers->get('Cache-Control'));
        $this->expectOutputString('report 42');
        $response->sendContent();
        $this->kernel->terminate($request, $response);
    }

    public function testRangeRequestIsServedByTheKernel(): void
    {
        $response = $this->kernel->handle(Request::create('/reports/annual', server: ['HTTP_RANGE' => 'bytes=7-8']));

        $this->assertSame(206, $response->getStatusCode());
        $this->assertSame('bytes 7-8/9', $response->headers->get('Content-Range'));
        $this->expectOutputString('42');
        $response->sendContent();
    }

    public function testControllerReturnsNotFoundWhenTheReportIsMissing(): void
    {
        (new Filesystem())->remove($this->kernel->getProjectDir() . '/public/reports/annual.txt');

        $response = $this->kernel->handle(Request::create('/reports/annual'));

        $this->assertSame(404, $response->getStatusCode());
    }

    public function testBundlePathIsThePackageRoot(): void
    {
        $this->kernel->boot();

        $this->assertSame(\dirname(__DIR__, 2), $this->kernel->getBundle('NzoFileDownloaderBundle')->getPath());
    }

    public function testRegisteredServiceUsesTheDedicatedHttpClient(): void
    {
        $this->kernel->boot();
        $container = $this->kernel->getContainer()->get('test.service_container');
        $bundleClient = new MockHttpClient(new MockResponse('remote report'));
        $container->set('test.nzo_file_downloader.http_client', $bundleClient);
        $downloader = $container->get(FileDownloader::class);
        $destination = $this->kernel->getProjectDir() . '/incoming.txt';

        $this->assertSame($container->get('nzo_file_downloader'), $downloader);
        $this->assertTrue($downloader->downloadFileFromUrl('https://files.example.test/report', $destination));
        $this->assertSame('remote report', file_get_contents($destination));
        $this->assertSame(1, $bundleClient->getRequestsCount());
    }
}
