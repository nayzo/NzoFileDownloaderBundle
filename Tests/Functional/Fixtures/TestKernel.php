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

use Nzo\FileDownloaderBundle\NzoFileDownloaderBundle;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\FrameworkBundle;
use Symfony\Bundle\FrameworkBundle\Kernel\MicroKernelTrait;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

use function Symfony\Component\DependencyInjection\Loader\Configurator\inline_service;

use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\HttpKernel\Kernel;
use Symfony\Component\Routing\Loader\Configurator\RoutingConfigurator;

class TestKernel extends Kernel
{
    use MicroKernelTrait;

    public function __construct(private readonly string $fixtureProjectDir)
    {
        parent::__construct('test', false);
    }

    public function registerBundles(): iterable
    {
        return [new FrameworkBundle(), new NzoFileDownloaderBundle()];
    }

    public function getProjectDir(): string
    {
        return $this->fixtureProjectDir;
    }

    protected function configureContainer(ContainerConfigurator $container): void
    {
        $container->extension('framework', [
            'test' => true,
            'http_method_override' => false,
            'handle_all_throwables' => true,
            'php_errors' => ['log' => true],
        ]);

        $services = $container->services();
        $services->set('logger', NullLogger::class);
        $services->set(ReportController::class)->autowire()->tag('controller.service_arguments');
        $services->set('http_client', MockHttpClient::class)
            ->args([inline_service(MockResponse::class)->args(['remote report'])]);
    }

    protected function configureRoutes(RoutingConfigurator $routes): void
    {
        $routes->import(ReportController::class, 'attribute');
    }
}
