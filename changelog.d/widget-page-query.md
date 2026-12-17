### Added

- `Widget\PageQuery` reads and writes a page address the way the Instafind
  widget does: a filter with several values repeats its name
  (`brand=Asics&brand=Nike`), which PHP's `$_GET` cuts down to the last value.
  Servers that render the widget's results read the raw query string with
  `PageQuery::fromString()` and build their page and sort links with
  `with()` / `toString()`. It also reads `brand[]=` and `brand[0]=`, and
  drops empty and repeated values.
