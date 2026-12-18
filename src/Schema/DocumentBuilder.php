<?php

declare(strict_types=1);

namespace Drupal\search_api_warpsearch\Schema;

use Drupal\search_api\IndexInterface;
use Drupal\search_api\Item\ItemInterface;
use Drupal\search_api\Plugin\search_api\data_type\value\TextValueInterface;

/**
 * Turns Search API items into WarpSearch documents.
 */
class DocumentBuilder {

  /**
   * Longest sort key, in characters.
   */
  protected const SORT_KEY_LENGTH = 256;

  public function __construct(protected FieldMapper $mapper) {}

  /**
   * Maps a Drupal language code to the culture stored in ws_culture_s.
   */
  public static function culture(?string $langcode): string {
    $langcode = strtolower((string) $langcode);
    return in_array($langcode, ['', 'und', 'zxx'], TRUE) ? FieldMapper::INVARIANT : $langcode;
  }

  /**
   * Builds the document of an item.
   *
   * Empty fields are left out. Dates are ISO 8601 in UTC.
   *
   * @param \Drupal\search_api\IndexInterface $index
   *   The index.
   * @param \Drupal\search_api\Item\ItemInterface $item
   *   The item, with extracted fields.
   * @param array $fieldMap
   *   The index's FieldMapper::fieldMap().
   */
  public function build(IndexInterface $index, ItemInterface $item, array $fieldMap): array {
    $doc = [
      FieldMapper::SOURCE_FIELD => FieldMapper::SOURCE,
      FieldMapper::STORE_FIELD => $this->mapper->storeId($index),
      FieldMapper::TYPE_FIELD => (string) $item->getDatasourceId(),
      FieldMapper::KEY_FIELD => (string) $item->getId(),
      FieldMapper::CULTURE_FIELD => static::culture($item->getLanguage()),
    ];
    foreach ($item->getFields() as $fieldId => $field) {
      $info = $fieldMap[$fieldId] ?? NULL;
      if (!$info) {
        continue;
      }
      $values = [];
      foreach ($field->getValues() as $value) {
        $converted = static::value($info['type'], $value);
        if ($converted !== NULL) {
          $values[] = $converted;
        }
      }
      if (!$values) {
        continue;
      }
      $doc[$info['name']] = $values;
      if ($info['sort']) {
        $doc[$info['sort']] = mb_substr(mb_strtolower((string) $values[0]), 0, self::SORT_KEY_LENGTH);
      }
    }
    return $doc;
  }

  /**
   * Converts one field value; NULL drops it.
   */
  public static function value(string $type, mixed $value): string|int|float|bool|null {
    if ($value instanceof TextValueInterface) {
      $value = $value->getText();
    }
    if ($value === NULL || $value === '' || is_array($value) || is_object($value) && !method_exists($value, '__toString')) {
      return NULL;
    }
    switch (FieldMapper::engineType($type)) {
      case 'text':
        $text = trim((string) preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags(str_replace('<', ' <', (string) $value)), ENT_QUOTES | ENT_HTML5, 'UTF-8')));
        return $text === '' ? NULL : $text;

      case 'int':
        return is_numeric($value) ? (int) $value : NULL;

      case 'double':
        return is_numeric($value) ? (float) $value : NULL;

      case 'boolean':
        return (bool) $value;

      case 'date':
        return static::date($value);

      default:
        $string = (string) $value;
        return $string === '' ? NULL : $string;
    }
  }

  /**
   * A Search API date (a timestamp, or a date string) as ISO 8601 UTC.
   */
  public static function date(mixed $value): ?string {
    if (is_numeric($value)) {
      $timestamp = (int) $value;
    }
    else {
      $timestamp = strtotime((string) $value);
      if ($timestamp === FALSE) {
        return NULL;
      }
    }
    return gmdate('Y-m-d\TH:i:s\Z', $timestamp);
  }

}
