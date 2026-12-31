<?php

declare(strict_types=1);

namespace Drupal\search_api_polish\Dictionary;

/**
 * Looks up folded Polish words in independently compressed PoliMorf blocks.
 */
final class PolishDictionary {

  private const MAX_BLOCKS = 64;
  private const MAX_WORDS = 20000;

  /**
   * Open file with a validated index.
   *
   * @var resource|null
   */
  private $file;

  /**
   * First word, absolute byte offset and compressed size of each block.
   *
   * @var array<int, array{string, int, int}>
   */
  private array $index = [];

  /**
   * Cached blocks keyed by block number.
   *
   * @var array<int, array<string, string>>
   */
  private array $blocks = [];

  /**
   * Cached lookups including misses.
   *
   * @var array<string, string[]>
   */
  private array $words = [];

  /**
   * Constructs a dictionary with lazy file access.
   */
  public function __construct(
    private readonly string $path = __DIR__ . '/../../resources/dictionary/pl.slownik',
  ) {}

  /**
   * Folds a word the way the dictionary keys are folded.
   */
  public static function fold(string $word): string {
    return strtr(mb_strtolower($word), [
      'ą' => 'a',
      'ć' => 'c',
      'ę' => 'e',
      'ł' => 'l',
      'ń' => 'n',
      'ó' => 'o',
      'ś' => 's',
      'ź' => 'z',
      'ż' => 'z',
    ]);
  }

  /**
   * Returns alternative base forms for a lowercase, transliterated word.
   *
   * @return string[]
   *   Lemmas, or an empty list for unknown or unambiguous base forms.
   */
  public function getLemmas(string $word): array {
    if (isset($this->words[$word])) {
      return $this->words[$word];
    }
    if (count($this->words) >= self::MAX_WORDS) {
      $this->words = [];
    }
    $this->open();
    $low = 0;
    $high = count($this->index);
    while ($low < $high) {
      $middle = ($low + $high) >> 1;
      if (strcmp($this->index[$middle][0], $word) <= 0) {
        $low = $middle + 1;
      }
      else {
        $high = $middle;
      }
    }

    $rules = $low ? ($this->block($low - 1)[$word] ?? NULL) : NULL;
    $lemmas = [];
    if ($rules !== NULL) {
      foreach (explode(',', $rules) as $rule) {
        $digits = strspn($rule, '0123456789');
        $remove = (int) substr($rule, 0, $digits);
        $lemmas[] = substr($word, 0, strlen($word) - $remove) . substr($rule, $digits);
      }
    }
    return $this->words[$word] = $lemmas;
  }

  /**
   * Publishes the file handle only after the entire index has been read.
   */
  private function open(): void {
    if ($this->file !== NULL) {
      return;
    }
    $file = @fopen($this->path, 'rb');
    if (!$file) {
      throw new \RuntimeException("Cannot open dictionary {$this->path}.");
    }
    $header = fread($file, 10);
    if (strlen($header) !== 10 || !str_starts_with($header, "SLPL1\n")) {
      throw new \RuntimeException('Invalid Polish dictionary header.');
    }
    $length = unpack('V', $header, 6)[1];
    $data = $this->decompress($file, $length);
    $index = [];
    foreach (explode("\n", rtrim($data, "\n")) as $line) {
      $parts = explode("\t", $line);
      if (count($parts) !== 3 || !ctype_digit($parts[1]) || !ctype_digit($parts[2])) {
        throw new \RuntimeException('Invalid Polish dictionary index.');
      }
      $index[] = [$parts[0], 10 + $length + (int) $parts[1], (int) $parts[2]];
    }
    $this->index = $index;
    $this->file = $file;
  }

  /**
   * Loads the rules for one block, evicting the oldest block if necessary.
   */
  private function block(int $number): array {
    if (isset($this->blocks[$number])) {
      return $this->blocks[$number];
    }
    [, $offset, $length] = $this->index[$number];
    if (fseek($this->file, $offset) !== 0) {
      throw new \RuntimeException('Cannot seek to dictionary block.');
    }
    $data = $this->decompress($this->file, $length);
    $block = [];
    foreach (explode("\n", rtrim($data, "\n")) as $line) {
      if (!str_contains($line, "\t")) {
        throw new \RuntimeException('Invalid Polish dictionary entry.');
      }
      [$word, $rules] = explode("\t", $line, 2);
      $block[$word] = $rules;
    }
    if (count($this->blocks) >= self::MAX_BLOCKS) {
      unset($this->blocks[array_key_first($this->blocks)]);
    }
    return $this->blocks[$number] = $block;
  }

  /**
   * Reads one complete compressed section.
   *
   * @param resource $file
   *   The open dictionary.
   * @param int $length
   *   The number of bytes to read.
   */
  private function decompress($file, int $length): string {
    $data = stream_get_contents($file, $length);
    if (!$data || strlen($data) !== $length || ($decoded = @gzuncompress($data)) === FALSE) {
      throw new \RuntimeException('Invalid or truncated Polish dictionary section.');
    }
    return $decoded;
  }

}
