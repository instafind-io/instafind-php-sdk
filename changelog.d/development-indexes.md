### Added

- Development indexes: `IntegrationApi::ensureDevelopmentIndex()` finds or creates a developer's or a staging server's index of a website by name and language, with the setup of the production index; `developmentIndexes()`, `refreshDevelopmentIndex()` (copies production's setup again) and `deleteDevelopmentIndex()`. They need a development key (`ifd_…`). `ensureDevelopmentIndex()` waits by itself while another request creates the same index.
- `SearchIndex::environment()`, `isDevelopment()` and `development()` (`DevelopmentInfo`: development name, base index, expiry, product count and limit); `KeyInfo::environment()` and `isDevelopment()`.
- `DevelopmentIndexLimitException` (`limit()`, `devNames()`, `existing()`), `SchemaChangedException` (`differences()`) and `ProductLimitReachedException` (`limit()`, `stored()`), thrown for the API's `development_index_limit_reached`, `schema_changed` and `product_limit_reached`.
- `Testing\InMemoryInstafind`: a stateful in-memory Instafind as a `Transport`, for an application's tests without network or key. It answers development indexes, fields, product writes and deletes, stored products and their ids, and public search.
