<?php

declare(strict_types=1);

namespace Nzo\ElasticQueryBundle\Tests\Functional\Fixtures;

use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Psr18Client;
use Symfony\Component\HttpClient\Response\MockResponse;

class RecordingClient
{
    /** @var list<array{url: string, body: string}> */
    public array $requests = [];
    public int $total = 1;
    public ?float $score = null;
    public int $status = 200;
    public int $failedShards = 0;
    public bool $timedOut = false;

    public function create(): Psr18Client
    {
        return new Psr18Client(new MockHttpClient(function (string $method, string $url, array $options): MockResponse {
            $this->requests[] = ['url' => $url, 'body' => $options['body']];
            $body = [
                'took' => 1,
                'timed_out' => $this->timedOut,
                '_shards' => ['total' => 2, 'successful' => 2 - $this->failedShards, 'skipped' => 0, 'failed' => $this->failedShards],
                'hits' => [
                    'total' => ['value' => $this->total, 'relation' => 'eq'],
                    'max_score' => $this->score,
                    'hits' => 0 === $this->total ? [] : [['_id' => '42', '_score' => $this->score, '_source' => []]],
                ],
            ];

            return new MockResponse(json_encode($body, \JSON_THROW_ON_ERROR), [
                'http_code' => $this->status,
                'response_headers' => ['X-Elastic-Product: Elasticsearch', 'Content-Type: application/json'],
            ]);
        }));
    }
}
