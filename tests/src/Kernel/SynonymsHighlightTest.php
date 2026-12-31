<?php

declare(strict_types=1);

namespace Drupal\Tests\search_api_polish\Kernel;

use Drupal\entity_test\Entity\EntityTestMulRevChanged;
use Drupal\KernelTests\KernelTestBase;
use Drupal\search_api\Entity\Index;
use Drupal\search_api\Entity\Server;
use Drupal\search_api\Query\ResultSetInterface;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Checks synonym rules and highlighting of inflected words.
 */
#[Group('search_api_polish')]
#[RunTestsInSeparateProcesses]
final class SynonymsHighlightTest extends KernelTestBase {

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
        'search_api_polish_lemmatizer' => [
          'all_fields' => TRUE,
          'synonyms' => "# Comment\nprześwietlenie => RTG, badania radiologiczne\nпес => pies",
        ],
        'highlight' => [],
      ],
    ])->save();

    EntityTestMulRevChanged::create(['name' => 'Pracownia badań radiologicznych'])->save();
    EntityTestMulRevChanged::create(['name' => 'Opieka nad psem'])->save();
    Index::load('test')->indexItems();
  }

  /**
   * Checks that inflected triggers find inflected phrases.
   */
  public function testSynonyms(): void {
    $this->assertEquals(1, $this->search('prześwietlenia')->getResultCount());
    // Cyrillic triggers go through the same transliteration as the query.
    $this->assertEquals(1, $this->search('пес')->getResultCount());
    $this->assertEquals(0, $this->search('qwxzkjh')->getResultCount());
  }

  /**
   * Checks that other forms of the searched words are highlighted.
   */
  public function testHighlight(): void {
    $this->assertStringContainsString('<strong>psem</strong>', $this->excerpt('pies'));
    $excerpt = $this->excerpt('prześwietlenie');
    $this->assertStringContainsString('<strong>badań</strong>', $excerpt);
    $this->assertStringContainsString('<strong>radiologicznych</strong>', $excerpt);
  }

  /**
   * Searches the index.
   */
  private function search(string $keys): ResultSetInterface {
    return Index::load('test')->query()->keys($keys)->execute();
  }

  /**
   * Returns the excerpt of the only result.
   */
  private function excerpt(string $keys): string {
    $items = $this->search($keys)->getResultItems();
    $this->assertCount(1, $items);
    return (string) reset($items)->getExcerpt();
  }

}
