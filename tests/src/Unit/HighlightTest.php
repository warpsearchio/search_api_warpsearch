<?php

declare(strict_types=1);

namespace Drupal\Tests\search_api_warpsearch\Unit;

use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use Drupal\search_api_warpsearch\Query\Highlight;

/**
 * Tests safe rendering of highlight fragments.
 */
#[CoversClass(Highlight::class)]
#[Group('search_api_warpsearch')]
class HighlightTest extends UnitTestCase {

  /**
   * Source text with markup is escaped; only our own elements are output.
   */
  public function testScriptIsEscaped(): void {
    $html = Highlight::html('<script>alert(1)</script> <mark>run</mark>ning </mark> & "q"', 'strong');
    $this->assertStringNotContainsString('<script', $html);
    $this->assertSame('&lt;script&gt;alert(1)&lt;/script&gt; <strong>run</strong>ning &lt;/mark&gt; &amp; &quot;q&quot;', $html);
    // Only <strong> elements remain.
    $this->assertSame(1, preg_match_all('/<[a-z]/', $html));
  }

  /**
   * An unclosed mark ends at the end; empty marks are dropped.
   */
  public function testUnclosedAndEmptyMarks(): void {
    $this->assertSame('a <mark>b c</mark>', Highlight::html('a <mark>b c', 'mark'));
    $this->assertSame('ab', Highlight::html('a<mark></mark>b'));
    $this->assertSame('x <strong>&lt;mark&gt;</strong>', Highlight::html('x <mark><mark></mark>'));
  }

  /**
   * An invalid tag name falls back to strong.
   */
  public function testTagName(): void {
    $this->assertSame('<strong>a</strong>', Highlight::html('<mark>a</mark>', 'x onclick=alert(1)'));
    $this->assertSame('a b', Highlight::text('<mark>a</mark> b'));
  }

}
