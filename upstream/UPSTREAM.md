# Upstream Vendored Files

The following files in this directory are copied verbatim from [`openfunltd/pcc.g0v.ronny.tw`](https://github.com/openfunltd/pcc.g0v.ronny.tw):

- `Parser.php` (`webdata/models/Parser.php`)
- `Entity.php` (`webdata/models/Entity.php`)
- `EntityData.php` (`webdata/models/EntityData.php`)

- **Upstream commit**: `556eb59` (2026-12-24)
- **Upstream license**: BSD License (per upstream `README.md`: 「後端 API 程式碼以 BSD License 開放授權」)
- **Notes**: Kept unmodified so future upstream parser fixes can be synced cleanly. `scripts/probe_lib.php` implements its own non-interactive unpublish link extractor instead of calling `Parser::parse_list_np()` (which calls `readline()` on unknown href patterns).
