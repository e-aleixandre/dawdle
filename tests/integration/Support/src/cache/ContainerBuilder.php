<?php

declare(strict_types=1);

namespace Dawdle\Tests\Support;

use Symfony\Component\DependencyInjection\ContainerInterface;

/** An application class, not a generated container. */
final class ContainerBuilder
{
    public static function hasher(ContainerInterface $services): object
    {
        return $services->get('dawdle.hasher'); // site: service
    }
}
