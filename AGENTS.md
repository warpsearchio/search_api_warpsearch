# search_api_warpsearch

Drupal Search API backend for WarpSearch (public: warpsearchio/search_api_warpsearch, branch `main`).
See [README.md](README.md). Behavior follows the connector contract `connector-shared/SPEC.md` in the WarpSearch
workspace, with one difference: fields are declared in the collection schema (named `{prefix}{index}_{field}`)
instead of typed by suffix.

- Code: `src/Plugin/search_api/backend/WarpSearchBackend.php` (backend), `src/Client` (HTTP), `src/Schema`
  (names, schema, documents), `src/Query` (query translation, facets, highlighting).
- Checks, from a Drupal 11 site with this module in `web/modules/custom` and `drupal/core-dev`, `drupal/facets`
  installed: `phpcs --standard=Drupal,DrupalPractice`, `phpstan -c phpstan.neon`, and
  `SIMPLETEST_DB=sqlite://localhost/:memory: phpunit -c web/core <module>/tests`. CI runs the same.
- Live test: `LiveWarpSearchTest` with `WARPSEARCH_TEST_KEY`, `WARPSEARCH_TEST_COLLECTION` (and optionally
  `WARPSEARCH_TEST_EDITOR_KEY`, `WARPSEARCH_TEST_ENDPOINT`), for example against the local stack.
- Public repo: no Linear issue IDs, internal names or AI mentions in code, commits or PRs. Never name or credit an AI
  tool in commits (no `Co-Authored-By` trailers).
- Releases (tags, drupal.org) only with approval.
