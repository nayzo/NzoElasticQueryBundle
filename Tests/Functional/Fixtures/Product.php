<?php

declare(strict_types=1);

namespace Nzo\ElasticQueryBundle\Tests\Functional\Fixtures;

class Product
{
    public ?float $score = null;

    public function __construct(public readonly string $id)
    {
    }

    public function setScoreElastic(float $score): void
    {
        $this->score = $score;
    }
}
