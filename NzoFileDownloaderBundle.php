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

namespace Nzo\FileDownloaderBundle;

use Nzo\FileDownloaderBundle\FileDownloader\FileDownloader;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

use function Symfony\Component\DependencyInjection\Loader\Configurator\param;
use function Symfony\Component\DependencyInjection\Loader\Configurator\service;

use Symfony\Component\HttpClient\HttpClient;
use Symfony\Component\HttpKernel\Bundle\AbstractBundle;
use Symfony\Contracts\HttpClient\HttpClientInterface;

class NzoFileDownloaderBundle extends AbstractBundle
{
    public function getPath(): string
    {
        return __DIR__;
    }

    /**
     * @param array<string, mixed> $config
     */
    public function loadExtension(array $config, ContainerConfigurator $container, ContainerBuilder $builder): void
    {
        $services = $container->services();
        $services->set('nzo_file_downloader.http_client', HttpClientInterface::class)
            ->factory([HttpClient::class, 'create']);
        $services->set('nzo_file_downloader', FileDownloader::class)
            ->args([param('kernel.project_dir'), service('nzo_file_downloader.http_client')]);
        $services->alias(FileDownloader::class, 'nzo_file_downloader');
    }
}
