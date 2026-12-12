<?php

declare(strict_types = 1);

use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

// Doctrine recommends what PHP provides since 8.4, instead of the generated proxy classes
return static fn (ContainerConfigurator $container) => $container->extension('doctrine', ['orm' => ['enable_native_lazy_objects' => \PHP_VERSION_ID >= 80400]]);
