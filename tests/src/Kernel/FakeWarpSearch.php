<?php

declare(strict_types=1);

namespace Drupal\Tests\search_api_warpsearch\Kernel;

use GuzzleHttp\Promise\Create;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Psr7\Response;
use Psr\Http\Message\RequestInterface;

/**
 * An in-memory stand-in for the WarpSearch API, as a Guzzle handler.
 *
 * Keeps the schema and the documents of one collection and records every
 * request. Searches return every document of the requested ws_store_s (the
 * query itself is not evaluated: tests assert on the request body), and terms
 * aggregations are counted over those documents.
 */
class FakeWarpSearch {

  /**
   * Recorded requests: [method, path, query, body (decoded), key].
   */
  public array $requests = [];

  /**
   * Field name => definition.
   *
   * @var array<string, mixed>
   */
  public array $fields = [];

  /**
   * Document id => document.
   */
  public array $docs = [];

  /**
   * Keys and their permissions.
   */
  public array $keys = [
    'ws_writer' => ['monitor', 'read', 'write'],
    'ws_editor' => ['monitor', 'read', 'write', 'manage'],
  ];

  /**
   * Next search answers to send instead of the computed ones.
   *
   * @var \GuzzleHttp\Psr7\Response[]
   */
  public array $searchOverride = [];

  /**
   * Whether _delete_by_query is supported, as on newer engines.
   */
  public bool $deleteByQuery = TRUE;

  /**
   * Handles a request.
   */
  public function __invoke(RequestInterface $request, array $options): PromiseInterface {
    return Create::promiseFor($this->handle($request));
  }

  /**
   * Answers a request.
   */
  protected function handle(RequestInterface $request): Response {
    $key = substr($request->getHeaderLine('Authorization'), 7);
    $path = $request->getUri()->getPath();
    $raw = (string) $request->getBody();
    $method = $request->getMethod();
    $body = str_ends_with($path, '/_bulk') ? $raw : json_decode($raw, TRUE);
    $this->requests[] = [$method, $path, $request->getUri()->getQuery(), $body, $key];

    $permissions = $this->keys[$key] ?? NULL;
    if ($permissions === NULL) {
      return $this->json(401, ['code' => 'unauthorized', 'detail' => 'invalid key']);
    }
    if ($path === '/v1/auth/me') {
      return $this->json(200, ['role' => 'writer']);
    }
    if ($path === '/v1/collections/shop') {
      return $this->json(200, ['name' => 'shop', 'permissions' => $permissions, 'doc_count' => count($this->docs)]);
    }
    if ($path === '/v1/collections/shop/schema') {
      if ($method === 'PUT') {
        if (!in_array('manage', $permissions, TRUE)) {
          return $this->json(403, ['code' => 'forbidden', 'detail' => 'manage role required']);
        }
        $this->fields = $body['fields'] + $this->fields;
      }
      return $this->json(200, ['fields' => $this->fields]);
    }
    if ($path === '/compat/es/shop/_bulk') {
      return $this->bulk($raw);
    }
    if ($path === '/compat/es/shop/_delete_by_query') {
      if (!$this->deleteByQuery) {
        return $this->json(400, [
          'error' => ['type' => 'unsupported_feature', 'reason' => 'not supported: delete by query'],
          'status' => 400,
        ]);
      }
      $deleted = 0;
      foreach ($this->docs as $id => $doc) {
        if ($this->matchesTerms($doc, $body['query'])) {
          unset($this->docs[$id]);
          $deleted++;
        }
      }
      return $this->json(200, ['deleted' => $deleted]);
    }
    if ($path === '/compat/es/shop/_search') {
      if ($this->searchOverride) {
        return array_shift($this->searchOverride);
      }
      return $this->search($body);
    }
    return $this->json(404, ['code' => 'not_found', 'detail' => $path]);
  }

  /**
   * Applies a bulk request.
   */
  protected function bulk(string $raw): Response {
    $lines = array_values(array_filter(explode("\n", $raw), fn(string $line) => $line !== ''));
    $items = [];
    for ($i = 0; $i < count($lines); $i++) {
      $action = json_decode($lines[$i], TRUE);
      if (isset($action['index'])) {
        $id = $action['index']['_id'];
        $doc = json_decode($lines[++$i], TRUE);
        foreach (array_keys($doc) as $name) {
          if (!str_starts_with($name, 'ws_') && !isset($this->fields[$name])) {
            $error = ['type' => 'unknown_field', 'reason' => $name];
            $items[] = ['index' => ['_id' => $id, 'status' => 400, 'error' => $error]];
            continue 2;
          }
        }
        $this->docs[$id] = $doc;
        $items[] = ['index' => ['_id' => $id, 'status' => 201]];
      }
      elseif (isset($action['delete'])) {
        unset($this->docs[$action['delete']['_id']]);
        $items[] = ['delete' => ['_id' => $action['delete']['_id'], 'status' => 200]];
      }
    }
    $errors = (bool) array_filter($items, fn($item) => isset(reset($item)['error']));
    return $this->json(200, ['errors' => $errors, 'items' => $items]);
  }

  /**
   * Returns the documents of the requested store, with aggregations.
   */
  protected function search(array $body): Response {
    $store = $body['query']['bool']['filter'][0]['term']['ws_store_s'] ?? NULL;
    $docs = array_filter($this->docs, fn($doc) => $doc['ws_store_s'] === $store);
    if (($body['_source'] ?? TRUE) === FALSE) {
      // An id listing: honor every term filter.
      $docs = array_filter($docs, fn($doc) => $this->matchesTerms($doc, $body['query']));
    }
    $hits = [];
    foreach (array_slice($docs, $body['from'] ?? 0, $body['size'] ?? 10, TRUE) as $id => $doc) {
      $hits[] = ['_id' => $id, '_score' => 1.0, '_source' => ['ws_key_s' => $doc['ws_key_s']]];
    }
    $response = ['hits' => ['total' => ['value' => count($docs), 'relation' => 'eq'], 'hits' => $hits]];
    if (!empty($body['aggs'])) {
      $response['aggregations'] = $this->aggregations($body['aggs'], $docs);
    }
    return $this->json(200, $response);
  }

  /**
   * Counts terms aggregations; filter wrappers count everything.
   */
  protected function aggregations(array $aggs, array $docs): array {
    $out = [];
    foreach ($aggs as $name => $agg) {
      if (isset($agg['terms'])) {
        $counts = [];
        foreach ($docs as $doc) {
          foreach ((array) ($doc[$agg['terms']['field']] ?? []) as $value) {
            $key = is_bool($value) ? (int) $value : $value;
            $counts[$key] = ($counts[$key] ?? 0) + 1;
          }
        }
        arsort($counts);
        $buckets = [];
        foreach (array_slice($counts, 0, $agg['terms']['size'], TRUE) as $key => $count) {
          $buckets[] = ['key' => $key, 'doc_count' => $count];
        }
        $out[$name] = ['buckets' => $buckets];
      }
      elseif (isset($agg['filter'])) {
        $out[$name] = ['doc_count' => count($docs)] + $this->aggregations($agg['aggs'] ?? [], $docs);
      }
    }
    return $out;
  }

  /**
   * Whether a document matches every term filter of a bool query.
   */
  protected function matchesTerms(array $doc, array $query): bool {
    foreach ($query['bool']['filter'] ?? [] as $clause) {
      foreach ($clause['term'] ?? [] as $field => $value) {
        if (($doc[$field] ?? NULL) !== $value) {
          return FALSE;
        }
      }
    }
    return TRUE;
  }

  /**
   * The requests to a path.
   */
  public function requestsTo(string $pathSuffix, ?string $method = NULL): array {
    return array_values(array_filter($this->requests, fn($r) => str_ends_with($r[1], $pathSuffix) && ($method === NULL || $r[0] === $method)));
  }

  /**
   * A JSON response.
   */
  public function json(int $status, array $body): Response {
    return new Response($status, ['Content-Type' => 'application/json'], json_encode($body));
  }

}
