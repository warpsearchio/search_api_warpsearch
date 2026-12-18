<?php

declare(strict_types=1);

namespace Drupal\search_api_warpsearch\Plugin\search_api\backend;

use Drupal\Component\Utility\Html;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Plugin\PluginFormInterface;
use Drupal\Core\Site\Settings;
use Drupal\Core\State\StateInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\search_api\Attribute\SearchApiBackend;
use Drupal\search_api\Backend\BackendPluginBase;
use Drupal\search_api\IndexInterface;
use Drupal\search_api\Plugin\PluginFormTrait;
use Drupal\search_api\Query\QueryInterface;
use Drupal\search_api\SearchApiException;
use Drupal\search_api_warpsearch\Client\WarpSearchClient;
use Drupal\search_api_warpsearch\Client\WarpSearchException;
use Drupal\search_api_warpsearch\Query\QueryBuilder;
use Drupal\search_api_warpsearch\Schema\DocumentBuilder;
use Drupal\search_api_warpsearch\Schema\FieldMapper;
use GuzzleHttp\ClientInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Indexes and searches content in a WarpSearch collection.
 *
 * The collection is created in the WarpSearch console; this backend never
 * creates or deletes it. Index fields are declared in the collection schema
 * (see FieldMapper); applying the schema needs an editor key, which the
 * "WarpSearch schema" tab of the server takes for one call without storing it.
 * Indexing and searching need a writer key only.
 */
#[SearchApiBackend(
  id: 'warpsearch',
  label: new TranslatableMarkup('WarpSearch'),
  description: new TranslatableMarkup('Index items in a WarpSearch collection and search them.'),
)]
class WarpSearchBackend extends BackendPluginBase implements PluginFormInterface {

  use PluginFormTrait;

  /**
   * Default API URL.
   */
  public const DEFAULT_ENDPOINT = 'https://api.warpsearch.io';

  /**
   * State key of verified schemas: server id => index id => hash.
   */
  public const SCHEMA_STATE = 'search_api_warpsearch.schema_ok';

  /**
   * The module version reported in the User-Agent.
   */
  public const VERSION = '1.0.0-alpha1';

  /**
   * The HTTP client.
   */
  protected ClientInterface $httpClient;

  /**
   * The state service.
   */
  protected StateInterface $state;

  /**
   * The Key module's repository, if that module is enabled.
   *
   * @var \Drupal\key\KeyRepositoryInterface|null
   */
  protected ?object $keyRepository = NULL;

  /**
   * Cached client.
   */
  protected ?WarpSearchClient $client = NULL;

  /**
   * Cached collection info, or the exception from fetching it.
   */
  protected array|WarpSearchException|null $collectionInfo = NULL;

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition) {
    /** @var static $plugin */
    $plugin = parent::create($container, $configuration, $plugin_id, $plugin_definition);
    $plugin->httpClient = $container->get('search_api_warpsearch.http_client');
    $plugin->state = $container->get('state');
    if ($container->has('key.repository')) {
      $plugin->keyRepository = $container->get('key.repository');
    }
    $plugin->setLogger($container->get('logger.channel.search_api_warpsearch'));
    return $plugin;
  }

  /**
   * {@inheritdoc}
   */
  public function defaultConfiguration() {
    return [
      'endpoint' => self::DEFAULT_ENDPOINT,
      'collection' => '',
      'api_key' => '',
      'key_id' => '',
      'prefix' => '',
      'analyzer' => 'standard',
      'timeout' => 30,
      'batch_size' => 100,
      'max_hits' => 50,
      'max_facets' => 5,
      'max_facet_values' => 100,
      'highlight' => TRUE,
      'fragment_words' => 24,
    ];
  }

  /**
   * {@inheritdoc}
   */
  public function setConfiguration(array $configuration) {
    parent::setConfiguration($configuration);
    $this->client = NULL;
    $this->collectionInfo = NULL;
  }

  /**
   * {@inheritdoc}
   */
  public function buildConfigurationForm(array $form, FormStateInterface $form_state) {
    $config = $this->configuration;

    $form['help'] = [
      '#type' => 'item',
      '#markup' => $this->t('Create the collection in the <a href=":console">WarpSearch console</a> (Collections &gt; New collection, leave the mapping empty) and an API key with the <em>writer</em> role. This module never creates or deletes collections. After saving, apply the schema from the server\'s <em>WarpSearch schema</em> tab.', [':console' => 'https://warpsearch.io/console/']),
    ];
    if ($config['collection'] !== '' && $this->hasKey()) {
      $form['status'] = [
        '#type' => 'item',
        '#title' => $this->t('Connection'),
        '#markup' => Html::escape($this->connectionStatus()['message']),
      ];
    }

    $form['collection'] = [
      '#type' => 'textfield',
      '#title' => $this->t('Collection'),
      '#description' => $this->t('Lowercase letters, digits, "_" and "-", starting with a letter, for example <em>mysite_prod</em>. Other text is normalized.'),
      '#default_value' => $config['collection'],
      '#required' => TRUE,
      '#maxlength' => 64,
    ];
    $form['api_key'] = [
      '#type' => 'password',
      '#title' => $this->t('API key'),
      '#description' => $config['api_key'] !== ''
        ? $this->t('A key is stored. Leave empty to keep it.')
        : $this->t("A key with the writer role (ws_live_...). It is stored in configuration: prefer the Key module, or set it in settings.php with <code>\$config['search_api.server.SERVER_ID']['backend_config']['api_key']</code>."),
      '#maxlength' => 512,
    ];
    if ($this->keyRepository) {
      $options = ['' => $this->t('- None: use the API key field -')];
      foreach ($this->keyRepository->getKeys() as $id => $key) {
        $options[$id] = $key->label();
      }
      $form['key_id'] = [
        '#type' => 'select',
        '#title' => $this->t('API key from the Key module'),
        '#options' => $options,
        '#default_value' => $config['key_id'],
      ];
    }

    $form['analyzer'] = [
      '#type' => 'select',
      '#title' => $this->t('Text analysis'),
      '#description' => $this->t('How full-text fields are split into words and normalized. Changing it for a collection that already has the fields is refused by WarpSearch: use a new collection and reindex.'),
      // Analyzer names are product names; they are not translated.
      '#options' => FieldMapper::ANALYZERS,
      '#default_value' => $config['analyzer'],
    ];

    $form['advanced'] = [
      '#type' => 'details',
      '#title' => $this->t('Advanced'),
    ];
    $form['advanced']['endpoint'] = [
      '#type' => 'url',
      '#title' => $this->t('API URL'),
      '#default_value' => $config['endpoint'],
      '#required' => TRUE,
    ];
    $form['advanced']['prefix'] = [
      '#type' => 'textfield',
      '#title' => $this->t('Prefix'),
      '#description' => $this->t('Prepended to field names and to the index scope of every document. Set one when several sites share a collection, for example <em>site1_</em>.'),
      '#default_value' => $config['prefix'],
      '#maxlength' => 32,
    ];
    $numbers = [
      'timeout' => [$this->t('Request timeout (seconds)'), 1, 120, NULL],
      'batch_size' => [
        $this->t('Documents per write request'), 1, 1000,
        $this->t('At most the plan limit (free plan: 100).'),
      ],
      'max_hits' => [
        $this->t('Results per search'), 1, 1000,
        $this->t('Pages are clamped to this (free plan: 50).'),
      ],
      'max_facets' => [
        $this->t('Facets per search'), 0, 100,
        $this->t('Facets beyond this are left out with a warning (free plan: 5; 0 for no limit).'),
      ],
      'max_facet_values' => [$this->t('Values per facet'), 1, 10000, NULL],
      'fragment_words' => [$this->t('Excerpt length (words)'), 10, 50, NULL],
    ];
    foreach ($numbers as $name => [$title, $min, $max, $description]) {
      $form['advanced'][$name] = [
        '#type' => 'number',
        '#title' => $title,
        '#min' => $min,
        '#max' => $max,
        '#default_value' => $config[$name],
        '#required' => TRUE,
        '#description' => $description,
      ];
    }
    $form['advanced']['highlight'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Highlighted excerpts'),
      '#description' => $this->t('Ask WarpSearch for highlighted fragments of the searched fields and show them as the result excerpt.'),
      '#default_value' => $config['highlight'],
    ];
    return $form;
  }

  /**
   * {@inheritdoc}
   */
  public function validateConfigurationForm(array &$form, FormStateInterface $form_state) {
    $values = $form_state->getValues();
    $collection = static::normalizeCollection((string) ($values['collection'] ?? ''));
    if ($collection === '') {
      $form_state->setErrorByName('collection', $this->t('Enter a collection name.'));
    }
    $form_state->setValue('collection', $collection);

    $endpoint = (string) ($values['advanced']['endpoint'] ?? $values['endpoint'] ?? '');
    $scheme = strtolower((string) parse_url($endpoint, PHP_URL_SCHEME));
    if ($scheme !== 'https' && !($scheme === 'http' && static::allowHttp())) {
      $form_state->setErrorByName('advanced][endpoint', $this->t('The API URL must use HTTPS.'));
    }
    if (parse_url($endpoint, PHP_URL_USER) !== NULL) {
      $form_state->setErrorByName('advanced][endpoint', $this->t('The API URL must not contain credentials.'));
    }
  }

  /**
   * {@inheritdoc}
   */
  public function submitConfigurationForm(array &$form, FormStateInterface $form_state) {
    $values = $form_state->getValues();
    $advanced = $values['advanced'] ?? [];
    $apiKey = trim((string) ($values['api_key'] ?? ''));
    $configuration = [
      'collection' => (string) $values['collection'],
      'api_key' => $apiKey !== '' ? $apiKey : $this->configuration['api_key'],
      'key_id' => (string) ($values['key_id'] ?? ''),
      'analyzer' => isset(FieldMapper::ANALYZERS[$values['analyzer'] ?? '']) ? $values['analyzer'] : 'standard',
      'endpoint' => rtrim((string) ($advanced['endpoint'] ?? self::DEFAULT_ENDPOINT), '/'),
      'prefix' => static::normalizePrefix((string) ($advanced['prefix'] ?? '')),
      'highlight' => !empty($advanced['highlight']),
    ];
    foreach (['timeout', 'batch_size', 'max_hits', 'max_facets', 'max_facet_values', 'fragment_words'] as $name) {
      $configuration[$name] = (int) ($advanced[$name] ?? $this->configuration[$name]);
    }
    $this->setConfiguration($configuration + $this->configuration);
  }

  /**
   * {@inheritdoc}
   *
   * Reindexes when a setting that changes where or how documents are stored
   * changed: the collection, API URL, prefix or analyzer.
   */
  public function postUpdate() {
    // EntityInterface::getOriginal() exists since Drupal 11.2.
    $original = method_exists($this->server, 'getOriginal') ? $this->server->getOriginal() : ($this->server->original ?? NULL);
    if (!$original) {
      return TRUE;
    }
    $before = $original->getBackendConfig() + $this->defaultConfiguration();
    foreach (['collection', 'endpoint', 'prefix', 'analyzer'] as $name) {
      if ((string) $before[$name] !== (string) $this->configuration[$name]) {
        $this->state->delete(self::SCHEMA_STATE);
        if ($this->server->getIndexes()) {
          $this->getMessenger()->addWarning($this->t('The WarpSearch storage settings changed: all indexes on this server will be reindexed. Apply the schema on the WarpSearch schema tab first if fields are missing. Documents written with the old settings are not deleted.'));
        }
        return TRUE;
      }
    }
    return FALSE;
  }

  /**
   * Normalizes a collection name.
   *
   * WarpSearch names: a lowercase letter, then lowercase letters, digits, "_"
   * and "-", at most 64 characters, without "__".
   */
  public static function normalizeCollection(string $name): string {
    $name = (string) preg_replace('/[^a-z0-9_-]+/', '_', strtolower(trim($name)));
    $name = trim((string) preg_replace('/_{2,}/', '_', $name), '_-');
    if ($name !== '' && !ctype_alpha($name[0])) {
      $name = 'c_' . $name;
    }
    return rtrim(substr($name, 0, 64), '_-');
  }

  /**
   * Normalizes the prefix: lowercase letters, digits, ending with "_".
   */
  public static function normalizePrefix(string $prefix): string {
    $prefix = trim((string) preg_replace('/[^a-z0-9]+/', '_', strtolower(trim($prefix))), '_');
    if ($prefix === '') {
      return '';
    }
    if (!ctype_alpha($prefix[0])) {
      $prefix = 'p' . $prefix;
    }
    return $prefix . '_';
  }

  /**
   * Whether plain HTTP API URLs are allowed (settings.php, development only).
   */
  public static function allowHttp(): bool {
    return (bool) Settings::get('search_api_warpsearch_allow_http', FALSE);
  }

  /**
   * {@inheritdoc}
   */
  public function viewSettings() {
    $info = [];
    $info[] = ['label' => $this->t('API URL'), 'info' => $this->configuration['endpoint']];
    $info[] = ['label' => $this->t('Collection'), 'info' => $this->configuration['collection']];
    $status = $this->connectionStatus();
    $info[] = [
      'label' => $this->t('Connection'),
      'info' => $status['message'],
      'status' => $status['ok'] ? 'ok' : 'error',
    ];
    $info[] = [
      'label' => $this->t('Text analysis'),
      'info' => FieldMapper::ANALYZERS[$this->configuration['analyzer']] ?? $this->configuration['analyzer'],
    ];
    if ($status['ok'] && $this->server) {
      foreach ($this->server->getIndexes() as $index) {
        $schema = $this->schemaStatus($index);
        $info[] = [
          'label' => $this->t('Schema of index %index', ['%index' => $index->label()]),
          'info' => $schema['message'],
          'status' => $schema['ok'] ? 'ok' : 'warning',
        ];
      }
    }
    return $info;
  }

  /**
   * Checks the key and collection.
   *
   * @return array{ok: bool, message: string, info: ?array}
   *   Whether the key can write to the collection, a message for the admin
   *   and the collection info.
   */
  public function connectionStatus(): array {
    if (!$this->hasKey()) {
      return ['ok' => FALSE, 'message' => (string) $this->t('No API key is configured.'), 'info' => NULL];
    }
    try {
      $info = $this->collectionInfo();
    }
    catch (WarpSearchException $e) {
      $message = match ($e->getStatus()) {
        401 => $this->t('The API key was refused (401). Check the key.'),
        403 => $this->t('The API key may not use this collection (403).'),
        404 => $this->t('Collection "@c" not found, or the key has no role on it. Create it in the WarpSearch console and use a key with the writer role.', ['@c' => $this->configuration['collection']]),
        default => $this->t('WarpSearch is not reachable: @message', ['@message' => $e->getMessage()]),
      };
      return ['ok' => FALSE, 'message' => (string) $message, 'info' => NULL];
    }
    $permissions = is_array($info['permissions'] ?? NULL) ? $info['permissions'] : [];
    if (!in_array('write', $permissions, TRUE)) {
      return [
        'ok' => FALSE,
        'message' => (string) $this->t('The key cannot write to collection "@c" (permissions: @p). Give it the writer role.', [
          '@c' => $this->configuration['collection'],
          '@p' => implode(', ', $permissions) ?: '-',
        ]),
        'info' => $info,
      ];
    }
    return [
      'ok' => TRUE,
      'message' => (string) $this->t('Connected to collection "@c": @count documents; permissions: @p.', [
        '@c' => $this->configuration['collection'],
        '@count' => (int) ($info['doc_count'] ?? 0),
        '@p' => implode(', ', $permissions),
      ]),
      'info' => $info,
    ];
  }

  /**
   * {@inheritdoc}
   */
  public function isAvailable() {
    if (!$this->hasKey() || $this->configuration['collection'] === '') {
      return FALSE;
    }
    try {
      $this->collectionInfo();
      return TRUE;
    }
    catch (WarpSearchException) {
      return FALSE;
    }
  }

  /**
   * {@inheritdoc}
   */
  public function getSupportedFeatures() {
    return ['search_api_facets', 'search_api_facets_operator_or'];
  }

  /**
   * {@inheritdoc}
   */
  public function supportsDataType($type) {
    return FALSE;
  }

  /**
   * {@inheritdoc}
   */
  public function getDiscouragedProcessors() {
    // WarpSearch analyzes full text itself.
    return ['snowball_stemmer', 'stemmer', 'stopwords', 'tokenizer', 'transliteration'];
  }

  /**
   * {@inheritdoc}
   */
  public function addIndex(IndexInterface $index) {
    $this->trySchema($index);
  }

  /**
   * {@inheritdoc}
   */
  public function updateIndex(IndexInterface $index) {
    // EntityInterface::getOriginal() exists since Drupal 11.2.
    // @phpstan-ignore function.alreadyNarrowedType
    $original = method_exists($index, 'getOriginal') ? $index->getOriginal() : ($index->original ?? NULL);
    if ($original instanceof IndexInterface) {
      $mapper = $this->mapper();
      $before = $mapper->fieldMap($original);
      $after = $mapper->fieldMap($index);
      if ($before != $after) {
        // Documents are written whole, so new or changed fields need every
        // item written again.
        $index->reindex();
      }
    }
    $this->trySchema($index);
  }

  /**
   * {@inheritdoc}
   */
  public function removeIndex($index) {
    $indexId = is_object($index) ? (string) $index->id() : (string) $index;
    if (is_object($index) && $index->isReadOnly()) {
      return;
    }
    try {
      $store = $this->mapper()->storeId($indexId);
      $this->getClient()->deleteWhere(['bool' => ['filter' => [['term' => [FieldMapper::STORE_FIELD => $store]]]]], $this->deletePageSize());
    }
    catch (WarpSearchException $e) {
      $this->logException($e, '%type while removing the documents of index @index from WarpSearch: @message', ['@index' => $indexId]);
    }
    $this->forgetSchema($indexId);
  }

  /**
   * {@inheritdoc}
   */
  public function indexItems(IndexInterface $index, array $items) {
    if (!$items) {
      return [];
    }
    $this->ensureSchema($index);
    $mapper = $this->mapper();
    $builder = new DocumentBuilder($mapper);
    $fieldMap = $mapper->fieldMap($index);
    $docs = [];
    $itemIds = [];
    foreach ($items as $itemId => $item) {
      $docId = $mapper->documentId($index, (string) $itemId);
      $docs[$docId] = $builder->build($index, $item, $fieldMap);
      $itemIds[$docId] = (string) $itemId;
    }
    $failures = $this->getClient()->bulk($docs, [], TRUE);
    $logged = 0;
    foreach ($failures as $docId => $reason) {
      if ($logged++ < 10) {
        $this->getLogger()->warning('WarpSearch rejected item @item of index @index: @reason', [
          '@item' => $itemIds[$docId] ?? $docId,
          '@index' => $index->id(),
          '@reason' => $reason,
        ]);
      }
      unset($itemIds[$docId]);
    }
    if (count($failures) > 10) {
      $this->getLogger()->warning('WarpSearch rejected @count more items of index @index.', [
        '@count' => count($failures) - 10,
        '@index' => $index->id(),
      ]);
    }
    return array_values($itemIds);
  }

  /**
   * {@inheritdoc}
   */
  public function deleteItems(IndexInterface $index, array $item_ids) {
    if (!$item_ids || $index->isReadOnly()) {
      return;
    }
    $mapper = $this->mapper();
    $ids = array_map(fn($id) => $mapper->documentId($index, (string) $id), array_values($item_ids));
    $this->getClient()->bulk([], $ids, TRUE);
  }

  /**
   * {@inheritdoc}
   */
  public function deleteAllIndexItems(IndexInterface $index, $datasource_id = NULL) {
    if ($index->isReadOnly()) {
      return;
    }
    $filter = [['term' => [FieldMapper::STORE_FIELD => $this->mapper()->storeId($index)]]];
    if ($datasource_id !== NULL) {
      $filter[] = ['term' => [FieldMapper::TYPE_FIELD => (string) $datasource_id]];
    }
    $this->getClient()->deleteWhere(['bool' => ['filter' => $filter]], $this->deletePageSize());
  }

  /**
   * Ids fetched per search when deleting by id: the results-per-search limit.
   */
  protected function deletePageSize(): int {
    return max(1, (int) ($this->configuration['max_hits'] ?? 50));
  }

  /**
   * {@inheritdoc}
   */
  public function search(QueryInterface $query) {
    $results = $query->getResults();
    $builder = new QueryBuilder($this->mapper(), $this->configuration);
    $built = $builder->build($query);
    try {
      $response = $this->getClient()->forSearching()->search($built['body']);
    }
    catch (WarpSearchException $e) {
      // Visitors get an empty result, not an error page.
      $this->logException($e, '%type while searching index @index on WarpSearch: @message', ['@index' => $query->getIndex()->id()]);
      $results->setResultCount(0);
      $results->addWarning((string) $this->t('Search is temporarily unavailable.'));
      return;
    }
    $builder->parse($results, $response, $built, $this->getFieldsHelper());
  }

  /**
   * The schema document of an index.
   */
  public function buildSchema(IndexInterface $index): array {
    return $this->mapper()->buildSchema($index);
  }

  /**
   * Compares an index's schema with the collection's.
   *
   * @return array{ok: bool, message: string, missing: string[], incompatible: array<string, string>}
   *   The comparison.
   */
  public function schemaStatus(IndexInterface $index): array {
    try {
      $live = $this->getClient()->getSchema();
    }
    catch (WarpSearchException $e) {
      return ['ok' => FALSE, 'message' => $e->getMessage(), 'missing' => [], 'incompatible' => []];
    }
    $diff = FieldMapper::compare($this->buildSchema($index), $live);
    if ($diff['incompatible']) {
      $message = $this->t('Incompatible fields (use a new collection and reindex): @list', ['@list' => static::listReasons($diff['incompatible'])]);
    }
    elseif ($diff['missing']) {
      $message = $this->t('@count fields missing: apply the schema.', ['@count' => count($diff['missing'])]);
    }
    else {
      $message = $this->t('Up to date.');
    }
    return ['ok' => !$diff['missing'] && !$diff['incompatible'], 'message' => (string) $message] + $diff;
  }

  /**
   * Applies the schemas of the server's indexes to the collection.
   *
   * @param string|null $key
   *   An editor key used for this call only; NULL uses the configured key.
   * @param \Drupal\search_api\IndexInterface[]|null $indexes
   *   The indexes; NULL for all indexes of the server.
   *
   * @return int
   *   The number of fields set.
   *
   * @throws \Drupal\search_api\SearchApiException
   */
  public function applySchema(?string $key = NULL, ?array $indexes = NULL): int {
    $indexes ??= $this->server ? $this->server->getIndexes() : [];
    $client = $this->getClient();
    $live = $client->getSchema();
    $fields = [];
    $incompatible = [];
    foreach ($indexes as $index) {
      $wanted = $this->buildSchema($index);
      $diff = FieldMapper::compare($wanted, $live);
      $incompatible += $diff['incompatible'];
      foreach ($diff['missing'] as $name) {
        $fields[$name] = $wanted['fields'][$name];
      }
    }
    if ($incompatible) {
      throw new SearchApiException(sprintf('The collection has incompatible fields; use a new collection and reindex: %s', static::listReasons($incompatible)));
    }
    if ($fields) {
      $client->putSchema(['fields' => $fields], $key);
    }
    foreach ($indexes as $index) {
      $this->rememberSchema($index);
    }
    return count($fields);
  }

  /**
   * Makes sure the collection has the index's fields before writing.
   *
   * Tries to add missing fields with the configured key (which works when it
   * is an editor key).
   *
   * @throws \Drupal\search_api\SearchApiException
   *   When fields are missing or incompatible.
   */
  public function ensureSchema(IndexInterface $index): void {
    if ($this->schemaRemembered($index)) {
      return;
    }
    try {
      $this->applySchema(NULL, [$index]);
    }
    catch (WarpSearchException $e) {
      if (in_array($e->getStatus(), [401, 403], TRUE)) {
        throw new SearchApiException(sprintf('The WarpSearch collection "%s" lacks fields of index "%s", and the configured key may not change its schema. Apply the schema on the server\'s "WarpSearch schema" tab with an editor key, or with drush search-api-warpsearch:apply-schema.', $this->configuration['collection'], $index->id()), 0, $e);
      }
      throw $e;
    }
  }

  /**
   * Tries to apply the schema after an index change; reports, never throws.
   */
  protected function trySchema(IndexInterface $index): void {
    if (!$this->hasKey() || $this->configuration['collection'] === '') {
      return;
    }
    try {
      $this->forgetSchema((string) $index->id());
      $this->ensureSchema($index);
    }
    catch (SearchApiException $e) {
      $this->getMessenger()->addWarning($e->getMessage());
    }
  }

  /**
   * Whether the index's current schema was verified on the collection.
   */
  protected function schemaRemembered(IndexInterface $index): bool {
    $state = $this->state->get(self::SCHEMA_STATE, []);
    return ($state[$this->serverId()][$index->id()] ?? NULL) === $this->schemaHash($index);
  }

  /**
   * Records that the index's current schema is on the collection.
   */
  protected function rememberSchema(IndexInterface $index): void {
    $state = $this->state->get(self::SCHEMA_STATE, []);
    $state[$this->serverId()][$index->id()] = $this->schemaHash($index);
    $this->state->set(self::SCHEMA_STATE, $state);
  }

  /**
   * Forgets the verified schema of an index.
   */
  protected function forgetSchema(string $indexId): void {
    $state = $this->state->get(self::SCHEMA_STATE, []);
    unset($state[$this->serverId()][$indexId]);
    $this->state->set(self::SCHEMA_STATE, $state);
  }

  /**
   * Hash of what the schema check depends on.
   */
  protected function schemaHash(IndexInterface $index): string {
    return hash('sha256', json_encode([
      $this->configuration['endpoint'],
      $this->configuration['collection'],
      $this->buildSchema($index),
    ]));
  }

  /**
   * The server id, for state keys.
   */
  protected function serverId(): string {
    return $this->server ? (string) $this->server->id() : '';
  }

  /**
   * Formats "name (reason), ..." for messages.
   */
  protected static function listReasons(array $reasons): string {
    $parts = [];
    foreach ($reasons as $name => $reason) {
      $parts[] = "$name ($reason)";
    }
    return implode(', ', $parts);
  }

  /**
   * The field mapper for this server's settings.
   */
  public function mapper(): FieldMapper {
    return new FieldMapper((string) $this->configuration['prefix'], (string) $this->configuration['analyzer']);
  }

  /**
   * The collection info, cached for this request.
   *
   * @throws \Drupal\search_api_warpsearch\Client\WarpSearchException
   */
  protected function collectionInfo(): array {
    if ($this->collectionInfo === NULL) {
      try {
        $this->collectionInfo = $this->getClient()->collectionInfo();
      }
      catch (WarpSearchException $e) {
        $this->collectionInfo = $e;
      }
    }
    if ($this->collectionInfo instanceof WarpSearchException) {
      throw $this->collectionInfo;
    }
    return $this->collectionInfo;
  }

  /**
   * Whether an API key is configured.
   */
  protected function hasKey(): bool {
    return $this->apiKey() !== '';
  }

  /**
   * The API key, from the Key module or the configuration.
   */
  protected function apiKey(): string {
    $keyId = (string) ($this->configuration['key_id'] ?? '');
    if ($keyId !== '' && $this->keyRepository) {
      $key = $this->keyRepository->getKey($keyId);
      if ($key) {
        return trim((string) $key->getKeyValue());
      }
    }
    return trim((string) ($this->configuration['api_key'] ?? ''));
  }

  /**
   * The WarpSearch client for this server.
   */
  public function getClient(): WarpSearchClient {
    if (!$this->client) {
      $this->client = new WarpSearchClient(
        $this->httpClient,
        (string) $this->configuration['endpoint'],
        $this->apiKey(),
        (string) $this->configuration['collection'],
        max(1, (int) $this->configuration['timeout']),
        4,
        10,
        max(1, (int) $this->configuration['batch_size']),
        static::allowHttp(),
        'WarpSearch.Drupal/' . self::VERSION,
      );
    }
    return $this->client;
  }

  /**
   * {@inheritdoc}
   */
  public function __sleep(): array {
    // Never serialize the client or cached answers.
    $this->client = NULL;
    $this->collectionInfo = NULL;
    return parent::__sleep();
  }

}
