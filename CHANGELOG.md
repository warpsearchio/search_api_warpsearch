# Changelog

## 1.0.0-alpha1 (unreleased)

- WarpSearch backend for Search API: declared collection schema, indexing, search with conditions, sorts and paging,
  Facets support (AND and OR facets, missing values), highlighted excerpts, language filtering.
- Server schema tab and Drush commands `search-api-warpsearch:schema`, `:apply-schema` and `:status`.
- Clearing an index falls back to deleting by id where the engine has no delete by query.
- Tested against the WarpSearch API: schema (all analyzer presets), indexing, keyword search across fields,
  conditions, sorts, OR facets with missing values, excerpts, deletion and clearing.
