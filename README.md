# Search API Polish

Polish inflection for Search API: a search for “pies” also finds “psem” and
“psa”. The module uses a bundled PoliMorf dictionary, so it needs no Solr, no
separate search service and no external API.

## Requirements

- Drupal 11
- Search API 1.43 or later in the 1.x series
- PHP with zlib and mbstring

## Installation

Install the module with Composer and enable it, together with a backend such as
Search API Database.

## Configuration

1. Add a full-text field to an index.
2. On the index's "Processors" tab enable Ignore case, Transliteration,
   Tokenizer and Polish lemmatizer. Run the lemmatizer after the other three,
   both at indexing and at query time.
3. Enable Highlight to get excerpts with inflected words marked.
4. Reindex.

The original word keeps its weight and lemmas get half of it, so documents with
the exact form rank higher. Filter values are not changed.

## Synonyms

The processor setting "Synonyms" takes one rule per line: words people search
for, `=>`, phrases used on the site. Lines starting with `#` are comments.

```text
rentgen, prześwietlenie => RTG, badania radiologiczne
psychiatryk => szpital psychiatryczny
```

A search for any form of a word on the left also finds the phrases on the right.
All words of a phrase have to be present. The words go through the same
transliteration as the index, so rules may use other alphabets.

## Ignoring unknown words

The setting "Ignore unknown search words" is off by default. When on, a query
that requires all words skips those for which neither the word nor its lemmas
are indexed and which have no synonyms, provided that at least one other word
is found. Negated and OR groups are not changed. This needs Search API Database;
other backends keep every word. The check covers the whole index, ignoring
access, language, filters and the searched fields.

## Dictionary

`resources/dictionary/pl.slownik` is third-party data in a compact form,
generated from [PoliMorf](https://download.sgjp.pl/morfeusz/current/).

- Authors: see the copyright lines in
  [LICENSE.txt](resources/dictionary/LICENSE.txt).
- License: 2-clause BSD, the same file.
- Source snapshot and checksums:
  [SOURCE.txt](resources/dictionary/SOURCE.txt).
- Changes: forms and lemmas are lower-cased and stripped of diacritics, and
  gerunds are reduced to their own nominative instead of the verb.

To rebuild it with Bun and GNU sort, run
`bun tools/build-dictionary.ts polimorf-YYYYMMDD.tab.gz`, then reindex.

## Tests

From a Drupal project with `drupal/core-dev` and `drupal/coder`, with the module
path adjusted to your installation:

```sh
module=web/modules/contrib/search_api_polish
SIMPLETEST_DB=sqlite://localhost//tmp/test.sqlite \
  vendor/bin/phpunit -c web/core "$module/tests"
vendor/bin/phpcs --standard=Drupal,DrupalPractice \
  "$module/src" "$module/tests" "$module/config"
```
