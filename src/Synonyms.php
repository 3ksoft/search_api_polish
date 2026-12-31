<?php

declare(strict_types=1);

namespace Drupal\search_api_polish;

/**
 * Parses synonym rules of the form "trigger, trigger => phrase, phrase".
 */
final class Synonyms {

  /**
   * Splits the rules into triggers and phrases.
   *
   * Empty lines and lines starting with "#" are ignored.
   *
   * @param string $rules
   *   One rule per line.
   *
   * @return array{array<array{string[], string[]}>, int[]}
   *   The rules as pairs of trigger texts and phrase texts, and the numbers of
   *   the lines that are not valid rules.
   */
  public static function parse(string $rules): array {
    $parsed = $invalid = [];
    foreach (preg_split('/\R/u', $rules) as $number => $line) {
      $line = trim($line);
      if ($line === '' || str_starts_with($line, '#')) {
        continue;
      }
      $sides = explode('=>', $line);
      $lists = array_map(
        fn (string $side) => array_values(array_filter(array_map('trim', explode(',', $side)), 'strlen')),
        $sides,
      );
      if (count($lists) !== 2 || !$lists[0] || !$lists[1]) {
        $invalid[] = $number + 1;
        continue;
      }
      $parsed[] = [$lists[0], $lists[1]];
    }
    return [$parsed, $invalid];
  }

}
