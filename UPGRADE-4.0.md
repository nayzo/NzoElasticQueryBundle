Upgrade from 3.x to 4.0
======================

Version 4 requires PHP 8.1 or later, Symfony 6.4, 7.4 or 8, and FOSElasticaBundle 7.2 or later in the 7.x series. FOSElasticaBundle 7.2 uses Elastica 8 or 9. Plan the Elasticsearch upgrade as well if you are still running Elasticsearch 7. If the application cannot meet these requirements, stay on `nzo/elastic-query-bundle:^3.1`.

Configure each searchable index
------------------------------

Add `allowed_fields` to `nzo_elastic_query` before deploying. List only the fields that callers should be able to filter and sort on:

```yaml
nzo_elastic_query:
    allowed_fields:
        public_catalog: [title, status]
```

`public_catalog` must be the key under `fos_elastica.indexes`, not necessarily the name in Elasticsearch. The index must configure a persistence model, a finder and `Nzo\ElasticQueryBundle\Repository\SearchRepository` (or a subclass). Keep one searchable index per model. `elastic_index_prefix` no longer exists: use FOSElastica's `index_name` if you need a prefixed physical name. The bundle does not infer index names from PHP class names or inspect Doctrine metadata anymore.

The bundle class is `Nzo\ElasticQueryBundle\NzoElasticQueryBundle`; update any manual registration copied from the old README.

Review search input and errors
------------------------------

- `search()` accepts a JSON string, an array or a `stdClass`, and a model FQCN. Pass positive integers for page and limit, or `null` to use the defaults. Validate query-string parameters in the controller before passing them in.
- Only an explicitly empty `search` object matches all documents. Use `{}` in JSON and `[]` or `new \stdClass()` in PHP. The bundle no longer rewrites `null`, strings or non-empty search lists to an empty search.
- Each condition requires exactly one operator and a field. Use `isnull` instead of `match: null` or `notmatch: null`. Wildcards must be strings. If you need `*suffix` or `?prefix`, explicitly enable `allow_leading_wildcards` after considering the cost.
- Text sorts require a mapped and sortable `.sort` field. Nested queries and sorts use the actual `nested` paths from the Elasticsearch mapping. Nested `notmatch`, `notin` and `isnull: true` exclude documents with a matching nested value, not just one nested object.
- Validation errors are HTTP 400 exceptions with a readable message, no longer JSON-encoded violations in the exception message. Elasticsearch and configuration failures are not converted into HTTP 400. Configure an application error responder if clients expect a particular JSON format.
- Any non-empty access options must include a non-blank `role`. Protected calls without an authorization checker are denied. Check that your application's security integration is enabled for every protected search.

Check limits and result handling
--------------------------------

The existing defaults for page and page size are unchanged. The default page size must now be at most `items_max_limit`. Requests are also limited by `max_query_bytes`, a bounded number and depth of conditions and groups, and the result window. The bundle clips the last reachable page and rejects pages that start outside the window. Within the window, a page beyond the available hits returns an empty list, including when `show_score` is enabled.

The return keys `items`, `totalItems` and `totalPages` are unchanged. `totalPages` now only counts pages within the window, while `totalItems` is the total matching hits reported by Elasticsearch. Scores are assigned only when present.

Update integrations that extend the bundle
------------------------------------------

Use the `ElasticQuerySearch` class for autowiring or the existing private service ID `nzo.elastic_query.search`. Its constructor has changed; let Symfony construct it. The other `nzo.elastic_query.*` service IDs and `nzo_elastic_index.*` parameters, compiler pass, extension and YAML service file were internal and have been removed. The previous schema and query validators shared mutable errors; validation is now performed per search.

If you override `SearchRepository::executeSearch()`, update it to accept `(array $query, int $offset, int $limit, bool $showScore): array` and return `items` and `totalItems`. Pagination is handled by the search service.
