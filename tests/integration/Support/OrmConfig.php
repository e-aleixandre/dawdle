<?php

declare(strict_types=1);

namespace Dawdle\Tests\Support;

use Doctrine\ORM\Configuration;
use Doctrine\ORM\ORMSetup;

/** Attribute mapping with the proxies each ORM and PHP version supports. */
final class OrmConfig
{
    public static function attributes(string $dir): Configuration
    {
        $config = ORMSetup::createAttributeMetadataConfiguration([$dir], true);
        // ORM 3.4+ on PHP 8.4 builds native lazy objects, the only proxies left with Symfony 8 and ORM 4.
        if (PHP_VERSION_ID >= 80400 && method_exists($config, 'enableNativeLazyObjects')) {
            $config->enableNativeLazyObjects(true);
        }

        return $config;
    }
}
