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

namespace Nzo\ElasticQueryBundle\Tests\Functional;

use Nzo\ElasticQueryBundle\Query\ElasticQuerySearch;
use Nzo\ElasticQueryBundle\Tests\Functional\Fixtures\Product;
use Nzo\ElasticQueryBundle\Tests\Functional\Fixtures\RecordingClient;
use Nzo\ElasticQueryBundle\Tests\Functional\Fixtures\TestKernel;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Security\Core\User\InMemoryUser;

class BundleTest extends TestCase
{
    private const MATCH_ALL = '{"query":{"search":{}}}';
    private const SEARCH = '{"query":{"search":{"and":[{"field":"status","match":"published"},{"field":"title","match":"desk"}]},"sort":[{"field":"title","order":"ASC"}]}}';

    private string $tempDir;
    private ?TestKernel $kernel = null;

    protected function setUp(): void
    {
        $this->tempDir = sys_get_temp_dir() . '/nzo-elastic-query-' . bin2hex(random_bytes(12));
    }

    protected function tearDown(): void
    {
        $this->kernel?->shutdown();
        (new Filesystem())->remove($this->tempDir);
    }

    public function testAutowiringAndConfiguredIndexThroughHttp(): void
    {
        $this->boot();

        $response = $this->kernel->handle(Request::create('/products/search', 'POST', content: self::SEARCH));

        self::assertSame(200, $response->getStatusCode());
        self::assertJsonStringEqualsJsonString('{"items":[{"id":"42","score":null}],"totalItems":1,"totalPages":1}', $response->getContent());
        $client = $this->client();
        self::assertCount(1, $client->requests);
        self::assertSame('/shop-products/_search', parse_url($client->requests[0]['url'], \PHP_URL_PATH));
        $body = json_decode($client->requests[0]['body'], true, 512, \JSON_THROW_ON_ERROR);
        self::assertSame(['bool' => ['must' => [['match' => ['status' => 'published']], ['match' => ['title' => 'desk']]]]], $body['query']);
        self::assertSame([['title.sort' => ['order' => 'asc']]], $body['sort']);
        self::assertSame(0, $body['from']);
        self::assertSame(100, $body['size']);
        self::assertTrue($body['track_total_hits']);
    }

    public function testMappedFieldIsNotExposedUnlessAllowed(): void
    {
        $this->boot();
        $query = '{"query":{"search":{"and":{"field":"costPrice","gte":10}}}}';

        $response = $this->kernel->handle(Request::create('/products/search', 'POST', content: $query));

        self::assertSame(400, $response->getStatusCode());
        self::assertSame([], $this->client()->requests);
    }

    public function testAnIndexWithoutAnAllowlistCannotBeSearched(): void
    {
        $this->boot(['allowed_fields' => []]);

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('No searchable index is configured');
        try {
            $this->search()->search(self::MATCH_ALL, Product::class);
        } finally {
            self::assertSame([], $this->client()->requests);
        }
    }

    public function testBackendFailureIsNotReportedAsInvalidInput(): void
    {
        $this->boot();
        $this->client()->status = 503;

        $response = $this->kernel->handle(Request::create('/products/search', 'POST', content: self::MATCH_ALL));

        self::assertSame(500, $response->getStatusCode());
    }

    public function testPaginationClipsLastPageAndKeepsExactTotalWhenScoresAreEnabled(): void
    {
        $this->boot(['show_score' => true, 'limit_per_page' => 3, 'items_max_limit' => 4, 'max_result_window' => 10]);
        $this->client()->score = 1.25;
        $this->client()->total = 57;

        $result = $this->search()->search(self::SEARCH, Product::class, 3, 99);

        self::assertSame(1.25, $result['items'][0]->score);
        self::assertSame(57, $result['totalItems']);
        self::assertSame(3, $result['totalPages']);
        self::assertCount(1, $this->client()->requests);
        $body = json_decode($this->client()->requests[0]['body'], true, 512, \JSON_THROW_ON_ERROR);
        self::assertSame(8, $body['from']);
        self::assertSame(2, $body['size']);
        self::assertTrue($body['track_scores']);
    }

    public function testAbsentScoreDoesNotBreakTheResult(): void
    {
        $this->boot(['show_score' => true]);

        $result = $this->search()->search(self::MATCH_ALL, Product::class);

        self::assertNull($result['items'][0]->score);
    }

    public function testEmptyResultHasOnePage(): void
    {
        $this->boot(['show_score' => true]);
        $this->client()->total = 0;

        self::assertSame(['items' => [], 'totalItems' => 0, 'totalPages' => 1], $this->search()->search(self::MATCH_ALL, Product::class, 2));
    }

    public function testPageOutsideWindowIsRejectedBeforeRequestingElasticsearch(): void
    {
        $this->boot();

        $this->expectException(BadRequestHttpException::class);
        try {
            $this->search()->search(self::MATCH_ALL, Product::class, \PHP_INT_MAX);
        } finally {
            self::assertSame([], $this->client()->requests);
        }
    }

    public function testInconsistentPaginationConfigurationFailsAtBuildTime(): void
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('Expected limit_per_page <= items_max_limit <= max_result_window.');
        $this->boot(['items_max_limit' => 1]);
    }

    public function testRoleProtectedSearchUsesSymfonySecurity(): void
    {
        $this->boot(security: true);
        $storage = $this->kernel->getContainer()->get('test.service_container')->get('security.token_storage');
        $user = new InMemoryUser('reader', null, ['ROLE_PRODUCT_SEARCH']);
        $storage->setToken(new UsernamePasswordToken($user, 'main', $user->getRoles()));

        self::assertSame(1, $this->search()->search(self::MATCH_ALL, Product::class, accessOptions: ['role' => 'ROLE_PRODUCT_SEARCH'])['totalItems']);

        $this->expectException(AccessDeniedException::class);
        $this->expectExceptionMessage('Search is private.');
        try {
            $this->search()->search('', Product::class, accessOptions: ['role' => 'ROLE_ADMIN', 'message' => 'Search is private.']);
        } finally {
            self::assertCount(1, $this->client()->requests);
        }
    }

    public function testProtectedSearchWithoutSecurityBundleFailsClosed(): void
    {
        $this->boot();

        $this->expectException(AccessDeniedException::class);
        try {
            $this->search()->search('', Product::class, accessOptions: ['role' => 'ROLE_PRODUCT_SEARCH']);
        } finally {
            self::assertSame([], $this->client()->requests);
        }
    }

    private function boot(array $config = [], bool $security = false): void
    {
        $this->kernel = new TestKernel($this->tempDir, $config, $security);
        $this->kernel->boot();
    }

    private function client(): RecordingClient
    {
        return $this->kernel->getContainer()->get(RecordingClient::class);
    }

    private function search(): ElasticQuerySearch
    {
        return $this->kernel->getContainer()->get('test.service_container')->get(ElasticQuerySearch::class);
    }
}
