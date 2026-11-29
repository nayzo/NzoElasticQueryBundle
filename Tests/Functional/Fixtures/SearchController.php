<?php

declare(strict_types=1);

namespace Nzo\ElasticQueryBundle\Tests\Functional\Fixtures;

use Nzo\ElasticQueryBundle\Query\ElasticQuerySearch;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;

class SearchController
{
    public function __construct(private readonly ElasticQuerySearch $search)
    {
    }

    public function __invoke(Request $request): JsonResponse
    {
        try {
            $result = $this->search->search($request->getContent(), Product::class);
        } catch (BadRequestHttpException $e) {
            return new JsonResponse(['error' => $e->getMessage()], 400);
        }

        return new JsonResponse($result);
    }
}
