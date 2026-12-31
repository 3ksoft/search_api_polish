<?php

declare(strict_types=1);

namespace Drupal\search_api_polish\Plugin\search_api\processor;

use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Render\Element;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\search_api\Attribute\SearchApiProcessor;
use Drupal\search_api\Processor\FieldsProcessorPluginBase;
use Drupal\search_api\Query\QueryInterface;
use Drupal\search_api\Query\ResultSetInterface;
use Drupal\search_api\Utility\Utility;
use Drupal\search_api_polish\Dictionary\PolishDictionary;
use Drupal\search_api_polish\IndexedWords;
use Drupal\search_api_polish\Synonyms;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Expands Polish words while preserving the original terms and filters.
 */
#[SearchApiProcessor(
  id: 'search_api_polish_lemmatizer',
  label: new TranslatableMarkup('Polish lemmatizer'),
  description: new TranslatableMarkup('Adds Polish base forms. Run after Ignore case, Transliteration and Tokenizer.'),
  stages: [
    'pre_index_save' => 0,
    'preprocess_index' => -4,
    'preprocess_query' => -4,
    // Before "Highlight", which receives the forms to highlight.
    'postprocess_query' => -10,
  ],
)]
final class PolishLemmatizer extends FieldsProcessorPluginBase {

  /**
   * Shared dictionary for all indexes.
   */
  protected PolishDictionary $dictionary;

  /**
   * Lookup of the words present in an index.
   */
  protected IndexedWords $indexedWords;

  /**
   * Synonym lookup table, built on first use.
   *
   * @var array<string, array<string, string[]>>|null
   */
  protected ?array $synonyms = NULL;

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition) {
    $processor = parent::create($container, $configuration, $plugin_id, $plugin_definition);
    $processor->dictionary = $container->get('search_api_polish.dictionary');
    $processor->indexedWords = $container->get('search_api_polish.indexed_words');
    return $processor;
  }

  /**
   * {@inheritdoc}
   */
  public function defaultConfiguration() {
    return parent::defaultConfiguration() + [
      'ignore_unknown_words' => FALSE,
      'synonyms' => '',
    ];
  }

  /**
   * {@inheritdoc}
   */
  public function buildConfigurationForm(array $form, FormStateInterface $form_state) {
    $form = parent::buildConfigurationForm($form, $form_state);
    $form['ignore_unknown_words'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Ignore unknown search words'),
      '#description' => $this->t('If all words are required, skip those missing from the index, as long as at least one other word is found. Only works with the database backend.'),
      '#default_value' => $this->configuration['ignore_unknown_words'],
    ];
    $form['synonyms'] = [
      '#type' => 'textarea',
      '#title' => $this->t('Synonyms'),
      '#description' => $this->t('One rule per line: words people search for, "=>", phrases used on the site. Separate alternatives with commas, for example "rentgen, prześwietlenie => RTG, badania radiologiczne".'),
      '#default_value' => $this->configuration['synonyms'],
    ];
    return $form;
  }

  /**
   * {@inheritdoc}
   */
  public function validateConfigurationForm(array &$form, FormStateInterface $form_state) {
    parent::validateConfigurationForm($form, $form_state);
    [, $invalid] = Synonyms::parse((string) $form_state->getValue('synonyms'));
    if ($invalid) {
      $form_state->setError($form['synonyms'], $this->t('Invalid synonym rules in lines: @lines.', ['@lines' => implode(', ', $invalid)]));
    }
  }

  /**
   * {@inheritdoc}
   */
  public function setConfiguration(array $configuration) {
    $this->synonyms = NULL;
    parent::setConfiguration($configuration);
  }

  /**
   * {@inheritdoc}
   */
  public function postprocessSearchResults(ResultSetInterface $results) {
    $entered = $this->getEnteredWords($results->getQuery()->getOriginalKeys());
    if (!$entered || !$results->getResultItems()) {
      return;
    }
    $wanted = [];
    foreach ($entered as $word) {
      $variants = $this->getVariants(PolishDictionary::fold($word));
      $wanted += array_fill_keys($variants, TRUE);
      foreach ($this->getPhrases($variants) as $phrase) {
        foreach ($phrase as $phrase_word) {
          $wanted += array_fill_keys($this->getVariants($phrase_word), TRUE);
        }
      }
    }

    $paths = [];
    foreach ($this->index->getFields() as $field_id => $field) {
      if ($this->getDataTypeHelper()->isTextType($field->getType())) {
        $paths[(string) $field->getDatasourceId()][$field->getPropertyPath()] = $field_id;
      }
    }
    $texts = $this->getFieldsHelper()->extractItemValues($results->getResultItems(), $paths);

    foreach ($results->getResultItems() as $item_id => $item) {
      $keys = array_combine($entered, $entered);
      foreach ($texts[$item_id] ?? [] as $values) {
        foreach ($values as $value) {
          $text = html_entity_decode(strip_tags((string) $value), ENT_QUOTES | ENT_HTML5);
          foreach (preg_split('/[^\p{L}\p{N}]+/u', $text, -1, PREG_SPLIT_NO_EMPTY) as $word) {
            if (isset($keys[$word]) || mb_strlen($word) < 3) {
              continue;
            }
            $folded = PolishDictionary::fold($word);
            if (isset($wanted[$folded]) || array_intersect_key(array_flip($this->dictionary->getLemmas($folded)), $wanted)) {
              $keys[$word] = $word;
            }
          }
        }
      }
      $item->setExtraData('highlighted_keys', array_values($keys));
    }
  }

  /**
   * Returns the words typed by the user, without excluded ones.
   *
   * @return string[]
   *   The distinct words.
   */
  protected function getEnteredWords(array|string|null $keys): array {
    if (is_string($keys)) {
      return preg_split('/[^\p{L}\p{N}]+/u', $keys, -1, PREG_SPLIT_NO_EMPTY);
    }
    if (!$keys || !empty($keys['#negation'])) {
      return [];
    }
    $words = [];
    foreach ($keys as $key => $value) {
      if (Element::child($key)) {
        array_push($words, ...$this->getEnteredWords($value));
      }
    }
    return array_values(array_unique($words));
  }

  /**
   * Returns the synonym phrases for any of the given forms.
   *
   * @param string[] $variants
   *   A search word and its lemmas.
   *
   * @return string[][]
   *   Distinct phrases, each as a list of words.
   */
  protected function getPhrases(array $variants): array {
    $phrases = [];
    foreach ($variants as $variant) {
      $phrases += $this->getSynonyms()[$variant] ?? [];
    }
    return array_values($phrases);
  }

  /**
   * Builds the synonym lookup table.
   *
   * @return array<string, array<string, string[]>>
   *   Trigger form => phrase key => words of the phrase.
   */
  protected function getSynonyms(): array {
    if ($this->synonyms !== NULL) {
      return $this->synonyms;
    }
    $this->synonyms = [];
    $stopwords = $this->index->isValidProcessor('stopwords')
      ? array_flip($this->index->getProcessor('stopwords')->getConfiguration()['stopwords'] ?? [])
      : [];
    [$rules] = Synonyms::parse($this->configuration['synonyms']);
    foreach ($rules as [$triggers, $texts]) {
      $phrases = [];
      foreach ($texts as $text) {
        $words = array_values(array_filter($this->splitText($text), fn (string $word) => !isset($stopwords[$word])));
        if ($words) {
          $phrases[implode(' ', $words)] = $words;
        }
      }
      foreach ($triggers as $trigger) {
        foreach ($this->splitText($trigger) as $word) {
          foreach ($this->getVariants($word) as $variant) {
            $this->synonyms[$variant] = ($this->synonyms[$variant] ?? []) + $phrases;
          }
        }
      }
    }
    return $this->synonyms;
  }

  /**
   * Splits a synonym text into words the way the index sees them.
   *
   * @return string[]
   *   Folded words of at least three characters.
   */
  protected function splitText(string $text): array {
    if ($this->index->isValidProcessor('transliteration')) {
      /** @var \Drupal\search_api\Plugin\search_api\processor\Transliteration $transliteration */
      $transliteration = $this->index->getProcessor('transliteration');
      $text = $transliteration->getTransliterator()->transliterate($text, $transliteration->getLangcode());
    }
    $ignored = $this->index->isValidProcessor('tokenizer')
      ? (string) ($this->index->getProcessor('tokenizer')->getConfiguration()['ignored'] ?? '')
      : '';
    $text = str_replace(mb_str_split($ignored), '', PolishDictionary::fold($text));
    return array_values(array_filter(
      preg_split('/[^\p{L}\p{N}]+/u', $text, -1, PREG_SPLIT_NO_EMPTY),
      fn (string $word) => mb_strlen($word) >= 3,
    ));
  }

  /**
   * Returns the search key for one word of a synonym phrase.
   */
  protected function buildKey(string $word): array|string {
    $variants = $this->getVariants($word);
    return count($variants) > 1 ? ['#conjunction' => 'OR', ...$variants] : $word;
  }

  /**
   * {@inheritdoc}
   */
  public function preprocessSearchQuery(QueryInterface $query) {
    if ($this->configuration['ignore_unknown_words']) {
      $keys = &$query->getKeys();
      if (is_array($keys)) {
        $this->dropUnknownWords($keys);
      }
    }
    parent::preprocessSearchQuery($query);
  }

  /**
   * Removes words that would make a query requiring all words return nothing.
   *
   * Negated groups are left alone, as are groups without any known word.
   *
   * @param array $keys
   *   Parsed search keys, before lemmas are added.
   */
  protected function dropUnknownWords(array &$keys): void {
    if (!empty($keys['#negation'])) {
      return;
    }
    $all_required = ($keys['#conjunction'] ?? 'AND') === 'AND';
    $found = FALSE;
    $changes = [];
    foreach ($keys as $key => &$value) {
      if (!Element::child($key)) {
        continue;
      }
      if (is_array($value)) {
        $this->dropUnknownWords($value);
      }
      elseif ($all_required) {
        $words = array_filter(explode(' ', $value), 'strlen');
        // A word with synonyms is known even if it is not indexed itself.
        $known = array_filter($words, function (string $word): bool {
          $variants = $this->getVariants($word);
          return $this->getPhrases($variants) || $this->indexedWords->contains($this->index, $variants);
        });
        $found = $found || $known;
        if (count($known) < count($words)) {
          $changes[$key] = implode(' ', $known);
        }
      }
    }
    unset($value);
    if (!$found) {
      return;
    }
    foreach ($changes as $key => $value) {
      if ($value === '') {
        unset($keys[$key]);
      }
      else {
        $keys[$key] = $value;
      }
    }
  }

  /**
   * Returns a word together with its lemmas.
   *
   * @return string[]
   *   The distinct forms, the word itself first.
   */
  protected function getVariants(string $word): array {
    return array_values(array_unique([$word, ...$this->dictionary->getLemmas($word)]));
  }

  /**
   * {@inheritdoc}
   */
  protected function testType($type) {
    return $this->getDataTypeHelper()->isTextType($type);
  }

  /**
   * {@inheritdoc}
   */
  protected function processFieldValue(&$value, $type) {
    if (!is_string($value) || $value === '') {
      return;
    }
    $tokens = [];
    foreach (explode(' ', $value) as $word) {
      if ($word === '') {
        continue;
      }
      $tokens[] = Utility::createTextToken($word);
      foreach ($this->dictionary->getLemmas($word) as $lemma) {
        if ($lemma !== $word) {
          $tokens[] = Utility::createTextToken($lemma, 0.5);
        }
      }
    }
    if (count($tokens) > 1) {
      $value = $tokens;
    }
  }

  /**
   * {@inheritdoc}
   */
  protected function processKey(&$value) {
    if (!is_string($value) || $value === '') {
      return;
    }
    $groups = [];
    foreach (explode(' ', $value) as $word) {
      if ($word === '') {
        continue;
      }
      $alternatives = $this->getVariants($word);
      foreach ($this->getPhrases($alternatives) as $phrase) {
        $alternatives[] = count($phrase) === 1
          ? $this->buildKey($phrase[0])
          : ['#conjunction' => 'AND', ...array_map($this->buildKey(...), $phrase)];
      }
      $groups[] = count($alternatives) > 1
        ? ['#conjunction' => 'OR', ...$alternatives]
        : $word;
    }
    if ($groups) {
      $value = count($groups) === 1 ? $groups[0] : ['#conjunction' => 'AND', ...$groups];
    }
  }

  /**
   * {@inheritdoc}
   */
  protected function processConditionValue(&$value) {}

}
