<?php

declare(strict_types=1);

namespace Drupal\Tests\search_api_warpsearch\Kernel;

use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\search_api\Functional\ExampleContentTrait;
use Drupal\search_api\Entity\Index;
use Drupal\search_api\Entity\Server;
use Drupal\search_api\IndexInterface;
use Drupal\search_api_warpsearch\Plugin\search_api\backend\WarpSearchBackend;
use GuzzleHttp\Client;
use GuzzleHttp\HandlerStack;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the backend end to end against an in-memory WarpSearch API.
 */
#[CoversClass(WarpSearchBackend::class)]
#[Group('search_api_warpsearch')]
#[RunTestsInSeparateProcesses]
class WarpSearchBackendTest extends KernelTestBase {

  use ExampleContentTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'field',
    'search_api',
    'user',
    'system',
    'entity_test',
    'filter',
    'text',
    'search_api_test_example_content',
    'search_api_warpsearch',
  ];

  /**
   * The fake API.
   */
  protected FakeWarpSearch $fake;

  /**
   * The index.
   */
  protected IndexInterface $index;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installSchema('search_api', ['search_api_item']);
    $this->installSchema('user', ['users_data']);
    $this->installEntitySchema('entity_test_mulrev_changed');
    $this->installEntitySchema('search_api_task');
    $this->installConfig(['search_api_test_example_content', 'search_api']);
    $this->setUpExampleStructure();
    $this->insertExampleContent();

    $this->fake = new FakeWarpSearch();
    $this->container->set('search_api_warpsearch.http_client', new Client(['handler' => HandlerStack::create($this->fake)]));

    Server::create([
      'id' => 'ws',
      'name' => 'WarpSearch',
      'backend' => 'warpsearch',
      'backend_config' => [
        'endpoint' => 'https://api.example.test',
        'collection' => 'shop',
        'api_key' => 'ws_writer',
      ],
    ])->save();

    $datasource = 'entity:entity_test_mulrev_changed';
    $field = fn(string $label, string $type, string $path, float $boost = 1.0) => [
      'label' => $label,
      'type' => $type,
      'datasource_id' => $datasource,
      'property_path' => $path,
      'boost' => $boost,
    ];
    $index = Index::create([
      'id' => 'content',
      'name' => 'Content',
      'server' => 'ws',
      'datasource_settings' => [$datasource => []],
      'tracker_settings' => ['default' => []],
      'field_settings' => [
        'id' => $field('ID', 'integer', 'id'),
        'name' => $field('Name', 'text', 'name', 5.0),
        'body' => $field('Body', 'text', 'body'),
        'type' => $field('Type', 'string', 'type'),
        'keywords' => $field('Keywords', 'string', 'keywords'),
        'category' => $field('Category', 'string', 'category'),
        'width' => $field('Width', 'decimal', 'width'),
        'created' => $field('Created', 'date', 'created'),
      ],
      'options' => ['index_directly' => FALSE, 'cron_limit' => 50],
    ]);
    $index->save();
    $this->index = $index;
  }

  /**
   * The backend of the test server.
   */
  protected function backend(): WarpSearchBackend {
    $backend = Server::load('ws')->getBackend();
    $this->assertInstanceOf(WarpSearchBackend::class, $backend);
    return $backend;
  }

  /**
   * A writer key cannot add fields; an editor key can, once.
   */
  public function testSchema(): void {
    // Saving the index tried the writer key and warned.
    $warnings = \Drupal::messenger()->messagesByType('warning');
    $this->assertNotEmpty($warnings);
    $this->assertStringContainsString('WarpSearch schema', (string) end($warnings));
    $this->assertCount(0, $this->fake->fields);

    // Indexing refuses to write documents with missing fields.
    $this->assertSame(0, $this->index->indexItems());
    $this->assertSame([], $this->fake->requestsTo('/_bulk'));

    $status = $this->backend()->schemaStatus($this->index);
    $this->assertFalse($status['ok']);
    // Eight index fields, two sort companions and five system fields.
    $this->assertCount(15, $status['missing']);

    $this->assertSame(15, $this->backend()->applySchema('ws_editor'));
    $put = $this->fake->requestsTo('/schema', 'PUT');
    $this->assertSame('ws_editor', end($put)[4]);
    /** @var array<string, mixed> $fields */
    $fields = $this->fake->fields;
    $this->assertSame(['type' => 'string', 'multi' => FALSE], $fields['ws_store_s']);
    $this->assertSame(['type' => 'text', 'multi' => 'array', 'analyzer' => 'standard'], $fields['content_name']);
    $this->assertSame(['type' => 'string', 'multi' => FALSE], $fields['content_name_sort']);
    $this->assertSame(['type' => 'string', 'multi' => 'set'], $fields['content_keywords']);
    $this->assertSame(['type' => 'double', 'multi' => 'array'], $fields['content_width']);
    $this->assertSame(['type' => 'date', 'multi' => 'array'], $fields['content_created']);
    $this->assertTrue($this->backend()->schemaStatus($this->index)['ok']);
    $this->assertSame(0, $this->backend()->applySchema('ws_editor'));

    // An incompatible field is reported, not overwritten.
    $this->fake->fields['content_width'] = ['type' => 'string', 'multi' => 'set'];
    $status = $this->backend()->schemaStatus($this->index);
    $this->assertSame(['content_width'], array_keys($status['incompatible']));
  }

  /**
   * Items are indexed with system fields, and deleted.
   */
  public function testIndexing(): void {
    $this->backend()->applySchema('ws_editor');
    $this->assertSame(5, $this->index->indexItems());
    $this->assertCount(5, $this->fake->docs);
    $doc = $this->fake->docs['content:entity:entity_test_mulrev_changed/1:en'];
    $this->assertSame('drupal', $doc['ws_source_s']);
    $this->assertSame('content', $doc['ws_store_s']);
    $this->assertSame('entity:entity_test_mulrev_changed', $doc['ws_type_s']);
    $this->assertSame('entity:entity_test_mulrev_changed/1:en', $doc['ws_key_s']);
    $this->assertSame('en', $doc['ws_culture_s']);
    $this->assertSame([1], $doc['content_id']);
    $this->assertSame(['test test case Case casE'], $doc['content_body']);
    $this->assertSame('foo bar baz foobaz föö smile' . json_decode('"\u1F601"'), $doc['content_name'][0]);
    $this->assertSame(mb_strtolower($doc['content_name'][0]), $doc['content_name_sort']);
    $this->assertMatchesRegularExpression('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ$/', $doc['content_created'][0]);
    $this->assertArrayNotHasKey('content_width', $doc);
    $this->assertSame([2.0], $this->fake->docs['content:entity:entity_test_mulrev_changed/5:en']['content_width']);
    $bulk = $this->fake->requestsTo('/_bulk');
    $this->assertSame('refresh=true', end($bulk)[2]);
    $this->assertSame('ws_writer', end($bulk)[4]);

    // Deleting an entity deletes its document.
    $this->removeTestEntity(1);
    $this->assertCount(4, $this->fake->docs);
    $this->assertArrayNotHasKey('content:entity:entity_test_mulrev_changed/1:en', $this->fake->docs);

    // Adding a field marks every item for reindexing.
    $this->assertSame(0, $this->index->getTrackerInstance()->getRemainingItemsCount());
    $this->index->addField(\Drupal::getContainer()->get('search_api.fields_helper')->createField($this->index, 'user_id', [
      'label' => 'Owner',
      'type' => 'integer',
      'datasource_id' => 'entity:entity_test_mulrev_changed',
      'property_path' => 'user_id',
    ]));
    $this->index->save();
    $this->assertSame(4, $this->index->getTrackerInstance()->getRemainingItemsCount());

    // Clearing the index deletes this index's documents only.
    $this->fake->docs['other:1'] = ['ws_store_s' => 'other', 'ws_key_s' => '1'];
    $this->index->clear();
    $request = $this->fake->requestsTo('/_delete_by_query');
    $this->assertSame(['bool' => ['filter' => [['term' => ['ws_store_s' => 'content']]]]], end($request)[3]['query']);
    $this->assertSame(['other:1'], array_keys($this->fake->docs));
  }

  /**
   * Search API queries become WarpSearch searches; results come back.
   */
  public function testSearch(): void {
    $this->backend()->applySchema('ws_editor');
    $this->index->indexItems();

    $query = $this->index->query();
    $query->keys('foo bar');
    $query->addCondition('type', 'item');
    $query->addCondition('width', [1, 3], 'BETWEEN');
    $query->addCondition('keywords', NULL, '<>');
    $query->sort('name');
    $query->sort('search_api_relevance', 'DESC');
    $query->range(0, 2);
    $query->setLanguages(['en', 'und']);
    $query->setOption('search_api_facets', [
      'category' => ['field' => 'category', 'limit' => 10, 'operator' => 'or', 'min_count' => 1, 'missing' => FALSE],
      'keywords' => ['field' => 'keywords', 'limit' => 0, 'operator' => 'and', 'min_count' => 2, 'missing' => TRUE],
    ]);
    $group = $query->createConditionGroup('OR', ['facet:category']);
    $group->addCondition('category', 'item_category');
    $query->addConditionGroup($group);
    $results = $query->execute();

    $requests = $this->fake->requestsTo('/_search');
    $body = end($requests)[3];
    $filter = $body['query']['bool']['filter'];
    $this->assertSame(['term' => ['ws_store_s' => 'content']], $filter[0]);
    $this->assertSame(['terms' => ['ws_culture_s' => ['en', 'inv']]], $filter[1]);
    $this->assertContains(['term' => ['content_type' => 'item']], $filter);
    $this->assertContains(['range' => ['content_width' => ['gte' => 1.0, 'lte' => 3.0]]], $filter);
    $this->assertContains(['exists' => ['field' => 'content_keywords']], $filter);
    $this->assertSame([
      'combined_fields' => [
        'query' => 'foo bar',
        'fields' => ['content_body', 'content_name^5'],
        'operator' => 'and',
      ],
    ], $body['query']['bool']['must'][0]);
    $this->assertSame([['content_name_sort' => ['order' => 'asc']], ['_score' => ['order' => 'desc']]], $body['sort']);
    $this->assertSame(0, $body['from']);
    $this->assertSame(2, $body['size']);
    $this->assertSame(['ws_key_s'], $body['_source']);
    $this->assertSame(['bool' => ['filter' => [['term' => ['content_category' => 'item_category']]]]], $body['post_filter']);
    // The OR facet ignores its own filter; the AND facet counts with it.
    $this->assertSame(['terms' => ['field' => 'content_category', 'size' => 10]], $body['aggs']['facet_0']);
    $this->assertSame(['bool' => ['filter' => [['term' => ['content_category' => 'item_category']]]]], $body['aggs']['facet_1']['filter']);
    $this->assertSame(['terms' => ['field' => 'content_keywords', 'size' => 100]], $body['aggs']['facet_1']['aggs']['facet_1']);
    $this->assertArrayHasKey('facet_1_missing', $body['aggs']['facet_1']['aggs']);
    $this->assertSame(['content_name', 'content_body'], array_keys($body['highlight']['fields']));
    $this->assertFalse($body['highlight']['require_field_match']);

    $this->assertSame(5, $results->getResultCount());
    $this->assertCount(2, $results->getResultItems());
    $this->assertSame(['entity:entity_test_mulrev_changed/1:en', 'entity:entity_test_mulrev_changed/2:en'], array_keys($results->getResultItems()));
    $facets = $results->getExtraData('search_api_facets');
    $this->assertSame([
      ['filter' => '"item_category"', 'count' => 2],
      ['filter' => '"article_category"', 'count' => 2],
    ], $facets['category']);
    // min_count 2 drops single values; documents without keywords count as
    // missing (the fake counts every document there).
    $this->assertContains(['filter' => '"grape"', 'count' => 3], $facets['keywords']);
    $this->assertNotContains('"banana"', array_column($facets['keywords'], 'filter'));
    $this->assertContains(['filter' => '!', 'count' => 5], $facets['keywords']);
  }

  /**
   * Highlighted fragments become safe excerpts.
   */
  public function testExcerpt(): void {
    $this->fake->searchOverride[] = $this->fake->json(200, ['hits' => [
      'total' => ['value' => 1],
      'hits' => [[
        '_id' => 'content:entity:entity_test_mulrev_changed/3:en',
        '_score' => 2.5,
        '_source' => ['ws_key_s' => 'entity:entity_test_mulrev_changed/3:en'],
        'highlight' => [
          'content_name' => ['<mark>bar</mark> <script>x</script>'],
          'content_body' => ['test <mark>foobar</mark> Case'],
        ],
      ]],
    ]]);
    $results = $this->index->query()->keys('bar')->execute();
    $item = $results->getResultItems()['entity:entity_test_mulrev_changed/3:en'];
    $this->assertSame(2.5, $item->getScore());
    $this->assertSame('<strong>bar</strong> &lt;script&gt;x&lt;/script&gt; … test <strong>foobar</strong> Case', $item->getExcerpt());
  }

  /**
   * A failed search returns no results and a warning, not an error.
   */
  public function testSearchFailure(): void {
    $this->fake->searchOverride[] = $this->fake->json(400, [
      'error' => ['type' => 'query_error', 'reason' => 'bad query'],
    ]);
    $results = $this->index->query()->keys('foo')->execute();
    $this->assertSame(0, $results->getResultCount());
    $this->assertSame([], $results->getResultItems());
    $this->assertNotEmpty($results->getWarnings());
  }

  /**
   * The server reports its connection.
   */
  public function testConnectionStatus(): void {
    $status = $this->backend()->connectionStatus();
    $this->assertTrue($status['ok']);
    $this->assertStringContainsString('Connected to collection "shop"', $status['message']);
    $this->assertTrue($this->backend()->isAvailable());

    $server = Server::load('ws');
    $server->setBackendConfig(['api_key' => 'ws_bad'] + $server->getBackendConfig())->save();
    $backend = Server::load('ws')->getBackend();
    $this->assertInstanceOf(WarpSearchBackend::class, $backend);
    $status = $backend->connectionStatus();
    $this->assertFalse($status['ok']);
    $this->assertStringContainsString('401', $status['message']);
  }

  /**
   * Full-text IN and ranges, and page clamping.
   */
  public function testConditionEdgeCases(): void {
    $query = $this->index->query();
    $query->addCondition('name', ['Red Wine', 'bar'], 'IN');
    $query->addCondition('name', 'f', '>=');
    $query->range(0, 500);
    $results = $query->execute();

    $requests = $this->fake->requestsTo('/_search');
    $filter = end($requests)[3]['query']['bool']['filter'];
    $this->assertSame([
      'bool' => [
        'should' => [
          ['match' => ['content_name' => ['query' => 'Red Wine', 'operator' => 'and']]],
          ['match' => ['content_name' => ['query' => 'bar', 'operator' => 'and']]],
        ],
        'minimum_should_match' => 1,
      ],
    ], $filter[1]);
    $this->assertSame(['range' => ['content_name_sort' => ['gte' => 'f']]], $filter[2]);
    $this->assertSame(50, end($requests)[3]['size']);
    $this->assertStringContainsString('At most 50 results', implode(' ', $results->getWarnings()));
  }

  /**
   * Changing where documents are stored reindexes; other settings do not.
   */
  public function testServerChangeReindexes(): void {
    $this->backend()->applySchema('ws_editor');
    $this->index->indexItems();
    $tracker = fn() => Index::load('content')->getTrackerInstance()->getRemainingItemsCount();
    $this->assertSame(0, $tracker());

    $server = Server::load('ws');
    $server->setBackendConfig(['max_hits' => 20] + $server->getBackendConfig())->save();
    $this->assertSame(0, $tracker());

    $server = Server::load('ws');
    $server->setBackendConfig(['prefix' => 'site2_'] + $server->getBackendConfig())->save();
    $this->assertSame(5, $tracker());
  }

  /**
   * Collection names follow the WarpSearch rules.
   */
  public function testCollectionNames(): void {
    $this->assertSame('my-site_prod', WarpSearchBackend::normalizeCollection(' My-Site  Prod '));
    $this->assertSame('a_b', WarpSearchBackend::normalizeCollection('a__b'));
    $this->assertSame('c_9lives', WarpSearchBackend::normalizeCollection('9lives'));
    $this->assertSame(64, strlen(WarpSearchBackend::normalizeCollection(str_repeat('a', 80))));
    $this->assertSame('site1_', WarpSearchBackend::normalizePrefix('Site1'));
  }

  /**
   * Without _delete_by_query, clearing deletes the index's documents by id.
   */
  public function testClearWithoutDeleteByQuery(): void {
    $this->backend()->applySchema('ws_editor');
    $this->index->indexItems();
    $this->fake->docs['other:1'] = ['ws_store_s' => 'other', 'ws_key_s' => '1'];
    $this->fake->deleteByQuery = FALSE;
    $server = Server::load('ws');
    $server->setBackendConfig(['max_hits' => 2] + $server->getBackendConfig())->save();

    $bulkBefore = count($this->fake->requestsTo('/_bulk'));
    Index::load('content')->clear();
    $this->assertSame(['other:1'], array_keys($this->fake->docs));
    // Three pages of at most two ids, then an empty page.
    $this->assertSame(3, count($this->fake->requestsTo('/_bulk')) - $bulkBefore);
  }

}
