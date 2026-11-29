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

namespace Nzo\FileDownloaderBundle\Tests\Functional\Fixtures;

use Nzo\FileDownloaderBundle\FileDownloader\FileDownloader;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\File\Exception\FileNotFoundException;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;

#[AsController]
class ReportController
{
    public function __construct(private readonly FileDownloader $downloader)
    {
    }

    #[Route('/reports/annual', name: 'annual_report', methods: ['GET'])]
    public function download(): BinaryFileResponse
    {
        try {
            return $this->downloader->downloadFile('reports/annual.txt', 'annual-report.txt');
        } catch (FileNotFoundException $exception) {
            throw new NotFoundHttpException('The annual report is not available.', $exception);
        }
    }
}
