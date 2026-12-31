<?php

declare(strict_types=1);

namespace Drupal\Tests\search_api_polish\Unit;

use Drupal\search_api_polish\Dictionary\PolishDictionary;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Checks the packaged dictionary and failure recovery.
 */
#[CoversClass(PolishDictionary::class)]
#[Group('search_api_polish')]
final class PolishDictionaryTest extends TestCase {

  /**
   * Checks alternative lemmas for normalized tokens.
   */
  #[DataProvider('words')]
  public function testLemmas(string $word, array $expected): void {
    $lemmas = (new PolishDictionary())->getLemmas($word);
    if (!$expected) {
      self::assertSame([], $lemmas);
    }
    foreach ($expected as $lemma) {
      self::assertContains($lemma, $lemmas);
    }
  }

  /**
   * Provides folded words including ambiguous forms and boundary cases.
   */
  public static function words(): array {
    return [
      ['kardiologii', ['kardiologia']],
      ['zlobka', ['zlobek']],
      ['poradni', ['poradnia', 'poradny']],
      ['psa', ['pies']],
      ['szczepienia', ['szczepienie']],
      ['najlepszego', ['dobry']],
      ['jaroslawia', ['jaroslaw']],
      ['kardiologia', []],
      ['qwxzkjh', []],
      ['', []],
      ['aaaaa', []],
      ["\u{10FFFF}zzz", []],
    ];
  }

  /**
   * Ensures a failed read never leaves an empty dictionary marked as open.
   */
  public function testInvalidDictionary(): void {
    $dictionary = new PolishDictionary(__FILE__);
    for ($attempt = 0; $attempt < 2; $attempt++) {
      try {
        $dictionary->getLemmas('psa');
        self::fail('Expected an invalid dictionary error.');
      }
      catch (\RuntimeException $exception) {
        self::assertSame('Invalid Polish dictionary header.', $exception->getMessage());
      }
    }
  }

}
