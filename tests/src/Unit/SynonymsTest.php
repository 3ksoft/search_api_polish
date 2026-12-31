<?php

declare(strict_types=1);

namespace Drupal\Tests\search_api_polish\Unit;

use Drupal\search_api_polish\Synonyms;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Checks parsing of synonym rules.
 */
#[CoversClass(Synonyms::class)]
#[Group('search_api_polish')]
final class SynonymsTest extends TestCase {

  /**
   * Checks valid rules, comments and reported line numbers.
   */
  public function testParse(): void {
    [$rules, $invalid] = Synonyms::parse("# Comment\n\nrentgen , foto=> RTG, badania radiologiczne\r\nbez strzałki\na => \na => b => c");
    self::assertSame([[['rentgen', 'foto'], ['RTG', 'badania radiologiczne']]], $rules);
    self::assertSame([4, 5, 6], $invalid);
  }

}
