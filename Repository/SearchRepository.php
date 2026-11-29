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

namespace Nzo\ElasticQueryBundle\Repository;

use FOS\ElasticaBundle\HybridResult;
use FOS\ElasticaBundle\Repository;

class SearchRepository extends Repository
{
    /**
     * @param array<string, mixed> $query
     *
     * @return array{items: list<object|array<array-key, mixed>>, totalItems: int}
     */
    public function executeSearch(array $query, int $offset, int $limit, bool $showScore): array
    {
        $query['track_total_hits'] = true;
        if ($showScore) {
            $query['track_scores'] = true;
        }

        $adapter = $showScore ? $this->createHybridPaginatorAdapter($query) : $this->createPaginatorAdapter($query);
        $results = $adapter->getResults($offset, $limit);
        $items = [];
        foreach ($results->toArray() as $item) {
            if ($showScore && $item instanceof HybridResult) {
                $object = $item->getTransformed();
                $score = $item->getResult()->getHit()['_score'] ?? null;
                if (null !== $object && (\is_float($score) || \is_int($score)) && \is_callable([$object, 'setScoreElastic'])) {
                    $object->setScoreElastic((float) $score);
                }
            } else {
                $object = $item;
            }

            if (\is_object($object) || (!$showScore && \is_array($object))) {
                $items[] = $object;
            }
        }

        return ['items' => $items, 'totalItems' => $results->getTotalHits()];
    }
}
