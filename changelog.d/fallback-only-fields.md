### Added

- Search behaviours carry `fallback_only`: a searchable field with it is
  searched only when the other searchable fields find nothing, on whole words
  without typos. Description fields have it by default. `SearchBehaviors`
  gains `fallbackOnlyFields()`, `isFallbackOnly()` and `longTextFields()`
  (the description fields, matched on whole words without typos), and the README explains
  how to change it with `putSearchBehaviors()`.
- `InMemoryInstafind` reads and replaces search behaviours, starting from the
  field types' defaults.

### Changed

- `InMemoryInstafind` search follows the search behaviours, as Instafind does:
  fields that are not searchable (URLs, images, prices, numbers by default) no
  longer match the search text, and `fallback_only` fields, descriptions by
  default, match only when nothing else does, on whole words.
