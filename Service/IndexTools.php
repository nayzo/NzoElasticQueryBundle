<?php

/*
 * This file is part of the NzoElasticQueryBundle package.
 *
 * (c) Ala Eddine Khefifi <alakfpro@gmail.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

declare(strict_types=1);

namespace Nzo\ElasticQueryBundle\Service;

use FOS\ElasticaBundle\Configuration\IndexConfigInterface;
use FOS\ElasticaBundle\Configuration\ManagerInterface;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;

/** @internal */
class IndexTools
{
    /** @param array<string, list<string>> $allowedFields */
    public function __construct(private readonly ManagerInterface $configManager, private readonly array $allowedFields)
    {
    }

    public function getIndexForModel(string $model): IndexConfigInterface
    {
        $match = null;
        foreach ($this->allowedFields as $indexName => $fields) {
            if ([] === $fields) {
                continue;
            }

            $index = $this->configManager->getIndexConfiguration((string) $indexName);
            if ($model !== $index->getModel()) {
                continue;
            }

            if (null !== $match) {
                throw new \LogicException(sprintf('Only one searchable index may be configured for "%s".', $model));
            }

            $match = $index;
        }

        return $match ?? throw new \LogicException(sprintf('No searchable index is configured for "%s".', $model));
    }

    /** @return array{definition: array<array-key, mixed>, nestedPaths: list<string>} */
    public function resolveField(IndexConfigInterface $index, string $field): array
    {
        if (!\in_array($field, $this->allowedFields[$index->getName()] ?? [], true)) {
            throw new BadRequestHttpException('The query uses a field that is not allowed.');
        }

        $properties = $index->getMapping()['properties'] ?? null;
        $nestedPaths = [];
        $path = [];
        foreach (explode('.', $field) as $part) {
            $definition = \is_array($properties) ? ($properties[$part] ?? null) : null;
            if (!\is_array($definition)) {
                throw new \LogicException(sprintf('The allowed field "%s" is not mapped in index "%s".', $field, $index->getName()));
            }

            $path[] = $part;
            if ('nested' === ($definition['type'] ?? null)) {
                $nestedPaths[] = implode('.', $path);
            }

            $properties = $definition['properties'] ?? $definition['fields'] ?? null;
        }

        if (isset($definition['properties']) || \in_array($definition['type'] ?? null, ['object', 'nested', 'alias'], true)) {
            throw new BadRequestHttpException('The query must use a mapped leaf field.');
        }

        return ['definition' => $definition, 'nestedPaths' => $nestedPaths];
    }
}
