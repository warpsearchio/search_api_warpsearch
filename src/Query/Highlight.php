<?php

declare(strict_types=1);

namespace Drupal\search_api_warpsearch\Query;

/**
 * Renders WarpSearch highlight fragments as safe HTML.
 *
 * A fragment is untrusted plain text with our <mark> and </mark> tags in it:
 * the engine does not escape the source text. The fragment is split on the
 * exact tags (outside a mark only <mark> opens one, inside only </mark>
 * closes it), every piece is escaped, and marked pieces are wrapped in an
 * element this class creates. A raw fragment is never output.
 */
final class Highlight {

  public const PRE = '<mark>';
  public const POST = '</mark>';

  /**
   * Renders a fragment.
   *
   * @param string $fragment
   *   The raw fragment.
   * @param string $tag
   *   The element wrapping matches, such as "strong" or "mark".
   */
  public static function html(string $fragment, string $tag = 'strong'): string {
    $tag = preg_match('/^[a-z][a-z0-9]*$/', $tag) ? $tag : 'strong';
    $out = '';
    $offset = 0;
    $inside = FALSE;
    $length = strlen($fragment);
    while ($offset <= $length) {
      $marker = $inside ? self::POST : self::PRE;
      $next = strpos($fragment, $marker, $offset);
      $piece = substr($fragment, $offset, $next === FALSE ? $length - $offset : $next - $offset);
      if ($piece !== '') {
        $escaped = htmlspecialchars($piece, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8');
        $out .= $inside ? "<$tag>$escaped</$tag>" : $escaped;
      }
      if ($next === FALSE) {
        break;
      }
      $inside = !$inside;
      $offset = $next + strlen($marker);
    }
    return $out;
  }

  /**
   * The plain text of a fragment, with the tags removed.
   */
  public static function text(string $fragment): string {
    return str_replace([self::PRE, self::POST], '', $fragment);
  }

}
