<?php

declare(strict_types=1);

namespace Drupal\search_api_warpsearch\Client;

use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\GuzzleException;
use Psr\Http\Message\ResponseInterface;

/**
 * Minimal WarpSearch HTTP client for one collection.
 *
 * Retries 429, 5xx and transport errors with backoff, honoring Retry-After;
 * other 4xx answers are not retried. Writes are idempotent (deterministic
 * document ids), so retrying them is safe. The API key is never logged or put
 * in an exception message.
 */
class WarpSearchClient {

  /**
   * Waits (seconds) before resubmitting bulk items rejected transiently.
   */
  public const ITEM_RETRY_WAITS = [2, 4, 8, 15, 15, 15];

  /**
   * Sleep function (seconds); replaceable in tests.
   *
   * @var callable
   */
  protected $sleeper = 'sleep';

  /**
   * Constructs a client.
   *
   * @param \GuzzleHttp\ClientInterface $http
   *   The HTTP client.
   * @param string $endpoint
   *   Base URL, such as https://api.warpsearch.io.
   * @param string $key
   *   The API key.
   * @param string $collection
   *   The collection name.
   * @param int $timeout
   *   Per-attempt timeout in seconds.
   * @param int $attempts
   *   Attempts for retryable failures (at least 1).
   * @param int $maxWait
   *   Longest wait between attempts, in seconds.
   * @param int $batchSize
   *   Most actions per bulk request.
   * @param bool $allowHttp
   *   Allow plain HTTP endpoints (local development only).
   * @param string $userAgent
   *   The User-Agent header.
   */
  public function __construct(
    protected ClientInterface $http,
    protected string $endpoint,
    protected string $key,
    protected string $collection,
    protected int $timeout = 30,
    protected int $attempts = 4,
    protected int $maxWait = 10,
    protected int $batchSize = 100,
    protected bool $allowHttp = FALSE,
    protected string $userAgent = 'WarpSearch.Drupal/1.x',
  ) {
    $this->endpoint = rtrim($endpoint, '/');
  }

  /**
   * Replaces the sleep function (tests).
   */
  public function setSleeper(callable $sleeper): void {
    $this->sleeper = $sleeper;
  }

  /**
   * Returns a copy that searches: fewer retries and shorter waits.
   */
  public function forSearching(): static {
    $client = clone $this;
    $client->attempts = 2;
    $client->maxWait = 1;
    $client->timeout = min($this->timeout, 10);
    return $client;
  }

  /**
   * The collection this client writes to.
   */
  public function getCollection(): string {
    return $this->collection;
  }

  /**
   * GET /v1/auth/me.
   */
  public function me(): array {
    return $this->request('GET', '/v1/auth/me');
  }

  /**
   * GET /v1/collections/{c}: name, permissions, doc_count.
   *
   * A 404 means the collection is missing or the key has no role on it.
   */
  public function collectionInfo(): array {
    return $this->request('GET', $this->collectionPath());
  }

  /**
   * GET /v1/collections/{c}/schema (monitor role).
   */
  public function getSchema(): array {
    return $this->request('GET', $this->collectionPath() . '/schema');
  }

  /**
   * PUT /v1/collections/{c}/schema (manage role, an editor key).
   *
   * Named fields are set, others are kept. An incompatible change (type,
   * analyzer, multi) answers 409 incompatible_schema.
   *
   * @param array $schema
   *   The schema document: ['fields' => [name => definition]].
   * @param string|null $key
   *   A key to use for this call only, instead of the configured one.
   */
  public function putSchema(array $schema, ?string $key = NULL): array {
    return $this->request('PUT', $this->collectionPath() . '/schema', $this->json($schema), 'application/json', $key);
  }

  /**
   * POST /compat/es/{c}/_search.
   */
  public function search(array $body): array {
    return $this->request('POST', $this->esPath() . '/_search', $this->json($body));
  }

  /**
   * POST /compat/es/{c}/_delete_by_query.
   */
  public function deleteByQuery(array $query, bool $refresh = TRUE): array {
    $path = $this->esPath() . '/_delete_by_query' . ($refresh ? '?refresh=true' : '?refresh=false');
    return $this->request('POST', $path, $this->json(['query' => $query]));
  }

  /**
   * Deletes every document matching a query.
   *
   * Uses _delete_by_query. Engines without it refuse with
   * unsupported_feature: then the matching ids are fetched one search page
   * at a time and deleted by id, until none are left.
   *
   * @param array $query
   *   An Elasticsearch query.
   * @param int $pageSize
   *   Ids fetched per search: at most the plan's result window.
   *
   * @return int|null
   *   The number of documents deleted by id, or NULL when the engine deleted
   *   them by query.
   */
  public function deleteWhere(array $query, int $pageSize = 50): ?int {
    try {
      $this->deleteByQuery($query);
      return NULL;
    }
    catch (WarpSearchException $e) {
      if ($e->getErrorCode() !== 'unsupported_feature') {
        throw $e;
      }
    }
    $deleted = 0;
    $previous = [];
    while (TRUE) {
      $response = $this->search([
        'query' => $query,
        'size' => max(1, $pageSize),
        '_source' => FALSE,
        'track_total_hits' => FALSE,
      ]);
      $ids = array_values(array_filter(array_map(
        fn($hit) => is_array($hit) && isset($hit['_id']) ? (string) $hit['_id'] : NULL,
        (array) ($response['hits']['hits'] ?? []),
      )));
      if (!$ids) {
        return $deleted;
      }
      if ($ids === $previous) {
        throw new WarpSearchException(sprintf('Deleted documents are still found (%s); try again later.', $ids[0]));
      }
      $failures = $this->bulk([], $ids, TRUE);
      if ($failures) {
        throw new WarpSearchException(sprintf('%d documents could not be deleted: %s', count($failures), (string) reset($failures)));
      }
      $deleted += count($ids);
      $previous = $ids;
    }
  }

  /**
   * POST /v1/collections/{c}/refresh: commit pending writes.
   */
  public function refresh(): array {
    return $this->request('POST', $this->collectionPath() . '/refresh');
  }

  /**
   * Indexes and deletes documents through the ES-compatible _bulk API.
   *
   * Splits by batch size, and in halves on 413. Items rejected with 429/5xx
   * inside a 200 answer (a warming collection) are resubmitted alone.
   *
   * @param array<string, array> $docs
   *   Documents to index, keyed by document id.
   * @param string[] $deleteIds
   *   Document ids to delete.
   * @param bool $refresh
   *   Commit after the last request.
   *
   * @return array<string, string>
   *   Permanent per-item failures: document id => reason. Empty on success.
   *
   * @throws \Drupal\search_api_warpsearch\Client\WarpSearchException
   */
  public function bulk(array $docs, array $deleteIds = [], bool $refresh = TRUE): array {
    $deleteIds = array_values($deleteIds);
    $count = count($docs) + count($deleteIds);
    if (!$count) {
      return [];
    }
    if ($count > max(1, $this->batchSize)) {
      return $this->splitBulk($docs, $deleteIds, $refresh);
    }
    $waits = self::ITEM_RETRY_WAITS;
    $failures = [];
    while (TRUE) {
      try {
        [$permanent, $transient] = $this->sendBulk($docs, $deleteIds, $refresh);
      }
      catch (WarpSearchException $e) {
        if ($e->getStatus() === 413 && $count > 1) {
          return $failures + $this->splitBulk($docs, $deleteIds, $refresh);
        }
        throw $e;
      }
      $failures += $permanent;
      if (!$transient) {
        return $failures;
      }
      if (!$waits) {
        throw new WarpSearchException(sprintf('WarpSearch did not accept %d documents in time: %s', count($transient), mb_substr((string) reset($transient), 0, 200)), 503, 'unavailable');
      }
      ($this->sleeper)(array_shift($waits));
      $docs = array_intersect_key($docs, $transient);
      $deleteIds = array_values(array_filter($deleteIds, fn($id) => isset($transient[(string) $id])));
      $count = count($docs) + count($deleteIds);
      if (!$count) {
        return $failures;
      }
    }
  }

  /**
   * Sends one bulk request.
   *
   * @return array
   *   [permanent failures (id => reason), transient failures (id => reason)].
   */
  protected function sendBulk(array $docs, array $deleteIds, bool $refresh): array {
    $lines = [];
    foreach ($docs as $id => $doc) {
      $lines[] = $this->json(['index' => ['_id' => (string) $id]]);
      $lines[] = $this->json($doc);
    }
    foreach ($deleteIds as $id) {
      $lines[] = $this->json(['delete' => ['_id' => (string) $id]]);
    }
    $path = $this->esPath() . '/_bulk' . ($refresh ? '?refresh=true' : '');
    $res = $this->request('POST', $path, implode("\n", $lines) . "\n", 'application/x-ndjson');
    $permanent = $transient = [];
    if (!empty($res['errors']) && isset($res['items']) && is_array($res['items'])) {
      foreach ($res['items'] as $item) {
        $item = is_array($item) ? reset($item) : NULL;
        if (!is_array($item) || !isset($item['error'], $item['_id'])) {
          continue;
        }
        $id = (string) $item['_id'];
        $error = $item['error'];
        $reason = is_array($error) ? trim(($error['type'] ?? '') . ': ' . ($error['reason'] ?? ''), ': ') : (string) $error;
        $status = (int) ($item['status'] ?? 0);
        if ($status === 429 || $status >= 500) {
          $transient[$id] = $reason;
        }
        else {
          $permanent[$id] = $reason;
        }
      }
    }
    return [$permanent, $transient];
  }

  /**
   * Sends a bulk in two halves; only the last half commits.
   */
  protected function splitBulk(array $docs, array $deleteIds, bool $refresh): array {
    $total = count($docs) + count($deleteIds);
    // Never more than the batch size per half, and at most half on a 413.
    $first = min((int) ceil($total / 2), max(1, $this->batchSize));
    $docCount = min($first, count($docs));
    $deleteCount = $first - $docCount;
    $a = $this->bulk(array_slice($docs, 0, $docCount, TRUE), array_slice($deleteIds, 0, $deleteCount), FALSE);
    $b = $this->bulk(array_slice($docs, $docCount, NULL, TRUE), array_slice($deleteIds, $deleteCount), $refresh);
    return $a + $b;
  }

  /**
   * Sends a request with the retry policy and decodes the JSON answer.
   *
   * @throws \Drupal\search_api_warpsearch\Client\WarpSearchException
   */
  protected function request(string $method, string $path, ?string $body = NULL, string $contentType = 'application/json', ?string $key = NULL): array {
    $key ??= $this->key;
    if ($key === '') {
      throw new WarpSearchException('No WarpSearch API key is configured.', 0, 'no_key');
    }
    if ($this->collection === '' && str_contains($path, '/collections/')) {
      throw new WarpSearchException('No WarpSearch collection is configured.', 0, 'no_collection');
    }
    $this->checkEndpoint();
    $options = [
      'timeout' => $this->timeout,
      'connect_timeout' => min(10, $this->timeout),
      'allow_redirects' => FALSE,
      'http_errors' => FALSE,
      'verify' => TRUE,
      'headers' => [
        'Authorization' => 'Bearer ' . $key,
        'Accept' => 'application/json',
        'User-Agent' => $this->userAgent,
      ],
    ];
    if ($body !== NULL) {
      $options['body'] = $body;
      $options['headers']['Content-Type'] = $contentType;
    }

    $attempt = 0;
    while (TRUE) {
      $attempt++;
      $response = NULL;
      $transportError = NULL;
      try {
        $response = $this->http->request($method, $this->endpoint . $path, $options);
        $status = $response->getStatusCode();
        $retry = $status === 429 || $status >= 500;
        $wait = max(1, min($this->maxWait, (int) $response->getHeaderLine('Retry-After')));
      }
      catch (GuzzleException $e) {
        $transportError = $e;
        $retry = TRUE;
        $wait = 1;
      }
      if ($retry && $attempt < max(1, $this->attempts)) {
        ($this->sleeper)(min($this->maxWait, $wait * $attempt));
        continue;
      }
      break;
    }

    if (!$response) {
      // The transport message can name the URL but never the key.
      throw new WarpSearchException(sprintf('WarpSearch %s %s failed: %s', $method, $path, (string) $transportError?->getMessage()), 0, 'transport', NULL, $transportError);
    }
    return $this->decode($response, $method, $path);
  }

  /**
   * Decodes an answer, or throws with the error details of either API.
   */
  protected function decode(ResponseInterface $response, string $method, string $path): array {
    $status = $response->getStatusCode();
    $raw = (string) $response->getBody();
    $json = $raw === '' ? [] : json_decode($raw, TRUE);
    $requestId = $response->getHeaderLine('X-Request-Id') ?: NULL;
    if ($status < 200 || $status >= 300) {
      // Native API: RFC 9457 problem details; ES API: {"error":{type,reason}}.
      $detail = $raw;
      $code = NULL;
      if (is_array($json)) {
        if (isset($json['error']) && is_array($json['error'])) {
          $detail = $json['error']['reason'] ?? $detail;
          $code = $json['error']['type'] ?? NULL;
        }
        else {
          $detail = $json['detail'] ?? $json['title'] ?? $detail;
          $code = $json['code'] ?? NULL;
        }
        $requestId = $json['request_id'] ?? $requestId;
      }
      $message = sprintf('WarpSearch %s %s failed with %d: %s', $method, $path, $status, mb_substr((string) (is_scalar($detail) ? $detail : json_encode($detail)), 0, 500));
      if ($requestId) {
        $message .= sprintf(' (request %s)', $requestId);
      }
      throw new WarpSearchException($message, $status, is_string($code) ? $code : NULL, $requestId ? (string) $requestId : NULL);
    }
    if ($raw !== '' && !is_array($json)) {
      throw new WarpSearchException(sprintf('WarpSearch %s %s returned invalid JSON.', $method, $path), $status, 'invalid_response', $requestId);
    }
    return is_array($json) ? $json : [];
  }

  /**
   * Refuses endpoints that could leak the key: HTTPS only, no credentials.
   */
  protected function checkEndpoint(): void {
    $parts = parse_url($this->endpoint);
    $scheme = strtolower($parts['scheme'] ?? '');
    $ok = !empty($parts['host']) && !isset($parts['user']) && !isset($parts['pass'])
      && ($scheme === 'https' || ($scheme === 'http' && $this->allowHttp));
    if (!$ok) {
      throw new WarpSearchException('The WarpSearch API URL must use HTTPS without embedded credentials.', 0, 'insecure_endpoint');
    }
  }

  /**
   * Path of the collection in the native API.
   */
  protected function collectionPath(): string {
    return '/v1/collections/' . rawurlencode($this->collection);
  }

  /**
   * Path of the collection in the ES-compatible API.
   */
  protected function esPath(): string {
    return '/compat/es/' . rawurlencode($this->collection);
  }

  /**
   * Encodes JSON; empty arrays of objects are the caller's concern.
   */
  protected function json(mixed $value): string {
    return json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE);
  }

}
