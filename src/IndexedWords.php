<?php

declare(strict_types=1);

namespace Drupal\search_api_polish;

use Drupal\Core\KeyValueStore\KeyValueFactoryInterface;
use Drupal\search_api\IndexInterface;
use Drupal\search_api_db\Plugin\search_api\backend\Database;

/**
 * Looks up words in the word table of a Search API Database index.
 */
class IndexedWords {

  public function __construct(
    protected KeyValueFactoryInterface $keyValueFactory,
  ) {}

  /**
   * Checks whether a search for any of the words could find something.
   *
   * @param \Drupal\search_api\IndexInterface $index
   *   The searched index.
   * @param string[] $words
   *   Alternative forms of one search term.
   *
   * @return bool
   *   FALSE only if none of the words is indexed. TRUE if that cannot be
   *   determined, for instance with a different backend.
   */
  public function contains(IndexInterface $index, array $words): bool {
    $server = $index->getServerInstance();
    $backend = $server?->getBackend();
    if (!$backend instanceof Database) {
      return TRUE;
    }
    $info = $this->keyValueFactory
      ->get(Database::INDEXES_KEY_VALUE_STORE_ID)
      ->get($index->id());
    $tables = [];
    foreach ($info['field_tables'] ?? [] as $field) {
      if (($field['type'] ?? '') === 'text') {
        $tables[$field['table']] = TRUE;
      }
    }
    if (!$tables) {
      return TRUE;
    }

    $matching = $server->getBackendConfig()['matching'] ?? 'words';
    $database = $backend->getDatabase();
    foreach (array_keys($tables) as $table) {
      $query = $database->select($table, 't')->fields('t', ['word'])->range(0, 1);
      if ($matching === 'words') {
        $query->condition('t.word', $words, 'IN');
      }
      else {
        $any = $query->orConditionGroup();
        foreach ($words as $word) {
          $pattern = $database->escapeLike($word) . '%';
          $any->condition('t.word', $matching === 'partial' ? '%' . $pattern : $pattern, 'LIKE');
        }
        $query->condition($any);
      }
      if ($query->execute()->fetchField() !== FALSE) {
        return TRUE;
      }
    }
    return FALSE;
  }

}
