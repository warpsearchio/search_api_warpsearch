<?php

declare(strict_types=1);

namespace Drupal\Tests\search_api_warpsearch\Unit;

use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use Drupal\search_api_warpsearch\Schema\DocumentBuilder;
use Drupal\search_api_warpsearch\Schema\FieldMapper;

/**
 * Tests field names, definitions, schema comparison and value conversion.
 */
#[CoversClass(FieldMapper::class)]
#[Group('search_api_warpsearch')]
class FieldMapperTest extends UnitTestCase {

  /**
   * Field names are valid WarpSearch names, prefixed with index id.
   */
  public function testNames(): void {
    $mapper = new FieldMapper('site1_', 'english');
    $this->assertSame('site1_content_title', $mapper->fieldName('content', 'title'));
    $this->assertSame('site1_content_field_tags_name', $mapper->fieldName('content', 'field_tags__name'));
    $this->assertSame('site1_content', $mapper->storeId('content'));
    $this->assertSame('site1_content:entity:node/1:en', $mapper->documentId('content', 'entity:node/1:en'));
    $this->assertSame('f_9lives', FieldMapper::sanitize('9lives'));
    $long = FieldMapper::sanitize(str_repeat('a', 200));
    $this->assertLessThanOrEqual(120, strlen($long));
    $this->assertNotSame($long, FieldMapper::sanitize(str_repeat('a', 199) . 'b'));
  }

  /**
   * Search API types map to WarpSearch definitions.
   */
  public function testDefinitions(): void {
    $mapper = new FieldMapper('', 'english');
    $this->assertSame(['type' => 'text', 'multi' => 'array', 'analyzer' => 'english'], $mapper->definition('text'));
    $this->assertSame(['type' => 'string', 'multi' => 'set'], $mapper->definition('string'));
    $this->assertSame(['type' => 'int', 'multi' => 'array'], $mapper->definition('integer'));
    $this->assertSame(['type' => 'double', 'multi' => 'array'], $mapper->definition('decimal'));
    $this->assertSame(['type' => 'date', 'multi' => 'array'], $mapper->definition('date'));
    $this->assertSame(['type' => 'boolean', 'multi' => 'array'], $mapper->definition('boolean'));
    $this->assertSame('string', FieldMapper::engineType('some_custom_type'));
  }

  /**
   * Missing and incompatible fields are reported.
   */
  public function testCompare(): void {
    $wanted = ['fields' => [
      'a' => ['type' => 'text', 'multi' => 'array', 'analyzer' => 'standard'],
      'b' => ['type' => 'string', 'multi' => 'set'],
      'c' => ['type' => 'int', 'multi' => 'array'],
      'd' => ['type' => 'string', 'multi' => FALSE],
      'e' => ['type' => 'text', 'multi' => 'array', 'analyzer' => 'standard'],
    ]];
    $live = ['fields' => [
      'a' => ['type' => 'text', 'multi' => 'array', 'analyzer' => 'english'],
      'b' => 'string',
      'd' => ['type' => 'string', 'multi' => 'set'],
      'e' => ['type' => 'text', 'multi' => TRUE, 'analyzer' => ['name' => 'standard']],
    ]];
    $diff = FieldMapper::compare($wanted, $live);
    $this->assertSame(['c'], $diff['missing']);
    $this->assertSame(['a', 'd'], array_keys($diff['incompatible']));
    $this->assertStringContainsString('analyzer is english', $diff['incompatible']['a']);
  }

  /**
   * Values are converted per type; empty values are dropped.
   */
  public function testValues(): void {
    $this->assertSame('Hello world & more', DocumentBuilder::value('text', '<p>Hello</p><p>world &amp; more</p>'));
    $this->assertNull(DocumentBuilder::value('text', '<p> </p>'));
    $this->assertSame(42, DocumentBuilder::value('integer', '42'));
    $this->assertSame(1.5, DocumentBuilder::value('decimal', '1.50'));
    $this->assertTrue(DocumentBuilder::value('boolean', '1'));
    $this->assertSame('2024-01-02T03:04:05Z', DocumentBuilder::value('date', 1704164645));
    $this->assertSame('2024-01-02T00:00:00Z', DocumentBuilder::value('date', '2024-01-02T00:00:00+00:00'));
    $this->assertNull(DocumentBuilder::value('string', ''));
    $this->assertSame('inv', DocumentBuilder::culture('und'));
    $this->assertSame('inv', DocumentBuilder::culture('zxx'));
    $this->assertSame('pt-br', DocumentBuilder::culture('pt-BR'));
  }

}
