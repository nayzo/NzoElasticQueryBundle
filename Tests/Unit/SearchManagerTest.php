<?php

declare(strict_types=1);

namespace Nzo\ElasticQueryBundle\Tests\Unit;

use FOS\ElasticaBundle\Configuration\IndexConfig;
use FOS\ElasticaBundle\Configuration\ManagerInterface;
use Nzo\ElasticQueryBundle\Manager\SearchManager;
use Nzo\ElasticQueryBundle\Service\IndexTools;
use Nzo\ElasticQueryBundle\Validator\SchemaValidator;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;

class SearchManagerTest extends TestCase
{
    public function testObjectAndArrayInputKeepTheSameMeaning(): void
    {
        $array = ['query' => ['search' => []]];
        $object = (object) ['query' => (object) ['search' => new \stdClass()]];
        $json = '{"query":{"search":{}}}';

        foreach ([$array, $object, $json] as $input) {
            self::assertSame('{"query":{"match_all":{}}}', json_encode($this->compile($input), \JSON_THROW_ON_ERROR));
        }
        self::assertSame([], $array['query']['search']);
    }

    public function testNestedGroupsPreserveNegationAndBooleanSemantics(): void
    {
        $query = $this->compile(['query' => ['search' => ['or' => [
            ['field' => 'status', 'notmatch' => 'draft'],
            ['and' => [
                ['field' => 'status', 'in' => ['published', 'archived']],
                ['field' => 'status', 'notin' => ['deleted']],
                ['field' => 'offers.sellers.name', 'isnull' => true],
                ['field' => 'details.label', 'isnull' => false],
            ]],
        ]]]]);

        self::assertSame(['bool' => ['should' => [
            ['bool' => ['must_not' => [['match' => ['status' => 'draft']]]]],
            ['bool' => ['must' => [
                ['terms' => ['status' => ['published', 'archived']]],
                ['bool' => ['must_not' => [['terms' => ['status' => ['deleted']]]]]],
                ['bool' => ['must_not' => [['nested' => ['path' => 'offers', 'query' => [
                    'nested' => ['path' => 'offers.sellers', 'query' => ['exists' => ['field' => 'offers.sellers.name']]],
                ]]]]]],
                ['exists' => ['field' => 'details.label']],
            ]]],
        ], 'minimum_should_match' => 1]], $query['query']);
    }

    public function testSortUsesNestedPathsFromTheMapping(): void
    {
        $query = $this->compile(['query' => ['search' => [], 'sort' => [
            ['field' => 'offers.sellers.name', 'order' => 'DESC'],
            ['field' => 'details.label', 'order' => 'ASC'],
        ]]]);

        self::assertSame([
            ['offers.sellers.name.sort' => ['order' => 'desc', 'nested' => ['path' => 'offers', 'nested' => ['path' => 'offers.sellers']]]],
            ['details.label' => ['order' => 'asc']],
        ], $query['sort']);
    }

    /** @dataProvider ranges */
    public function testRangeOperators(string $field, string $operator, mixed $value, array $expected): void
    {
        $query = $this->compile(['query' => ['search' => ['and' => ['field' => $field, $operator => $value]]]]);

        self::assertSame([['range' => [$field => $expected]]], $query['query']['bool']['must']);
    }

    public static function ranges(): iterable
    {
        yield 'exclusive lower' => ['price', 'gt', 0, ['gt' => 0]];
        yield 'inclusive lower' => ['releasedAt', 'gte', '2026-01-01', ['gte' => '2026-01-01']];
        yield 'exclusive upper' => ['price', 'lt', 1.5, ['lt' => 1.5]];
        yield 'inclusive upper' => ['releasedAt', 'lte', '2026-12-31T12:30', ['lte' => '2026-12-31T12:30']];
        yield 'closed pair' => ['price', 'range', [1, 2.5], ['gte' => 1, 'lte' => 2.5]];
        yield 'date as epoch milliseconds' => ['releasedAt', 'gt', 123456789, ['gt' => 123456789]];
    }

    public function testWildcardOnlyEnablesLeadingPatternsIfConfigured(): void
    {
        $prefix = $this->compile(['query' => ['search' => ['and' => ['field' => 'status', 'wildcard' => 'pub*']]]]);
        $suffix = $this->compile(['query' => ['search' => ['and' => ['field' => 'status', 'wildcard' => '*ished']]]], true);

        self::assertSame([['wildcard' => ['status' => 'pub*']]], $prefix['query']['bool']['must']);
        self::assertSame([['wildcard' => ['status' => '*ished']]], $suffix['query']['bool']['must']);
    }

    /** @dataProvider incompatibleConditions */
    public function testIncompatibleConditionIsRejected(string $field, string $operator, mixed $value): void
    {
        $this->expectException(BadRequestHttpException::class);
        $this->expectExceptionMessage('not supported by the mapped field type');

        $this->compile(['query' => ['search' => ['and' => ['field' => $field, $operator => $value]]]]);
    }

    public static function incompatibleConditions(): iterable
    {
        yield 'wildcard on number' => ['price', 'wildcard', '12*'];
        yield 'wildcard on date' => ['releasedAt', 'wildcard', '2026*'];
        yield 'non-numeric match on number' => ['price', 'match', 'published'];
        yield 'non-numeric term on number' => ['price', 'notin', [10, 'published']];
        yield 'date bound on number' => ['price', 'gte', '2026-01-01'];
        yield 'range on boolean' => ['available', 'lte', 1];
        yield 'boolean term on date' => ['releasedAt', 'in', [true]];
    }

    /** @dataProvider invalidQueries */
    public function testBadInputIsRejected(string|array $input): void
    {
        $this->expectException(BadRequestHttpException::class);

        $this->compile($input);
    }

    public static function invalidQueries(): iterable
    {
        yield 'invalid JSON' => ['{'];
        yield 'missing search' => ['{"query":{}}'];
        yield 'scalar root' => ['false'];
        yield 'JSON search list' => ['{"query":{"search":[]}}'];
        yield 'raw query syntax' => [['query' => ['search' => [], 'size' => 1]]];
        yield 'empty group' => [['query' => ['search' => ['and' => []]]]];
        yield 'empty child' => ['{"query":{"search":{"and":[{}]}}}'];
        yield 'mixed group and condition' => [['query' => ['search' => ['and' => ['or' => ['field' => 'status', 'match' => 'published'], 'field' => 'status']]]]];
        yield 'unknown operator' => [['query' => ['search' => ['and' => ['field' => 'status', 'unknown' => 'published']]]]];
        yield 'two operators' => [['query' => ['search' => ['and' => ['field' => 'status', 'match' => 'published', 'isnull' => true]]]]];
        yield 'not a scalar' => [['query' => ['search' => ['and' => ['field' => 'status', 'match' => ['published']]]]]];
        yield 'null match' => [['query' => ['search' => ['and' => ['field' => 'status', 'match' => null]]]]];
        yield 'non-finite JSON number' => ['{"query":{"search":{"and":{"field":"price","match":1e999}}}}'];
        yield 'wrong range types' => [['query' => ['search' => ['and' => ['field' => 'price', 'range' => ['2026-01-01', 10]]]]]];
        yield 'reversed range' => [['query' => ['search' => ['and' => ['field' => 'price', 'range' => [10, 1]]]]]];
        yield 'impossible date' => [['query' => ['search' => ['and' => ['field' => 'releasedAt', 'gte' => '2026-02-30']]]]];
        yield 'date with null byte' => [['query' => ['search' => ['and' => ['field' => 'releasedAt', 'gte' => "2026-01-01\0"]]]]];
        yield 'leading wildcard' => [['query' => ['search' => ['and' => ['field' => 'status', 'wildcard' => '?ublished']]]]];
        yield 'too many terms' => [['query' => ['search' => ['and' => ['field' => 'price', 'in' => range(1, 101)]]]]];
        yield 'too many sorts' => [['query' => ['search' => [], 'sort' => array_fill(0, 11, ['field' => 'status', 'order' => 'ASC'])]]];
        yield 'forbidden sort field' => [['query' => ['search' => [], 'sort' => [['field' => 'internal', 'order' => 'ASC']]]]];
        yield 'unsortable text' => [['query' => ['search' => [], 'sort' => [['field' => 'description', 'order' => 'ASC']]]]];
        yield 'too many nodes' => [['query' => ['search' => ['and' => array_fill(0, 100, ['field' => 'price', 'gte' => 1])]]]];
        yield 'too large' => [str_repeat(' ', 16384) . '{"query":{"search":{}}}'];

        $deep = ['field' => 'status', 'match' => 'published'];
        for ($i = 0; $i < 9; ++$i) {
            $deep = ['and' => $deep];
        }
        yield 'too deeply nested' => [['query' => ['search' => $deep]]];
    }

    private function compile(string|array|\stdClass $input, bool $allowLeadingWildcards = false): array
    {
        $index = new IndexConfig(['name' => 'catalog', 'model' => \stdClass::class, 'config' => [], 'mapping' => ['properties' => [
            'details' => ['properties' => ['label' => ['type' => 'keyword']]],
            'offers' => ['type' => 'nested', 'properties' => [
                'sellers' => ['type' => 'nested', 'properties' => [
                    'name' => ['fields' => ['sort' => ['type' => 'keyword']]],
                ]],
            ]],
            'status' => ['type' => 'keyword'],
            'price' => ['type' => 'float'],
            'releasedAt' => ['type' => 'date'],
            'available' => ['type' => 'boolean'],
            'description' => ['type' => 'text'],
            'internal' => ['type' => 'keyword'],
        ]]]);
        $schema = new SchemaValidator(16384);
        $indexTools = new IndexTools($this->createStub(ManagerInterface::class), ['catalog' => ['details.label', 'offers.sellers.name', 'status', 'price', 'releasedAt', 'available', 'description']]);

        return (new SearchManager($indexTools, $schema, $allowLeadingWildcards))->resolveQueryMapping($schema->decode($input), $index);
    }
}
