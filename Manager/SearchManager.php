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

namespace Nzo\ElasticQueryBundle\Manager;

use FOS\ElasticaBundle\Configuration\IndexConfigInterface;
use Nzo\ElasticQueryBundle\Service\IndexTools;
use Nzo\ElasticQueryBundle\Validator\SchemaValidator;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;

/**
 * @internal
 *
 * @phpstan-import-type SearchInput from SchemaValidator
 */
class SearchManager
{
    private const MAX_GROUP_DEPTH = 8;
    private const MAX_NODES = 100;

    public function __construct(
        private readonly IndexTools $indexTools,
        private readonly SchemaValidator $schemaValidator,
        private readonly bool $allowLeadingWildcards = false,
    ) {
    }

    /**
     * @param SearchInput $input
     *
     * @return array<string, mixed>
     */
    public function resolveQueryMapping(object $input, IndexConfigInterface $index): array
    {
        $search = $input->query->search;
        $nodes = 0;
        if ([] === get_object_vars($search)) {
            $query = ['match_all' => new \stdClass()];
        } elseif (isset($search->and) || isset($search->or)) {
            $query = $this->compileNode($search, $index, $nodes, 0);
        } else {
            throw new BadRequestHttpException('Search must be empty or contain an and/or group.');
        }

        $result = ['query' => $query];
        foreach ($input->query->sort ?? [] as $sort) {
            $result['sort'][] = $this->compileSort($index, $sort->field, $sort->order);
        }

        return $result;
    }

    /** @return array<string, mixed> */
    private function compileNode(\stdClass $node, IndexConfigInterface $index, int &$nodes, int $depth): array
    {
        if (++$nodes > self::MAX_NODES || $depth > self::MAX_GROUP_DEPTH) {
            throw new BadRequestHttpException('The search query has too many conditions or groups.');
        }

        $properties = get_object_vars($node);
        if (\array_key_exists('and', $properties) || \array_key_exists('or', $properties)) {
            $operator = \array_key_exists('and', $properties) ? 'and' : 'or';
            $children = $properties[$operator];
            if (1 !== \count($properties) || (!$children instanceof \stdClass && (!\is_array($children) || [] === $children))) {
                throw new BadRequestHttpException('A group must contain only and/or with at least one child.');
            }

            $clauses = [];
            foreach ($children instanceof \stdClass ? [$children] : $children as $child) {
                if (!$child instanceof \stdClass) {
                    throw new BadRequestHttpException('Expected a condition or group object.');
                }
                $clauses[] = $this->compileNode($child, $index, $nodes, $depth + 1);
            }

            return ['bool' => 'and' === $operator ? ['must' => $clauses] : ['should' => $clauses, 'minimum_should_match' => 1]];
        }

        $this->schemaValidator->validateCondition($node);
        $field = $node->field;
        unset($properties['field']);
        $operator = (string) array_key_first($properties);
        $value = reset($properties);
        ['definition' => $definition, 'nestedPaths' => $paths] = $this->indexTools->resolveField($index, $field);
        $this->validateConditionType($operator, $value, $definition['type'] ?? null);

        $query = match ($operator) {
            'match', 'notmatch' => ['match' => [$field => $value]],
            'in', 'notin' => ['terms' => [$field => $value]],
            'isnull' => ['exists' => ['field' => $field]],
            'gt', 'gte', 'lt', 'lte', 'range' => ['range' => [$field => $this->rangeBounds($operator, $value)]],
            'wildcard' => ['wildcard' => [$field => $this->wildcard($value)]],
            default => throw new \LogicException('The search schema and query compiler disagree.'),
        };

        foreach (array_reverse($paths) as $path) {
            $query = ['nested' => ['path' => $path, 'query' => $query]];
        }

        return \in_array($operator, ['notmatch', 'notin'], true) || ('isnull' === $operator && true === $value)
            ? ['bool' => ['must_not' => [$query]]]
            : $query;
    }

    private function validateConditionType(string $operator, mixed $value, mixed $type): void
    {
        $category = match ($type) {
            'byte', 'short', 'integer', 'long', 'unsigned_long', 'half_float', 'float', 'double', 'scaled_float' => 'number',
            'date', 'date_nanos' => 'date',
            'boolean' => 'boolean',
            default => null,
        };
        if (null === $category || 'isnull' === $operator) {
            return;
        }

        $isRange = \in_array($operator, ['gt', 'gte', 'lt', 'lte', 'range'], true);
        foreach (\is_array($value) ? $value : [$value] as $operand) {
            $compatible = 'wildcard' !== $operator && match ($category) {
                'number' => $isRange ? \is_int($operand) || \is_float($operand) : is_numeric($operand),
                'date' => \is_string($operand) || \is_int($operand) || \is_float($operand),
                'boolean' => !$isRange && (\is_bool($operand) || \in_array($operand, ['true', 'false'], true)),
            };
            if (!$compatible) {
                throw new BadRequestHttpException(sprintf('The "%s" operator or value is not supported by the mapped field type.', $operator));
            }
        }
    }

    /** @return array<string, array<string, mixed>> */
    private function compileSort(IndexConfigInterface $index, string $field, string $order): array
    {
        ['definition' => $definition, 'nestedPaths' => $paths] = $this->indexTools->resolveField($index, $field);
        // FOSElastica defaults the type of a field to text when omitted.
        if ('text' === ($definition['type'] ?? 'text')) {
            $fields = $definition['fields'] ?? null;
            $sortField = \is_array($fields) ? ($fields['sort'] ?? null) : null;
            if (!\is_array($sortField) || !isset($sortField['type']) || 'text' === $sortField['type'] || false === ($sortField['doc_values'] ?? true)) {
                throw new BadRequestHttpException('Sorting on a text field requires a sortable .sort multifield.');
            }
            $field .= '.sort';
        } elseif (false === ($definition['doc_values'] ?? true)) {
            throw new BadRequestHttpException('The field does not support sorting.');
        }

        $sort = ['order' => strtolower($order)];
        $nested = [];
        foreach (array_reverse($paths) as $path) {
            $nested = [] === $nested ? ['path' => $path] : ['path' => $path, 'nested' => $nested];
        }
        if ([] !== $nested) {
            $sort['nested'] = $nested;
        }

        return [$field => $sort];
    }

    /** @return array<string, int|float|string> */
    private function rangeBounds(string $operator, mixed $value): array
    {
        if ('range' !== $operator) {
            return [$operator => $this->rangeValue($value)];
        }

        if (!\is_array($value)) {
            throw new \LogicException('Expected a range pair.');
        }
        $lower = $this->rangeValue($value[0] ?? null);
        $upper = $this->rangeValue($value[1] ?? null);
        if (\is_string($lower) !== \is_string($upper) || $lower > $upper) {
            throw new BadRequestHttpException('A range needs two ordered numbers or two ordered dates.');
        }

        return ['gte' => $lower, 'lte' => $upper];
    }

    private function rangeValue(mixed $value): int|float|string
    {
        if (\is_int($value) || (\is_float($value) && is_finite($value))) {
            return $value;
        }
        if (\is_string($value) && !str_contains($value, "\0")) {
            foreach (['Y-m-d', 'Y-m-d\TH', 'Y-m-d\TH:i', 'Y-m-d\TH:i:s'] as $format) {
                $date = \DateTimeImmutable::createFromFormat('!' . $format, $value);
                if (false !== $date && $date->format($format) === $value) {
                    return $value;
                }
            }
        }

        throw new BadRequestHttpException('A range bound must be a number or an ISO date without a time zone.');
    }

    private function wildcard(mixed $value): string
    {
        if (!\is_string($value)) {
            throw new \LogicException('Expected a wildcard pattern.');
        }
        if (!$this->allowLeadingWildcards && (str_starts_with($value, '*') || str_starts_with($value, '?'))) {
            throw new BadRequestHttpException('Leading wildcards are disabled.');
        }

        return $value;
    }
}
