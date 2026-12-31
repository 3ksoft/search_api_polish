<?php

declare(strict_types=1);

namespace Drupal\Tests\search_api_polish\Kernel;

use Drupal\entity_test\Entity\EntityTestMulRevChanged;
use Drupal\KernelTests\KernelTestBase;
use Drupal\search_api\Entity\Index;
use Drupal\search_api\Entity\Server;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Checks skipping of words that are missing from a database index.
 */
#[Group('search_api_polish')]
#[RunTestsInSeparateProcesses]
final class IgnoreUnknownWordsTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'field',
    'text',
    'entity_test',
    'search_api',
    'search_api_db',
    'search_api_polish',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installSchema('search_api', ['search_api_item']);
    $this->installEntitySchema('entity_test_mulrev_changed');
    $this->installEntitySchema('search_api_task');
    $this->installConfig(['search_api']);

    Server::create([
      'id' => 'db',
      'name' => 'Database',
      'backend' => 'search_api_db',
      'backend_config' => ['database' => 'default:default', 'min_chars' => 3, 'matching' => 'words'],
    ])->save();
    Index::create([
      'id' => 'test',
      'name' => 'Test',
      'server' => 'db',
      'datasource_settings' => ['entity:entity_test_mulrev_changed' => []],
      'tracker_settings' => ['default' => []],
      'field_settings' => [
        'name' => [
          'label' => 'Name',
          'datasource_id' => 'entity:entity_test_mulrev_changed',
          'property_path' => 'name',
          'type' => 'text',
        ],
      ],
      'processor_settings' => [
        'ignorecase' => ['all_fields' => TRUE],
        'transliteration' => ['all_fields' => TRUE],
        'tokenizer' => ['all_fields' => TRUE],
        'search_api_polish_lemmatizer' => ['all_fields' => TRUE],
      ],
    ])->save();

    EntityTestMulRevChanged::create(['name' => 'Opieka nad psem'])->save();
    Index::load('test')->indexItems();
  }

  /**
   * Checks the option with AND, OR and negated keys.
   */
  public function testUnknownWords(): void {
    $this->assertSame(1, $this->resultCount('pies'));
    $this->assertSame(0, $this->resultCount('pies qwxzkjh'));
    $excluding = fn (string $word): array => [
      '#conjunction' => 'AND',
      0 => 'pies',
      1 => ['#conjunction' => 'AND', '#negation' => TRUE, $word, 'zzzyyy'],
    ];
    $excluded_known = $this->resultCount($excluding('opieka'));
    $excluded_unknown = $this->resultCount($excluding('qwxzkjh'));
    $this->assertSame(1, $excluded_unknown);

    $index = Index::load('test');
    $processor = $index->getProcessor('search_api_polish_lemmatizer');
    $processor->setConfiguration(['ignore_unknown_words' => TRUE] + $processor->getConfiguration());
    $index->save();

    $this->assertSame(1, $this->resultCount('pies qwxzkjh'));
    $this->assertSame(1, $this->resultCount('PSA qwxzkjh opieki'));
    $this->assertSame(0, $this->resultCount('qwxzkjh'));
    $this->assertSame(0, $this->resultCount('qwxzkjh zzzyyy'));
    $this->assertSame(1, $this->resultCount(['#conjunction' => 'OR', 'pies', 'qwxzkjh']));
    // The option does not change what negated groups exclude.
    $this->assertSame($excluded_known, $this->resultCount($excluding('opieka')));
    $this->assertSame($excluded_unknown, $this->resultCount($excluding('qwxzkjh')));
  }

  /**
   * Returns the number of results for the given keys.
   */
  private function resultCount(string|array $keys): int {
    return (int) Index::load('test')->query()->keys($keys)->execute()->getResultCount();
  }

}
