# Search API WarpSearch

[WarpSearch](https://warpsearch.io/) is a serverless search service. This module is a backend for the Drupal
[Search API](https://www.drupal.org/project/search_api): any Search API index (content, products, taxonomy terms,
users, files) is stored in a WarpSearch collection and searched there. Views, Facets and the rest of the Search API
ecosystem work as with any other backend. You do not run a search server.

## Features

- Full-text search across fields, with Search API field boosts (BM25F over the searched fields: all words must
  match, in any of the fields), phrases, negation and nested key groups
- Filters on every field type: equality, `IN`, ranges, `BETWEEN`, empty and not empty
- Sorting by relevance, text, keyword, number and date, and paging
- [Facets](https://www.drupal.org/project/facets) support, including OR facets that keep counting their other values
- Highlighted excerpts of the matched words (WarpSearch highlighting, rendered safely)
- Language-aware: each translation is its own document; searches are limited to the query's languages
- A declared collection schema: each index field becomes a named, typed WarpSearch field with the text analyzer you
  choose (English stemming, French, German, Hebrew, Japanese, and more)
- Several indexes, and several sites, can share one collection
- Retries with backoff on rate limits and temporary errors, batched writes, and searches that degrade to an empty
  result (with a log entry) instead of an error page

## Requirements

- Drupal 10.3 or 11, PHP 8.1 or later
- [Search API](https://www.drupal.org/project/search_api) 1.36 or later
- A [WarpSearch](https://warpsearch.io/) account. The free plan is enough to start.

## Set up WarpSearch

The module never creates or deletes collections. In the [WarpSearch console](https://warpsearch.io/console/):

1. Create a collection, for example `mysite_prod`. Leave the mapping empty.
2. Create an API key with the **writer** role. The site uses it to index and search.
3. Have a key with the **editor** role at hand (yours, for example). It is needed once, to add the index fields to
   the collection schema, and again whenever you add fields to an index. The module does not store it.

Use one collection per site and environment.

## Install and configure

```bash
composer require drupal/search_api_warpsearch
drush en search_api_warpsearch
```

1. Go to **Configuration > Search and metadata > Search API** and add a server. Choose the **WarpSearch** backend,
   enter the collection name and the writer key, and choose the text analysis for your content's language.
2. Add an index on that server (or move an existing one), and add its fields as usual.
3. Open the server's **WarpSearch schema** tab. It lists each index with its schema status. Enter the editor key and
   press **Apply schema**. You can also copy the schema document from that page into the console, or run:

   ```bash
   WARPSEARCH_EDITOR_KEY=ws_live_... drush search-api-warpsearch:apply-schema my_server
   ```

4. Index the content (**Index now** on the index page, cron, or `drush search-api:index`).

If the server's own key has the editor role, the schema is applied automatically when an index is saved; this is
convenient for development, but a writer key is the safer choice on a live site.

### Keep the key out of exported configuration

The API key is part of the server's configuration. To keep it out of `config/sync`, either:

- install the [Key](https://www.drupal.org/project/key) module and choose a key in the server form, or
- override it in `settings.php`:

  ```php
  $config['search_api.server.my_server']['backend_config']['api_key'] = getenv('WARPSEARCH_API_KEY');
  ```

## How content is stored

Each index field becomes a collection field named `{prefix}{index id}_{field id}`, for example `content_title` for
the field `title` of the index `content`. Fields are multi-valued. Search API types map to WarpSearch types:

| Search API | WarpSearch |
| --- | --- |
| Fulltext | `text` with the server's analyzer, plus a single-valued `string` field `..._sort` for sorting |
| String | `string` (a set: sorted, deduplicated) |
| Integer | `int` (64-bit) |
| Decimal | `double` |
| Date | `date` (sent as ISO 8601 in UTC) |
| Boolean | `boolean` |

Every document also carries the WarpSearch connector fields: `ws_source_s` (`drupal`), `ws_store_s` (the prefix and
index id), `ws_type_s` (the datasource), `ws_key_s` (the Search API item id) and `ws_culture_s` (the language, or
`inv` for language-neutral items). The document id is `{ws_store_s}:{item id}`. Searches and deletes are always
scoped to `ws_store_s`, so an index never touches other content in the collection. These fields keep their
WarpSearch suffixes and are declared in the schema too (single-valued `string`), so indexing does not depend on the
collection's dynamic templates.

Clearing or removing an index deletes its documents with `_delete_by_query`. Where the WarpSearch engine does not
offer delete by query yet (it answers `unsupported_feature`), the module lists the matching ids, one page of
"Results per search" at a time, and deletes them by id: clearing a large index then takes one search and one write
request per page.

### Changing fields

- **Adding** a field: save the index, apply the schema (the status shows the missing fields), and let the items be
  reindexed. Saving an index with new or changed fields marks all its items for reindexing.
- **Changing** a field's type, or the server's text analysis, is refused by WarpSearch for fields that already exist
  (the schema tab shows them as incompatible). Use a new collection, or rename the field, and reindex.
- **Removing** a field leaves it in the collection schema; documents written afterwards no longer have it.

## Plan limits

The advanced server settings clamp requests to your plan's limits. The defaults fit the free plan: 100 documents per
write request, 50 results per search, 5 facets per search (more facets are left out with a warning in the results),
100 values per facet.

## Local development

Plain HTTP API URLs (a local WarpSearch stack) are refused unless `settings.php` has:

```php
$settings['search_api_warpsearch_allow_http'] = TRUE;
```

## Tests

Unit and kernel tests run with Drupal's PHPUnit setup:

```bash
SIMPLETEST_DB=sqlite://localhost/:memory: vendor/bin/phpunit -c web/core web/modules/contrib/search_api_warpsearch
```

The kernel tests use an in-memory WarpSearch API. `LiveWarpSearchTest` runs against a real collection when
`WARPSEARCH_TEST_KEY` (writer) and `WARPSEARCH_TEST_COLLECTION` are set; optional: `WARPSEARCH_TEST_EDITOR_KEY` and
`WARPSEARCH_TEST_ENDPOINT`. Use a collection that holds nothing else: each run adds its own fields to the schema
and deletes its documents at the end.

## Known limitations

- No autocomplete (`search_api_autocomplete`) and no "more like this" yet.
- Facets on full-text fields are not supported; index the field as a string for faceting.
- Facets with a minimum count of 0 list only values that have results (a warning says so).
- A "Results per search" limit lower than a View's page size returns fewer results, with a warning.
- One text analyzer per server. For several languages with different analyzers, use one server (and collection, or
  prefix) per language, or the `multilingual` analyzer.

## License

GPL-2.0-or-later. See [LICENSE](LICENSE).
