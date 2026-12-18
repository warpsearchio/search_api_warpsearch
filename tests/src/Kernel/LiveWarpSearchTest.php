<?php

declare(strict_types=1);

namespace Drupal\Tests\search_api_warpsearch\Kernel;

use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\search_api\Functional\ExampleContentTrait;
use Drupal\search_api\Entity\Index;
use Drupal\search_api\Entity\Server;
use Drupal\search_api\IndexInterface;
use Drupal\search_api\Query\QueryInterface;
use Drupal\search_api_warpsearch\Plugin\search_api\backend\WarpSearchBackend;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Indexes and searches against a real WarpSearch collection.
 *
 * Skipped unless these environment variables are set:
 * - WARPSEARCH_TEST_KEY: a key with the writer role on the collection.
 * - WARPSEARCH_TEST_COLLECTION: an existing collection used only for tests.
 * - WARPSEARCH_TEST_EDITOR_KEY (optional): a key with the editor role, to add
 *   the test fields to the schema; defaults to WARPSEARCH_TEST_KEY.
 * - WARPSEARCH_TEST_ENDPOINT (optional): the API URL; plain HTTP is allowed
 *   here for a local stack.
 *
 * Every run uses its own field and scope prefix and deletes its documents at
 * the end; the fields it added stay in the collection schema.
 */
#[CoversClass(WarpSearchBackend::class)]
#[Group('search_api_warpsearch')]
#[RunTestsInSeparateProcesses]
class LiveWarpSearchTest extends KernelTestBase {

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
   * The index.
   */
  protected IndexInterface $index;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    if (!getenv('WARPSEARCH_TEST_KEY') || !getenv('WARPSEARCH_TEST_COLLECTION')) {
      $this->markTestSkipped('Set WARPSEARCH_TEST_KEY and WARPSEARCH_TEST_COLLECTION to run against WarpSearch.');
    }
    parent::setUp();
    $this->setSetting('search_api_warpsearch_allow_http', TRUE);
    $this->installSchema('search_api', ['search_api_item']);
    $this->installSchema('user', ['users_data']);
    $this->installEntitySchema('entity_test_mulrev_changed');
    $this->installEntitySchema('search_api_task');
    $this->installConfig(['search_api_test_example_content', 'search_api']);
    $this->setUpExampleStructure();
    $this->insertExampleContent();

    Server::create([
      'id' => 'live',
      'name' => 'WarpSearch live test',
      'backend' => 'warpsearch',
      'backend_config' => [
        'endpoint' => getenv('WARPSEARCH_TEST_ENDPOINT') ?: WarpSearchBackend::DEFAULT_ENDPOINT,
        'collection' => getenv('WARPSEARCH_TEST_COLLECTION'),
        'api_key' => getenv('WARPSEARCH_TEST_KEY'),
        'prefix' => 't' . bin2hex(random_bytes(4)) . '_',
      ],
    ])->save();

    $datasource = 'entity:entity_test_mulrev_changed';
    $field = fn(string $type, string $path, float $boost = 1.0) => [
      'label' => $path,
      'type' => $type,
      'datasource_id' => $datasource,
      'property_path' => $path,
      'boost' => $boost,
    ];
    $this->index = Index::create([
      'id' => 'live_index',
      'name' => 'Live index',
      'server' => 'live',
      'datasource_settings' => [$datasource => []],
      'tracker_settings' => ['default' => []],
      'field_settings' => [
        'id' => $field('integer', 'id'),
        'name' => $field('text', 'name', 5.0),
        'body' => $field('text', 'body'),
        'type' => $field('string', 'type'),
        'keywords' => $field('string', 'keywords'),
        'category' => $field('string', 'category'),
        'width' => $field('decimal', 'width'),
        'created' => $field('date', 'created'),
      ],
      'options' => ['index_directly' => FALSE, 'cron_limit' => 50],
    ]);
    $this->index->save();
  }

  /**
   * {@inheritdoc}
   */
  protected function tearDown(): void {
    if (isset($this->index)) {
      try {
        $this->index->clear();
      }
      catch (\Throwable) {
        // Best effort.
      }
    }
    parent::tearDown();
  }

  /**
   * Schema, indexing, search, facets, highlighting, sorting and deletion.
   */
  public function testLive(): void {
    $backend = Server::load('live')->getBackend();
    $this->assertInstanceOf(WarpSearchBackend::class, $backend);
    $status = $backend->connectionStatus();
    $this->assertTrue($status['ok'], $status['message']);

    $editor = getenv('WARPSEARCH_TEST_EDITOR_KEY') ?: getenv('WARPSEARCH_TEST_KEY');
    $backend->applySchema($editor);
    $schema = $backend->schemaStatus($this->index);
    $this->assertTrue($schema['ok'], $schema['message']);

    $this->assertSame(5, $this->index->indexItems());
    $ids = fn(QueryInterface $query) => array_map(
      fn($id) => (int) preg_replace('#^.*/(\d+):.*$#', '$1', $id),
      array_keys($query->execute()->getResultItems()),
    );

    // All words, across fields: "foo" in the name or body, and "bar".
    $query = $this->index->query()->keys('foo bar');
    $found = $ids($query);
    sort($found);
    $this->assertSame([1, 2, 5], $found);

    // Conditions and sorts.
    $query = $this->index->query()->addCondition('type', 'article')->sort('width', QueryInterface::SORT_DESC);
    $this->assertSame([5, 4], $ids($query));
    $query = $this->index->query()->addCondition('width', [1.5, 3], 'BETWEEN');
    $this->assertSame([5], $ids($query));
    $query = $this->index->query()->addCondition('category', NULL)->sort('name');
    $this->assertSame([3], $ids($query));
    $query = $this->index->query()->addCondition('id', [2, 3], 'NOT IN')->sort('name', QueryInterface::SORT_ASC);
    $this->assertSame([5, 1, 4], $ids($query));

    // Facets: the OR facet keeps its other values when filtered.
    $query = $this->index->query();
    $query->setOption('search_api_facets', [
      'category' => ['field' => 'category', 'limit' => 10, 'operator' => 'or', 'min_count' => 1, 'missing' => TRUE],
    ]);
    $group = $query->createConditionGroup('OR', ['facet:category']);
    $group->addCondition('category', 'article_category');
    $query->addConditionGroup($group);
    $results = $query->execute();
    $this->assertSame(2, $results->getResultCount());
    $facets = $results->getExtraData('search_api_facets')['category'];
    $this->assertContains(['filter' => '"item_category"', 'count' => 2], $facets);
    $this->assertContains(['filter' => '"article_category"', 'count' => 2], $facets);
    $this->assertContains(['filter' => '!', 'count' => 1], $facets);

    // Highlighted excerpt.
    $results = $this->index->query()->keys('foobar')->execute();
    $items = $results->getResultItems();
    $this->assertCount(1, $items);
    $this->assertStringContainsString('<strong>foobar</strong>', (string) reset($items)->getExcerpt());

    // Deleting an entity removes it from results.
    $this->removeTestEntity(2);
    $found = $ids($this->index->query()->keys('foo bar'));
    sort($found);
    $this->assertSame([1, 5], $found);

    // Clearing the index removes its documents.
    $this->index->clear();
    $this->assertSame(0, $this->index->query()->execute()->getResultCount());
  }

}
