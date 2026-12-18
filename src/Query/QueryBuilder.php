<?php

declare(strict_types=1);

namespace Drupal\search_api_warpsearch\Query;

use Drupal\search_api\Query\ConditionGroupInterface;
use Drupal\search_api\Query\ConditionInterface;
use Drupal\search_api\Query\QueryInterface;
use Drupal\search_api\Query\ResultSetInterface;
use Drupal\search_api\SearchApiException;
use Drupal\search_api\Utility\FieldsHelperInterface;
use Drupal\search_api_warpsearch\Schema\DocumentBuilder;
use Drupal\search_api_warpsearch\Schema\FieldMapper;

/**
 * Translates Search API queries into WarpSearch (ES DSL) searches and back.
 *
 * - Keywords: combined_fields over the searched full-text fields (BM25F, all
 *   words required across fields for AND), with the fields' Search API boosts;
 *   quoted phrases as multi_match phrase queries.
 * - Conditions: bool filter/should/must_not with term(s), range and exists.
 * - Facets (Facets module): terms aggregations. Condition groups tagged
 *   "facet:<field>" go into post_filter, and each aggregation is wrapped in a
 *   filter of the other facets' groups (OR facets) or of all of them (AND
 *   facets), so OR facets keep counting their own other values.
 * - Every search is scoped to the index (ws_store_s) and to the query's
 *   languages (ws_culture_s).
 */
class QueryBuilder {

  /**
   * Special Search API fields and the system fields they map to.
   */
  protected const SPECIAL_FIELDS = [
    'search_api_id' => FieldMapper::KEY_FIELD,
    'search_api_datasource' => FieldMapper::TYPE_FIELD,
    'search_api_language' => FieldMapper::CULTURE_FIELD,
  ];

  /**
   * Field id => info, from FieldMapper::fieldMap().
   *
   * @var array<string, array{name: string, type: string, sort: ?string}>
   */
  protected array $fieldMap = [];

  /**
   * Warnings collected while building.
   *
   * @var string[]
   */
  protected array $warnings = [];

  /**
   * Constructs a query builder.
   *
   * @param \Drupal\search_api_warpsearch\Schema\FieldMapper $mapper
   *   The field mapper.
   * @param array $settings
   *   Backend settings: max_hits, max_facets, max_facet_values, highlight,
   *   fragment_words.
   */
  public function __construct(
    protected FieldMapper $mapper,
    protected array $settings = [],
  ) {
    $this->settings += [
      'max_hits' => 50,
      'max_facets' => 5,
      'max_facet_values' => 100,
      'highlight' => TRUE,
      'fragment_words' => 24,
    ];
  }

  /**
   * Builds the search request of a query.
   *
   * @return array{body: array, facets: array, highlight: array, warnings: string[]}
   *   The _search body; facet id => aggregation info; highlighted field name
   *   => field id; warnings for the result set.
   *
   * @throws \Drupal\search_api\SearchApiException
   *   When the query names an unknown field.
   */
  public function build(QueryInterface $query): array {
    $index = $query->getIndex();
    $this->fieldMap = $this->mapper->fieldMap($index);
    $this->warnings = [];
    $this->boosts = [];
    foreach ($index->getFields() as $fieldId => $field) {
      $this->boosts[$fieldId] = (float) $field->getBoost();
    }

    $filter = [
      ['term' => [FieldMapper::STORE_FIELD => $this->mapper->storeId($index)]],
    ];
    $languages = $query->getLanguages();
    if ($languages !== NULL) {
      $cultures = array_values(array_unique(array_map([DocumentBuilder::class, 'culture'], $languages)));
      $filter[] = ['terms' => [FieldMapper::CULTURE_FIELD => $cultures]];
    }

    // Split facet condition groups (post_filter) from the others.
    $facetGroups = [];
    $clauses = [];
    $root = $query->getConditionGroup();
    $rootOr = strtoupper((string) $root->getConjunction()) === 'OR';
    foreach ($root->getConditions() as $condition) {
      $tag = $condition instanceof ConditionGroupInterface ? $this->facetTag($condition) : NULL;
      $clause = $condition instanceof ConditionGroupInterface ? $this->conditionGroup($condition) : $this->condition($condition);
      if (!$clause) {
        continue;
      }
      // Facet filters go to post_filter, which is ANDed: under an AND root.
      if ($tag !== NULL && !$rootOr) {
        $facetGroups[] = ['field' => $tag, 'clause' => $clause];
      }
      else {
        $clauses[] = $clause;
      }
    }
    if ($clauses && $rootOr) {
      $filter[] = ['bool' => ['should' => $clauses, 'minimum_should_match' => 1]];
    }
    else {
      array_push($filter, ...$clauses);
    }

    $bool = ['filter' => $filter];
    $fulltextFields = $this->fulltextFields($query);
    $keys = $query->getKeys();
    $keysClause = $fulltextFields ? $this->keys($keys, $fulltextFields) : NULL;
    if ($keysClause) {
      $bool['must'] = [$keysClause];
    }
    elseif (!$fulltextFields && $this->hasKeys($keys)) {
      $this->warnings[] = 'The index has no full-text fields to search; the keywords were ignored.';
    }

    $offset = max(0, (int) ($query->getOption('offset') ?? 0));
    $limit = $query->getOption('limit');
    $maxHits = max(1, (int) $this->settings['max_hits']);
    $size = $limit === NULL ? $maxHits : max(0, min((int) $limit, $maxHits));
    if ($limit === NULL || (int) $limit > $maxHits) {
      $this->warnings[] = sprintf('At most %d results are returned per search (backend setting "Results per search"); use a smaller page size.', $maxHits);
    }

    $body = [
      'query' => ['bool' => $bool],
      'from' => $offset,
      'size' => $size,
      'track_total_hits' => TRUE,
      '_source' => [FieldMapper::KEY_FIELD],
      'sort' => $this->sorts($query),
    ];
    if ($facetGroups) {
      $body['post_filter'] = ['bool' => ['filter' => array_column($facetGroups, 'clause')]];
    }

    [$aggs, $facets] = $this->facets($query, $facetGroups);
    if ($aggs) {
      $body['aggs'] = $aggs;
    }

    $highlight = [];
    if ($keysClause && $this->settings['highlight'] && $size > 0) {
      $words = max(10, min(50, (int) $this->settings['fragment_words']));
      $fields = [];
      // Highest boost first, so the title-like field leads the excerpt.
      $ordered = $fulltextFields;
      uksort($ordered, fn($a, $b) => ($this->boosts[$b] ?? 1.0) <=> ($this->boosts[$a] ?? 1.0));
      foreach ($ordered as $fieldId => $name) {
        $fields[$name] = ['number_of_fragments' => 1, 'fragment_words' => $words];
        $highlight[$name] = $fieldId;
      }
      $body['highlight'] = [
        'pre_tags' => [Highlight::PRE],
        'post_tags' => [Highlight::POST],
        'require_field_match' => FALSE,
        'fields' => $fields,
      ];
    }

    return [
      'body' => $body,
      'facets' => $facets,
      'highlight' => $highlight,
      'warnings' => $this->warnings,
    ];
  }

  /**
   * Fills a result set from a search answer.
   *
   * @param \Drupal\search_api\Query\ResultSetInterface $results
   *   The result set to fill.
   * @param array $response
   *   The _search answer.
   * @param array $built
   *   What build() returned for the query.
   * @param \Drupal\search_api\Utility\FieldsHelperInterface $fieldsHelper
   *   The fields helper, to create result items.
   */
  public function parse(ResultSetInterface $results, array $response, array $built, FieldsHelperInterface $fieldsHelper): void {
    $index = $results->getQuery()->getIndex();
    foreach ($built['warnings'] as $warning) {
      $results->addWarning($warning);
    }
    $total = $response['hits']['total'] ?? 0;
    $results->setResultCount((int) (is_array($total) ? ($total['value'] ?? 0) : $total));

    foreach ($response['hits']['hits'] ?? [] as $hit) {
      $key = $hit['_source'][FieldMapper::KEY_FIELD] ?? NULL;
      if (is_array($key)) {
        $key = reset($key);
      }
      if (!is_string($key) || $key === '') {
        // Fall back to the document id: "{store}:{item id}".
        $prefix = $this->mapper->storeId($index) . ':';
        $id = (string) ($hit['_id'] ?? '');
        if (!str_starts_with($id, $prefix)) {
          continue;
        }
        $key = substr($id, strlen($prefix));
      }
      $item = $fieldsHelper->createItem($index, $key);
      $item->setScore((float) ($hit['_score'] ?? 1.0));
      $excerpt = $this->excerpt($hit['highlight'] ?? [], $built['highlight']);
      if ($excerpt !== '') {
        $item->setExcerpt($excerpt);
      }
      $results->addResultItem($item);
    }

    if ($built['facets']) {
      $results->setExtraData('search_api_facets', $this->facetResults($response['aggregations'] ?? [], $built['facets']));
    }
  }

  /**
   * Joins the first fragment of each highlighted field into an excerpt.
   */
  protected function excerpt(mixed $highlight, array $fields): string {
    if (!is_array($highlight)) {
      return '';
    }
    $parts = [];
    foreach (array_keys($fields) as $name) {
      $fragment = $highlight[$name][0] ?? NULL;
      if (is_string($fragment) && trim(Highlight::text($fragment)) !== '') {
        $parts[] = Highlight::html($fragment);
      }
    }
    return implode(' … ', $parts);
  }

  /**
   * Builds the facet aggregations.
   *
   * @return array
   *   [aggregations, facet id => info for parsing].
   */
  protected function facets(QueryInterface $query, array $facetGroups): array {
    $requested = $query->getOption('search_api_facets') ?: [];
    if (!is_array($requested) || !$requested) {
      return [[], []];
    }
    $aggs = [];
    $facets = [];
    $maxFacets = max(0, (int) $this->settings['max_facets']);
    $maxValues = max(1, (int) $this->settings['max_facet_values']);
    $n = 0;
    foreach ($requested as $facetId => $facet) {
      $fieldId = (string) ($facet['field'] ?? '');
      $info = $this->fieldMap[$fieldId] ?? NULL;
      if (!$info) {
        $this->warnings[] = sprintf('Unknown facet field %s.', $fieldId);
        continue;
      }
      if (FieldMapper::isText($info['type'])) {
        $this->warnings[] = sprintf('Facets on full-text field %s are not supported; index it as a string.', $fieldId);
        continue;
      }
      if ($maxFacets && count($facets) >= $maxFacets) {
        $this->warnings[] = sprintf('Facet %s left out: at most %d facets per search (backend setting "Facets per search").', $facetId, $maxFacets);
        continue;
      }
      if ((int) ($facet['min_count'] ?? 1) < 1) {
        $this->warnings[] = sprintf('Facet %s: values without results are not listed (minimum count 0 is not supported).', $facetId);
      }
      $limit = (int) ($facet['limit'] ?? 0);
      $operator = strtolower((string) ($facet['operator'] ?? 'and'));
      $name = 'facet_' . $n++;
      $agg = ['terms' => ['field' => $info['name'], 'size' => $limit > 0 ? min($limit, $maxValues) : $maxValues]];
      $sub = [$name => $agg];
      if (!empty($facet['missing'])) {
        $sub[$name . '_missing'] = ['filter' => ['bool' => ['must_not' => [['exists' => ['field' => $info['name']]]]]]];
      }
      // AND facets count over every facet filter; OR facets ignore their own.
      $filters = [];
      foreach ($facetGroups as $group) {
        if ($operator !== 'or' || $group['field'] !== $fieldId) {
          $filters[] = $group['clause'];
        }
      }
      $wrapped = (bool) $filters;
      if ($wrapped) {
        $aggs[$name] = ['filter' => ['bool' => ['filter' => $filters]], 'aggs' => $sub];
      }
      else {
        $aggs += $sub;
      }
      $facets[$facetId] = [
        'agg' => $name,
        'wrapped' => $wrapped,
        'type' => $info['type'],
        'min_count' => (int) ($facet['min_count'] ?? 1),
        'missing' => !empty($facet['missing']),
        'limit' => $limit,
      ];
    }
    return [$aggs, $facets];
  }

  /**
   * Converts aggregations into Search API facet results.
   */
  protected function facetResults(array $aggregations, array $facets): array {
    $out = [];
    foreach ($facets as $facetId => $facet) {
      $name = $facet['agg'];
      $root = $facet['wrapped'] ? ($aggregations[$name] ?? []) : $aggregations;
      $terms = $root[$name] ?? [];
      $values = [];
      foreach ($terms['buckets'] ?? [] as $bucket) {
        $count = (int) ($bucket['doc_count'] ?? 0);
        if ($count < $facet['min_count']) {
          continue;
        }
        $value = $this->facetValue($facet['type'], $bucket);
        if ($value === NULL) {
          continue;
        }
        $values[] = ['filter' => '"' . $value . '"', 'count' => $count];
      }
      if ($facet['missing']) {
        $count = (int) ($root[$name . '_missing']['doc_count'] ?? 0);
        if ($count > 0 && $count >= $facet['min_count']) {
          $values[] = ['filter' => '!', 'count' => $count];
        }
      }
      $out[$facetId] = $values;
    }
    return $out;
  }

  /**
   * The Search API filter value of a terms bucket.
   */
  protected function facetValue(string $type, array $bucket): ?string {
    $key = $bucket['key'] ?? NULL;
    if ($key === NULL) {
      return NULL;
    }
    switch (FieldMapper::engineType($type)) {
      case 'date':
        // Bucket keys of date fields are epoch milliseconds.
        return is_numeric($key) ? (string) intdiv((int) $key, 1000) : (string) (strtotime((string) $key) ?: $key);

      case 'boolean':
        $text = strtolower((string) ($bucket['key_as_string'] ?? $key));
        return in_array($text, ['1', 'true'], TRUE) || $key === TRUE ? '1' : '0';

      case 'int':
        return (string) (int) $key;

      default:
        return is_bool($key) ? ($key ? '1' : '0') : (string) $key;
    }
  }

  /**
   * The searched full-text fields: field id => WarpSearch name.
   */
  protected function fulltextFields(QueryInterface $query): array {
    $ids = $query->getFulltextFields() ?? $query->getIndex()->getFulltextFields();
    $fields = [];
    foreach ($ids as $id) {
      $info = $this->fieldMap[$id] ?? NULL;
      if ($info && FieldMapper::isText($info['type'])) {
        $fields[$id] = $info['name'];
      }
    }
    return $fields;
  }

  /**
   * Whether the keys hold any keyword.
   */
  protected function hasKeys(mixed $keys): bool {
    if (is_string($keys)) {
      return trim($keys) !== '';
    }
    if (!is_array($keys)) {
      return FALSE;
    }
    foreach ($keys as $k => $v) {
      if ((is_int($k) || !str_starts_with((string) $k, '#')) && (is_array($v) ? $this->hasKeys($v) : trim((string) $v) !== '')) {
        return TRUE;
      }
    }
    return FALSE;
  }

  /**
   * The keywords clause.
   *
   * @param mixed $keys
   *   A string (parse mode "direct") or a parsed keys array.
   * @param array $fields
   *   Field id => WarpSearch name.
   */
  protected function keys(mixed $keys, array $fields): ?array {
    if (is_string($keys)) {
      $keys = trim($keys);
      return $keys === '' ? NULL : $this->words($keys, 'and', $fields);
    }
    return is_array($keys) ? $this->keyGroup($keys, $fields) : NULL;
  }

  /**
   * A parsed keys group: words, phrases, nested groups, negation.
   */
  protected function keyGroup(array $keys, array $fields): ?array {
    $or = strtoupper((string) ($keys['#conjunction'] ?? 'AND')) === 'OR';
    $words = [];
    $clauses = [];
    foreach ($keys as $k => $value) {
      if (is_string($k) && str_starts_with($k, '#')) {
        continue;
      }
      if (is_array($value)) {
        $clause = $this->keyGroup($value, $fields);
        if ($clause) {
          $clauses[] = $clause;
        }
        continue;
      }
      $value = trim((string) $value);
      if ($value === '') {
        continue;
      }
      if (preg_match('/\s/u', $value)) {
        $clauses[] = ['multi_match' => ['query' => $value, 'type' => 'phrase', 'fields' => $this->boosted($fields)]];
      }
      else {
        $words[] = $value;
      }
    }
    if ($words) {
      array_unshift($clauses, $this->words(implode(' ', $words), $or ? 'or' : 'and', $fields));
    }
    if (!$clauses) {
      return NULL;
    }
    $clause = count($clauses) === 1 ? $clauses[0] : ($or
      ? ['bool' => ['should' => $clauses, 'minimum_should_match' => 1]]
      : ['bool' => ['must' => $clauses]]);
    if (!empty($keys['#negation'])) {
      $clause = ['bool' => ['must_not' => [$clause]]];
    }
    return $clause;
  }

  /**
   * Words searched across fields as one combined field.
   */
  protected function words(string $words, string $operator, array $fields): array {
    return ['combined_fields' => ['query' => $words, 'fields' => $this->boosted($fields), 'operator' => $operator]];
  }

  /**
   * Field id => boost of the index's fields.
   *
   * @var array<string, float>
   */
  protected array $boosts = [];

  /**
   * Field names with their boosts ("name^2"); boosts below 1 count as 1.
   */
  protected function boosted(array $fields): array {
    $out = [];
    foreach ($fields as $fieldId => $name) {
      $boost = max(1.0, $this->boosts[$fieldId] ?? 1.0);
      $out[] = $boost == 1.0 ? $name : $name . '^' . rtrim(rtrim(number_format($boost, 2, '.', ''), '0'), '.');
    }
    return $out;
  }

  /**
   * The sort clauses.
   */
  protected function sorts(QueryInterface $query): array {
    $sorts = [];
    foreach ($query->getSorts() as $fieldId => $order) {
      $order = strtoupper((string) $order) === 'DESC' ? 'desc' : 'asc';
      if ($fieldId === 'search_api_relevance') {
        $sorts[] = ['_score' => ['order' => $order]];
        continue;
      }
      if (isset(self::SPECIAL_FIELDS[$fieldId])) {
        $sorts[] = [self::SPECIAL_FIELDS[$fieldId] => ['order' => $order]];
        continue;
      }
      $info = $this->fieldMap[$fieldId] ?? NULL;
      if (!$info) {
        $this->warnings[] = sprintf('Unknown sort field %s.', $fieldId);
        continue;
      }
      $sorts[] = [($info['sort'] ?? $info['name']) => ['order' => $order]];
    }
    return $sorts ?: [['_score' => ['order' => 'desc']]];
  }

  /**
   * The field a facet condition group belongs to, or NULL.
   */
  protected function facetTag(ConditionGroupInterface $group): ?string {
    foreach ($group->getTags() as $tag) {
      if (is_string($tag) && str_starts_with($tag, 'facet:')) {
        return substr($tag, 6);
      }
    }
    return NULL;
  }

  /**
   * A condition group as a bool clause.
   */
  protected function conditionGroup(ConditionGroupInterface $group): ?array {
    $clauses = [];
    foreach ($group->getConditions() as $condition) {
      $clause = $condition instanceof ConditionGroupInterface ? $this->conditionGroup($condition) : $this->condition($condition);
      if ($clause) {
        $clauses[] = $clause;
      }
    }
    if (!$clauses) {
      return NULL;
    }
    if (count($clauses) === 1) {
      return $clauses[0];
    }
    if (strtoupper((string) $group->getConjunction()) === 'OR') {
      return ['bool' => ['should' => $clauses, 'minimum_should_match' => 1]];
    }
    return ['bool' => ['filter' => $clauses]];
  }

  /**
   * One condition as a clause.
   *
   * @throws \Drupal\search_api\SearchApiException
   */
  protected function condition(ConditionInterface $condition): ?array {
    $fieldId = (string) $condition->getField();
    $operator = strtoupper((string) $condition->getOperator());
    $value = $condition->getValue();

    $info = NULL;
    if (isset(self::SPECIAL_FIELDS[$fieldId])) {
      $name = self::SPECIAL_FIELDS[$fieldId];
      $type = 'string';
    }
    else {
      $info = $this->fieldMap[$fieldId] ?? NULL;
      if (!$info) {
        throw new SearchApiException(sprintf('Unknown field %s in a search condition.', $fieldId));
      }
      $name = $info['name'];
      $type = $info['type'];
    }
    $convert = function ($v) use ($fieldId, $type) {
      if ($fieldId === 'search_api_language') {
        return DocumentBuilder::culture(is_scalar($v) ? (string) $v : NULL);
      }
      return $this->queryValue($type, $v);
    };
    $not = fn(array $clause) => ['bool' => ['must_not' => [$clause]]];
    // Ranges on full text compare the lowercased first value (the sort key).
    $rangeName = isset($info['sort']) && in_array($operator, ['<', '<=', '>', '>=', 'BETWEEN', 'NOT BETWEEN'], TRUE) ? $info['sort'] : $name;
    $rangeConvert = $rangeName === $name ? $convert : fn($v) => mb_strtolower((string) $v);
    $exists = ['exists' => ['field' => $name]];

    switch ($operator) {
      case '=':
        if ($value === NULL) {
          return $not($exists);
        }
        if (FieldMapper::isText($type)) {
          return ['match' => [$name => ['query' => (string) $value, 'operator' => 'and']]];
        }
        return ['term' => [$name => $convert($value)]];

      case '<>':
        if ($value === NULL) {
          return $exists;
        }
        if (FieldMapper::isText($type)) {
          return $not(['match' => [$name => ['query' => (string) $value, 'operator' => 'and']]]);
        }
        return $not(['term' => [$name => $convert($value)]]);

      case 'IN':
      case 'NOT IN':
        $values = array_values(array_map($convert, array_filter((array) $value, fn($v) => $v !== NULL)));
        if (!$values) {
          $clause = ['bool' => ['must_not' => [['match_all' => (object) []]]]];
        }
        elseif (FieldMapper::isText($type)) {
          // Full-text values are analyzed: match each value's words.
          $matches = array_map(fn($v) => ['match' => [$name => ['query' => (string) $v, 'operator' => 'and']]], $values);
          $clause = count($matches) === 1 ? $matches[0] : [
            'bool' => ['should' => $matches, 'minimum_should_match' => 1],
          ];
        }
        else {
          $clause = ['terms' => [$name => $values]];
        }
        return $operator === 'IN' ? $clause : $not($clause);

      case '<':
      case '<=':
      case '>':
      case '>=':
        $bound = ['<' => 'lt', '<=' => 'lte', '>' => 'gt', '>=' => 'gte'][$operator];
        return ['range' => [$rangeName => [$bound => $rangeConvert($value)]]];

      case 'BETWEEN':
      case 'NOT BETWEEN':
        $range = array_values((array) $value);
        $clause = ['range' => [$rangeName => array_filter([
          'gte' => isset($range[0]) ? $rangeConvert($range[0]) : NULL,
          'lte' => isset($range[1]) ? $rangeConvert($range[1]) : NULL,
        ], fn($v) => $v !== NULL)]];
        return $operator === 'BETWEEN' ? $clause : $not($clause);

      default:
        throw new SearchApiException(sprintf('Unsupported condition operator %s.', $operator));
    }
  }

  /**
   * Converts a condition value for a field type.
   */
  protected function queryValue(string $type, mixed $value): mixed {
    return match (FieldMapper::engineType($type)) {
      'date' => DocumentBuilder::date($value) ?? $value,
      'boolean' => is_string($value) ? !in_array(strtolower($value), ['', '0', 'false'], TRUE) : (bool) $value,
      'int' => is_numeric($value) ? (int) $value : $value,
      'double' => is_numeric($value) ? (float) $value : $value,
      default => is_bool($value) ? ($value ? '1' : '0') : (string) $value,
    };
  }

}
