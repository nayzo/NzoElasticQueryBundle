<?php

declare(strict_types=1);

namespace Nzo\ElasticQueryBundle\Tests\Functional\Fixtures;

use Elastica\Result;
use FOS\ElasticaBundle\HybridResult;
use FOS\ElasticaBundle\Transformer\ElasticaToModelTransformerInterface;

class ProductTransformer implements ElasticaToModelTransformerInterface
{
    public function __construct(private readonly bool $hydrate)
    {
    }

    public function transform(array $elasticaObjects): array
    {
        return array_map(fn (Result $result): Product|array => $this->hydrate ? new Product($result->getId()) : ['id' => $result->getId()], $elasticaObjects);
    }

    public function hybridTransform(array $elasticaObjects): array
    {
        return array_map(static fn (Result $result): HybridResult => new HybridResult($result, new Product($result->getId())), $elasticaObjects);
    }

    public function getObjectClass(): string
    {
        return Product::class;
    }

    public function getIdentifierField(): string
    {
        return 'id';
    }
}
