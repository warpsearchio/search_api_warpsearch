<?php

declare(strict_types=1);

namespace Drupal\Tests\search_api_warpsearch\Unit;

use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use Drupal\search_api_warpsearch\Client\WarpSearchClient;
use Drupal\search_api_warpsearch\Client\WarpSearchException;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;

/**
 * Tests the HTTP client: retries, bulk splitting, errors, endpoint checks.
 */
#[CoversClass(WarpSearchClient::class)]
#[Group('search_api_warpsearch')]
class WarpSearchClientTest extends UnitTestCase {

  /**
   * Requests sent, as Guzzle history entries.
   */
  protected array $history = [];

  /**
   * Waits the client asked for.
   */
  protected array $sleeps = [];

  /**
   * Builds a client answering with the given responses.
   */
  protected function client(array $responses, int $batchSize = 100, string $endpoint = 'https://api.example.test'): WarpSearchClient {
    $this->history = [];
    $this->sleeps = [];
    $stack = HandlerStack::create(new MockHandler($responses));
    $stack->push(Middleware::history($this->history));
    $client = new WarpSearchClient(new Client(['handler' => $stack]), $endpoint, 'ws_live_secret', 'shop', 30, 4, 10, $batchSize);
    $client->setSleeper(function ($s) {
      $this->sleeps[] = $s;
    });
    return $client;
  }

  /**
   * Sends auth, user agent and parses JSON.
   */
  public function testRequestHeaders(): void {
    $client = $this->client([new Response(200, [], '{"name":"shop","permissions":["write"]}')]);
    $this->assertSame('shop', $client->collectionInfo()['name']);
    $request = $this->history[0]['request'];
    $this->assertSame('GET', $request->getMethod());
    $this->assertSame('https://api.example.test/v1/collections/shop', (string) $request->getUri());
    $this->assertSame('Bearer ws_live_secret', $request->getHeaderLine('Authorization'));
    $this->assertStringStartsWith('WarpSearch.Drupal/', $request->getHeaderLine('User-Agent'));
  }

  /**
   * A 503 with Retry-After is retried; a 400 is not.
   */
  public function testRetries(): void {
    $client = $this->client([
      new Response(503, ['Retry-After' => '3'], '{"code":"warming_up"}'),
      new Response(429),
      new Response(200, [], '{"hits":{"total":{"value":0},"hits":[]}}'),
    ]);
    $client->search(['query' => ['match_all' => (object) []]]);
    $this->assertCount(3, $this->history);
    $this->assertSame([3, 2], $this->sleeps);

    $client = $this->client([new Response(400, [], '{"error":{"type":"parsing_exception","reason":"bad"}}')]);
    try {
      $client->search([]);
      $this->fail('No exception.');
    }
    catch (WarpSearchException $e) {
      $this->assertSame(400, $e->getStatus());
      $this->assertSame('parsing_exception', $e->getErrorCode());
      $this->assertStringContainsString('bad', $e->getMessage());
      $this->assertStringNotContainsString('ws_live_secret', $e->getMessage());
    }
    $this->assertCount(1, $this->history);
  }

  /**
   * Problem details of the native API are parsed, with the request id.
   */
  public function testProblemDetails(): void {
    $client = $this->client([new Response(404, [], '{"code":"not_found","detail":"no such collection","request_id":"r-1"}')]);
    try {
      $client->getSchema();
      $this->fail('No exception.');
    }
    catch (WarpSearchException $e) {
      $this->assertSame(404, $e->getStatus());
      $this->assertSame('not_found', $e->getErrorCode());
      $this->assertSame('r-1', $e->getRequestId());
    }
  }

  /**
   * Bulk sends NDJSON, commits on the last request and reports item errors.
   */
  public function testBulk(): void {
    $client = $this->client([
      new Response(200, [], json_encode(['errors' => TRUE, 'items' => [
        ['index' => ['_id' => 'a', 'status' => 201]],
        ['index' => ['_id' => 'b', 'status' => 400, 'error' => ['type' => 'invalid_value', 'reason' => 'bad int']]],
        ['delete' => ['_id' => 'c', 'status' => 200]],
      ]])),
    ]);
    $failures = $client->bulk(['a' => ['x' => 1], 'b' => ['x' => 'y']], ['c']);
    $this->assertSame(['b' => 'invalid_value: bad int'], $failures);
    $request = $this->history[0]['request'];
    $this->assertSame('/compat/es/shop/_bulk', $request->getUri()->getPath());
    $this->assertSame('refresh=true', $request->getUri()->getQuery());
    $this->assertSame('application/x-ndjson', $request->getHeaderLine('Content-Type'));
    $lines = explode("\n", (string) $request->getBody());
    $this->assertSame('{"index":{"_id":"a"}}', $lines[0]);
    $this->assertSame('{"delete":{"_id":"c"}}', $lines[4]);
    $this->assertSame('', end($lines));
  }

  /**
   * Bulks are split by batch size, and in halves on 413.
   */
  public function testBulkSplit(): void {
    $ok = fn() => new Response(200, [], '{"errors":false,"items":[]}');
    $client = $this->client([$ok(), $ok(), $ok()], 2);
    $client->bulk(['a' => [], 'b' => [], 'c' => [], 'd' => [], 'e' => []]);
    $this->assertCount(3, $this->history);
    // Only the last request commits.
    $this->assertSame(['', '', 'refresh=true'], array_map(fn($h) => $h['request']->getUri()->getQuery(), $this->history));

    $client = $this->client([new Response(413), $ok(), $ok()]);
    $client->bulk(['a' => [], 'b' => []]);
    $this->assertCount(3, $this->history);
    $this->assertSame(2, substr_count((string) $this->history[0]['request']->getBody(), '"index"'));
    $this->assertSame(1, substr_count((string) $this->history[1]['request']->getBody(), '"index"'));
  }

  /**
   * Items rejected transiently inside a 200 answer are resubmitted alone.
   */
  public function testTransientItems(): void {
    $client = $this->client([
      new Response(200, [], json_encode(['errors' => TRUE, 'items' => [
        ['index' => ['_id' => 'a', 'status' => 201]],
        ['index' => ['_id' => 'b', 'status' => 503, 'error' => ['type' => 'warming_up', 'reason' => 'cold']]],
      ]])),
      new Response(200, [], '{"errors":false,"items":[]}'),
    ]);
    $this->assertSame([], $client->bulk(['a' => [], 'b' => []]));
    $this->assertSame([2], $this->sleeps);
    $body = (string) $this->history[1]['request']->getBody();
    $this->assertStringContainsString('"b"', $body);
    $this->assertStringNotContainsString('"a"', $body);
  }

  /**
   * Plain HTTP and URLs with credentials are refused.
   */
  public function testEndpointChecks(): void {
    foreach (['http://api.example.test', 'https://u:p@api.example.test', 'api.example.test'] as $endpoint) {
      $client = $this->client([], 100, $endpoint);
      try {
        $client->me();
        $this->fail("$endpoint was accepted.");
      }
      catch (WarpSearchException $e) {
        $this->assertSame('insecure_endpoint', $e->getErrorCode());
      }
      $this->assertCount(0, $this->history);
    }
  }

}
