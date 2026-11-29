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

namespace Nzo\ElasticQueryBundle\Query;

use FOS\ElasticaBundle\Manager\RepositoryManagerInterface;
use Nzo\ElasticQueryBundle\Manager\SearchManager;
use Nzo\ElasticQueryBundle\Repository\SearchRepository;
use Nzo\ElasticQueryBundle\Security\SearchAccessChecker;
use Nzo\ElasticQueryBundle\Service\IndexTools;
use Nzo\ElasticQueryBundle\Validator\SchemaValidator;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;

class ElasticQuerySearch
{
    public function __construct(
        private readonly SearchAccessChecker $accessChecker,
        private readonly SchemaValidator $schemaValidator,
        private readonly SearchManager $searchManager,
        private readonly IndexTools $indexTools,
        private readonly RepositoryManagerInterface $repositoryManager,
        private readonly int $defaultPageNumber,
        private readonly int $limitPerPage,
        private readonly int $itemsMaxLimit,
        private readonly int $maxResultWindow,
        private readonly bool $showScore,
    ) {
    }

    /**
     * @param array<string, mixed>|string|\stdClass         $query
     * @param array{role: string, message?: string}|array{} $accessOptions
     *
     * @return array{items: list<object>, totalItems: int, totalPages: int}
     */
    public function search(string|array|\stdClass $query, string $entityNamespace, ?int $page = null, ?int $limit = null, array $accessOptions = []): array
    {
        $this->accessChecker->handleSearchAccess($accessOptions);

        $page ??= $this->defaultPageNumber;
        $limit ??= $this->limitPerPage;
        if ($page < 1 || $limit < 1) {
            throw new BadRequestHttpException('Page and limit must be positive integers.');
        }

        $limit = min($limit, $this->itemsMaxLimit);
        if ($page - 1 > intdiv($this->maxResultWindow - 1, $limit)) {
            throw new BadRequestHttpException('The page starts outside the search result window.');
        }

        $offset = ($page - 1) * $limit;
        $index = $this->indexTools->getIndexForModel($entityNamespace);
        $elasticQuery = $this->searchManager->resolveQueryMapping($this->schemaValidator->decode($query), $index);
        $repository = $this->repositoryManager->getRepository($index->getName());
        if (!$repository instanceof SearchRepository) {
            throw new \LogicException(sprintf('Configure a %s for the "%s" index.', SearchRepository::class, $index->getName()));
        }

        $result = $repository->executeSearch($elasticQuery, $offset, min($limit, $this->maxResultWindow - $offset), $this->showScore);
        $result['totalPages'] = max(1, (int) ceil(min($result['totalItems'], $this->maxResultWindow) / $limit));

        return $result;
    }
}
