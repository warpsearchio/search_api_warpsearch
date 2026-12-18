<?php

declare(strict_types=1);

namespace Drupal\search_api_warpsearch\Schema;

use Drupal\search_api\IndexInterface;

/**
 * Maps Search API indexes and fields to WarpSearch names and a schema.
 *
 * Every index field becomes a declared field of the collection, named
 * "{prefix}{index id}_{field id}" (for example "content_title"), so several
 * indexes, or other content, can share one collection. Text fields get a
 * single-valued "_sort" companion so they can be sorted on. Documents also
 * carry the connector system fields of the WarpSearch connector contract
 * (ws_source_s, ws_store_s, ws_type_s, ws_key_s, ws_culture_s); those are
 * typed by their suffix and are not declared.
 */
class FieldMapper {

  /**
   * Value of ws_source_s for every document this module writes.
   */
  public const SOURCE = 'drupal';

  /**
   * Culture of language-neutral items (connector contract convention).
   */
  public const INVARIANT = 'inv';

  /**
   * System field names.
   */
  public const SOURCE_FIELD = 'ws_source_s';
  public const STORE_FIELD = 'ws_store_s';
  public const TYPE_FIELD = 'ws_type_s';
  public const KEY_FIELD = 'ws_key_s';
  public const CULTURE_FIELD = 'ws_culture_s';

  /**
   * The system fields of every document.
   */
  public const SYSTEM_FIELDS = [
    self::SOURCE_FIELD,
    self::STORE_FIELD,
    self::TYPE_FIELD,
    self::KEY_FIELD,
    self::CULTURE_FIELD,
  ];

  /**
   * Suffix of the sort companion of a text field.
   */
  public const SORT_SUFFIX = '_sort';

  /**
   * Longest field name sent to WarpSearch.
   */
  protected const MAX_NAME = 120;

  /**
   * Analyzers offered for text fields (registered WarpSearch presets).
   */
  public const ANALYZERS = [
    'standard' => 'Standard (any language, no stemming)',
    'multilingual' => 'Multilingual',
    'english' => 'English (stemming)',
    'snowball_french' => 'French',
    'snowball_german' => 'German',
    'snowball_spanish' => 'Spanish',
    'snowball_italian' => 'Italian',
    'snowball_portuguese' => 'Portuguese',
    'snowball_dutch' => 'Dutch',
    'snowball_swedish' => 'Swedish',
    'snowball_danish' => 'Danish',
    'snowball_norwegian' => 'Norwegian',
    'snowball_finnish' => 'Finnish',
    'snowball_russian' => 'Russian',
    'arabic' => 'Arabic',
    'hebrew' => 'Hebrew',
    'cjk' => 'Chinese, Japanese, Korean (bigrams)',
    'kuromoji' => 'Japanese (Kuromoji)',
    'nori' => 'Korean (Nori)',
    'jieba' => 'Chinese (Jieba)',
    'thai' => 'Thai',
    'turkish' => 'Turkish',
    'persian' => 'Persian',
    'hindi' => 'Hindi',
  ];

  public function __construct(
    protected string $prefix = '',
    protected string $analyzer = 'standard',
  ) {}

  /**
   * The value of ws_store_s for an index: prefix plus index id.
   */
  public function storeId(IndexInterface|string $index): string {
    $id = is_string($index) ? $index : (string) $index->id();
    return $this->prefix . $id;
  }

  /**
   * The document id of an item: "{store}:{item id}".
   */
  public function documentId(IndexInterface|string $index, string $itemId): string {
    return $this->storeId($index) . ':' . $itemId;
  }

  /**
   * The WarpSearch field name of an index field.
   */
  public function fieldName(IndexInterface|string $index, string $fieldId): string {
    $id = is_string($index) ? $index : (string) $index->id();
    return static::sanitize($this->prefix . $id . '_' . $fieldId);
  }

  /**
   * The sort companion of a text field.
   */
  public function sortName(string $fieldName): string {
    return $fieldName . self::SORT_SUFFIX;
  }

  /**
   * Makes a valid WarpSearch field name.
   *
   * ASCII letters, digits and single underscores, starting with a letter.
   * Over-long names keep a hash of the full name, so they stay unique.
   */
  public static function sanitize(string $name): string {
    $clean = trim((string) preg_replace('/[^A-Za-z0-9]+/', '_', $name), '_');
    if ($clean === '' || !ctype_alpha($clean[0])) {
      $clean = 'f_' . $clean;
    }
    if (strlen($clean) > self::MAX_NAME) {
      $clean = rtrim(substr($clean, 0, self::MAX_NAME - 13), '_') . '_' . substr(hash('sha256', $name), 0, 12);
    }
    return $clean;
  }

  /**
   * Whether a Search API data type is full text.
   */
  public static function isText(string $type): bool {
    return $type === 'text';
  }

  /**
   * The WarpSearch type of a Search API data type.
   */
  public static function engineType(string $type): string {
    return match ($type) {
      'text' => 'text',
      'integer' => 'int',
      'decimal' => 'double',
      'date' => 'date',
      'boolean' => 'boolean',
      default => 'string',
    };
  }

  /**
   * The schema definition of a field of a Search API data type.
   *
   * Fields are multi-valued, as Search API fields can hold several values;
   * strings are sets (sorted, deduplicated), the others arrays.
   */
  public function definition(string $type): array {
    $engineType = static::engineType($type);
    $def = ['type' => $engineType, 'multi' => $engineType === 'string' ? 'set' : 'array'];
    if ($engineType === 'text') {
      $def['analyzer'] = $this->analyzer;
    }
    return $def;
  }

  /**
   * Field id => [name, type, sort name or NULL] for every field of an index.
   *
   * @return array<string, array{name: string, type: string, sort: ?string}>
   *   The field map.
   */
  public function fieldMap(IndexInterface $index): array {
    $map = [];
    foreach ($index->getFields() as $fieldId => $field) {
      $type = (string) $field->getType();
      $name = $this->fieldName($index, (string) $fieldId);
      $map[$fieldId] = [
        'name' => $name,
        'type' => $type,
        'sort' => static::isText($type) ? $this->sortName($name) : NULL,
      ];
    }
    return $map;
  }

  /**
   * The schema document for an index: ['fields' => [name => definition]].
   */
  public function buildSchema(IndexInterface $index): array {
    // The system fields are declared too, so that indexing does not depend
    // on the collection's "_s" dynamic template.
    $fields = array_fill_keys(self::SYSTEM_FIELDS, ['type' => 'string', 'multi' => FALSE]);
    foreach ($this->fieldMap($index) as $info) {
      $fields[$info['name']] = $this->definition($info['type']);
      if ($info['sort']) {
        $fields[$info['sort']] = ['type' => 'string', 'multi' => FALSE];
      }
    }
    ksort($fields);
    return ['fields' => $fields];
  }

  /**
   * Compares wanted field definitions with the collection's live schema.
   *
   * Only the properties WarpSearch refuses to change are compared: type,
   * multi-valued or not, and the analyzer of text fields.
   *
   * @param array $wanted
   *   A schema document from buildSchema().
   * @param array $live
   *   The answer of GET /v1/collections/{c}/schema.
   *
   * @return array{missing: string[], incompatible: array<string, string>}
   *   Missing field names, and incompatible field name => reason.
   */
  public static function compare(array $wanted, array $live): array {
    $liveFields = is_array($live['fields'] ?? NULL) ? $live['fields'] : [];
    $missing = [];
    $incompatible = [];
    foreach ($wanted['fields'] ?? [] as $name => $def) {
      if (!array_key_exists($name, $liveFields)) {
        $missing[] = (string) $name;
        continue;
      }
      $have = static::normalize($liveFields[$name]);
      $want = static::normalize($def);
      if ($have['type'] !== $want['type']) {
        $incompatible[$name] = sprintf('type is %s, needs %s', $have['type'], $want['type']);
      }
      elseif ($have['multi'] !== NULL && $have['multi'] !== $want['multi']) {
        $incompatible[$name] = $have['multi'] ? 'multi-valued, needs single-valued' : 'single-valued, needs multi-valued';
      }
      elseif ($want['type'] === 'text' && $have['analyzer'] !== NULL && $have['analyzer'] !== $want['analyzer']) {
        $incompatible[$name] = sprintf('analyzer is %s, needs %s', $have['analyzer'], $want['analyzer']);
      }
    }
    return ['missing' => $missing, 'incompatible' => $incompatible];
  }

  /**
   * Normalizes a field definition: a type name or an object.
   *
   * @return array{type: string, multi: ?bool, analyzer: ?string}
   *   The comparable properties.
   */
  protected static function normalize(mixed $def): array {
    if (is_string($def)) {
      return ['type' => $def, 'multi' => NULL, 'analyzer' => NULL];
    }
    $def = is_array($def) ? $def : [];
    $multi = $def['multi'] ?? NULL;
    if (is_string($multi)) {
      $multi = match ($multi) {
        'single' => FALSE,
        'set', 'array' => TRUE,
        // "default" lets the engine decide; nothing to compare.
        default => NULL,
      };
    }
    $analyzer = $def['analyzer'] ?? NULL;
    if (is_array($analyzer)) {
      $analyzer = $analyzer['name'] ?? NULL;
    }
    return [
      'type' => (string) ($def['type'] ?? ''),
      'multi' => is_bool($multi) ? $multi : NULL,
      'analyzer' => is_string($analyzer) ? $analyzer : NULL,
    ];
  }

}
