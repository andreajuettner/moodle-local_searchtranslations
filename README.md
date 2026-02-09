# Multilingual Search for Moodle with filter_translations

Make Moodle's Global Search work in **all languages** when using [filter_translations](https://github.com/andrewhancox/moodle-filter_translations).

## The Problem

Moodle's Global Search (both `simpledb` and Solr) only indexes the raw database content — typically English. When you use `filter_translations` to provide multilingual content, searching for "Seepferdchen" (German for "Seahorse") returns zero results, even though the translation exists.

This is a **known limitation** — the filter_translations developer confirms that Global Search integration has not been implemented yet.

Additionally, Moodle's `search/classes/document.php` returns `FORMAT_PLAIN` for search results, which causes `format_text()` to skip **all** filters. This means search result titles and content are always displayed in the source language, regardless of the user's language preference.

## The Solution

This repository contains three components that work together:

### 1. `local_searchtranslations` — Search Index Enrichment Plugin

Enriches the search index with translations from `filter_translations` so that searches work in **all languages**.

**How it works:**
1. Loads all translations from the `filter_translations` table
2. For each entry in `search_simpledb_index`, computes MD5 hashes of `title` and `content`
3. Looks up matching translations in all languages
4. Appends translation text to the `description1` field with a `[searchtranslations]` marker

**Install to:** `local/searchtranslations/`

### 2. `search_simpledbranked` — Relevance-Ranked Search Engine (PostgreSQL)

Extends Moodle's `simpledb` search engine with **relevance-based ranking** using PostgreSQL's `ts_rank()`.

Without this, simpledb returns results ordered by document ID — a title match for "Seahorse" ranks the same as a passing mention in a course description. With ranking:

| Weight | Field | Score |
|--------|-------|-------|
| A (1.0) | title | Highest priority |
| B (0.4) | content | Medium priority |
| C (0.2) | description1 | Lower priority (translations live here) |
| D (0.1) | description2 | Lowest priority |

**Requires:** PostgreSQL (falls back to standard simpledb on MySQL/MariaDB)

**Install to:** `search/engine/simpledbranked/`

### 3. Theme Renderer Override — Translated Search Results Display

A theme renderer override that:
1. Applies `format_string()` to search result titles and content, enabling filter_translations to translate them into the user's current language
2. Strips the `[searchtranslations]` enrichment marker from displayed results

**Install to:** `theme/YOURTHEME/classes/output/core_search_renderer.php`

> **Important:** The renderer must use the **namespaced class pattern** (`theme_YOURTHEME\output\core_search_renderer`), not the legacy pattern. Moodle 4.5+ checks namespaced classes first and finds the core renderer before reaching legacy overrides. See the example in `theme_renderer_example/`.

## Installation

### Prerequisites

- Moodle 4.5+ (tested on 5.1.1)
- [filter_translations](https://github.com/andrewhancox/moodle-filter_translations) installed and configured
- PostgreSQL recommended (for ranked search; MySQL works but without relevance ranking)

### Step 1: Install the enrichment plugin

```bash
cp -r local_searchtranslations /path/to/moodle/local/searchtranslations
```

Run the Moodle upgrade:
```bash
php admin/cli/upgrade.php --non-interactive
```

### Step 2: Install the ranked search engine (optional, PostgreSQL only)

```bash
cp -r search_simpledbranked /path/to/moodle/search/engine/simpledbranked
```

Run the Moodle upgrade:
```bash
php admin/cli/upgrade.php --non-interactive
```

Then switch the search engine in **Site Administration → Search → Manage global search**:
- Change "Search engine" to **Simple search (ranked)**

### Step 3: Add the theme renderer override

Copy the example renderer and adjust the namespace for your theme:

```bash
cp theme_renderer_example/core_search_renderer.php /path/to/moodle/theme/YOURTHEME/classes/output/
```

Edit the file and change the namespace:
```php
namespace theme_YOURTHEME\output;  // Change YOURTHEME to your theme name
```

### Step 4: Enrich the search index

```bash
# First run the Moodle indexer (if not already done):
php search/cli/indexer.php --force

# Then enrich with translations:
php local/searchtranslations/cli/enrich.php
```

### Step 5: Purge caches

```bash
php admin/cli/purge_caches.php
```

## Usage

### CLI Commands

```bash
# Enrich the search index with translations:
php local/searchtranslations/cli/enrich.php

# Reset enrichment and re-enrich:
php local/searchtranslations/cli/enrich.php --reset
```

### Scheduled Task

The plugin registers a scheduled task that runs every 6 hours to enrich new/updated index entries. Configure in **Site Administration → Server → Scheduled tasks**.

### After a Search Index Rebuild

If you run `php search/cli/indexer.php --force`, the enrichment data is overwritten. Run `enrich.php` again afterwards (or wait for the scheduled task).

## Recommended Moodle Settings

```
Site Administration → Search → Manage global search:
  Search engine: Simple search (ranked)   [or "Simple search" without ranking plugin]
  Search all available courses: Yes
  Enable search area categories: Yes
  Default search category: All
  Maximum top results: 0                  [disable "Best results" section]
```

## How It Works — Technical Details

### Index Enrichment

The enrichment task:
1. Queries all records from `search_simpledb_index`
2. For each record, computes `md5(title)` and `md5(content)`
3. Looks up these hashes in the `filter_translations` table
4. Collects all `substitutetext` values (all languages)
5. Appends them to `description1` after a `[searchtranslations]` marker:
   ```
   Original description1 text [searchtranslations] Riesen-Seefächer Abanico de mar gigante Éventail de mer géant ...
   ```
6. The marker prevents double-enrichment on subsequent runs

### Relevance Ranking (PostgreSQL)

The ranked engine uses PostgreSQL's full-text search capabilities:
```sql
SELECT *,
    ts_rank(
        setweight(to_tsvector('simple', COALESCE(title, '')), 'A') ||
        setweight(to_tsvector('simple', COALESCE(content, '')), 'B') ||
        setweight(to_tsvector('simple', COALESCE(description1, '')), 'C') ||
        setweight(to_tsvector('simple', COALESCE(description2, '')), 'D'),
        plainto_tsquery('simple', ?)
    ) AS relevance
FROM search_simpledb_index
WHERE ...
ORDER BY relevance DESC, modified DESC
```

This ensures that a course titled "Seahorse" ranks higher than one that merely mentions seahorses in passing.

### Theme Renderer Override

The core issue: `search/classes/document.php:457` returns `FORMAT_PLAIN`, causing `format_text()` to skip all Moodle filters (including filter_translations). The renderer override:

1. Calls `html_entity_decode()` on the title to reverse `FORMAT_PLAIN`'s `htmlspecialchars()`
2. Applies `format_string()` which runs all filters (filter_translations translates it)
3. Strips the `[searchtranslations]` marker from description fields before display

**Why namespaced?** Moodle's `theme_overridden_renderer_factory` checks class names in this order:
1. `theme_YOURTHEME\output\core_search_renderer` ← Modern/namespaced (checked first)
2. `\core_search\output\renderer` ← Core (stops here if #1 not found)
3. `theme_YOURTHEME_core_search_renderer` ← Legacy (never reached for namespaced core renderers)

## Known Limitations

- **After Moodle upgrade:** If `lib/weblib.php` is overwritten, you must re-add the HTML Purifier fix for filter_translations (`$def->addAttribute('span', 'data-translationhash', 'CDATA')`). See [filter_translations issue #161](https://github.com/andrewhancox/moodle-filter_translations/issues/161).
- **After search index rebuild:** Run `enrich.php` again (or wait for the scheduled task).
- **MySQL/MariaDB:** The ranked search engine falls back to standard simpledb behavior (no relevance ranking).
- **Large installations:** The enrichment loads all translations into memory (~5MB for 21k translations). For very large translation databases, the task may need to be batched.

## Related Issues

- [filter_translations #161](https://github.com/andrewhancox/moodle-filter_translations/issues/161) — HTML Purifier removes `data-translationhash`
- Moodle Core: `FORMAT_PLAIN` in `search/classes/document.php` skips all text filters for search results

## Disclaimer

> **This plugin is in early development and has not been extensively tested across different Moodle configurations.**
>
> **Do NOT install on production sites without thorough testing.**
>
> Please deploy and test in a **development or staging environment** first. Verify that:
> - Search results are correct and complete in all your languages
> - The enrichment task runs without errors
> - The scheduled task does not cause performance issues on your setup
> - Search result display works correctly with your theme
>
> Only after confirming everything works as expected in your environment should you consider deploying to production. **Use at your own risk.**
>
> Bug reports and contributions are welcome via GitHub Issues and Pull Requests.

## License

GNU GPL v3 or later — http://www.gnu.org/copyleft/gpl.html

## Contributing

Bug reports, feature requests, and pull requests are welcome. Please test any changes in a development environment before submitting.
