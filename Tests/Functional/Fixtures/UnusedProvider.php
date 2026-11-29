<?php

declare(strict_types=1);

namespace Nzo\ElasticQueryBundle\Tests\Functional\Fixtures;

use FOS\ElasticaBundle\Provider\PagerInterface;
use FOS\ElasticaBundle\Provider\PagerProviderInterface;

class UnusedProvider implements PagerProviderInterface
{
    public function provide(array $options = []): PagerInterface
    {
        throw new \LogicException('This test does not populate any indexes.');
    }
}
