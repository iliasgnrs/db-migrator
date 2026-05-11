# 🗄️ DB Migrator

> **v1.5** — Staggered MySQL Dump Importer for large databases

**Author:** [Ilias Giannaros](https://gnrs.gr/)
**License:** GPL v2+

---

## Overview

**DB Migrator** is a standalone PHP script designed to import large MySQL dump files (`.sql`, `.sql.gz`, `.csv`) through web servers with strict execution time and memory limits. It processes dump files in small, staggered sessions — each session executes within PHP's `max_execution_time`, making it possible to import multi-gigabyte databases in a shared hosting environment where command-line tools like `mysql` or `source` are unavailable.

---

## Features

- **Staggered Import** — Splits large SQL files across multiple PHP execution sessions to bypass runtime limits
- **Performance Profiles** — Auto-detects server capabilities (`low`/`medium`/`high`/`ultra`) or manual override
- **GZip Support** — Handles `.sql.gz` compressed dumps without manual decompression
- **CSV Import** — Import CSV files into MySQL tables with configurable delimiter and escaping
- **Modern GUI** — Clean, responsive interface with CSS Grid/Flexbox, dark mode support, and drag-and-drop upload
- **AJAX Auto-Refresh** — Real-time progress updates, throughput, and ETA during import
- **Progress Dashboard** — Visual progress bar, line/query/byte counters, throughput display
- **Plugin Architecture** — Extensible via action hooks (`do_action`/`add_action`) for custom functionality
- **PHP 8+ Ready** — Fully compatible with PHP 7.4 through 8.x, with strict types and proper input validation
- **No Dependencies** — Self-contained single-file application; no Composer, no external libraries

---

## Requirements

| Requirement | Details |
|-------------|---------|
| **Web Server** | Apache, Nginx, or any server supporting PHP |
| **PHP** | 7.4 or higher (8.x fully supported) |
| **Database** | MySQL 5.x / 8.x or MariaDB |
| **PHP Extensions** | `mysqli`, `json` (bundled with PHP), `zlib` for `.gz` files |
| **Browser** | Any modern browser (Chrome, Firefox, Edge, Safari) |

---

## Installation

1. **Download** the [`db_migrator.php`](db_migrator.php) script

2. **Configure** database credentials by editing the config section at the top of `db_migrator.php`:

   ```php
   $db_server   = 'localhost';
   $db_name     = 'your_database_name';
   $db_username = 'your_username';
   $db_password = 'your_password';
   ```

3. **Upload** the script to a web-accessible directory on your server

4. **Upload** your dump files (`.sql`, `.sql.gz`, or `.csv`) to the **same directory** as the script using a file upload method or via the built-in upload form

5. **Access** the script via your browser:

   ```
   https://yourserver.com/path/to/db_migrator.php
   ```

6. **Select** your dump file and click **Start Import**

---

## Usage

### Basic Import

1. Open `db_migrator.php` in your browser
2. Select a dump file from the list (or upload one via drag-and-drop)
3. Configure any options (encoding, CSV settings) in the collapsible config panel
4. Click **"Start Import"**
5. The script will process the dump in sessions, auto-refreshing via AJAX
6. Once complete, **remove the script and dump files from your server**

### Performance Tuning

Adjust the performance profile in the config section:

```php
$performance_profile = 'auto'; // Recommended — auto-detects server capabilities
```

| Profile | Lines/Session | Max Query Lines | Best For |
|---------|:------------:|:---------------:|----------|
| `low` | 3,000 | 300 | Shared hosting, limited resources |
| `medium` | 10,000 | 1,000 | Standard VPS |
| `high` | 30,000 | 2,000 | Dedicated server |
| `ultra` | 100,000 | 5,000 | High-performance environments |

### CSV Import

1. Set `$csv_insert_table` to your target table name
2. Optionally set `$csv_preempty_table = true` to truncate the table before import
3. Configure `$csv_delimiter`, `$csv_add_quotes`, and `$csv_add_slashes` as needed
4. Upload your `.csv` file and start the import

### AJAX Mode

AJAX auto-refresh is enabled by default (`$ajax = true`). If you experience issues, set:

```php
$ajax = false; // Falls back to server redirect-based refresh
```

---

## Configuration Reference

| Variable | Default | Description |
|----------|---------|-------------|
| `$db_server` | `localhost` | MySQL server hostname or IP |
| `$db_name` | `''` | Database name |
| `$db_username` | `''` | Database username |
| `$db_password` | `''` | Database password |
| `$db_encoding` | `'utf8'` | Connection charset |
| `$filename` | `''` | Pre-select a specific dump file (skip file picker) |
| `$ajax` | `true` | Enable AJAX auto-refresh |
| `$performance_profile` | `'auto'` | `auto`, `low`, `medium`, `high`, or `ultra` |
| `$linespersession` | `10000` | Lines processed per session (manual override) |
| `$delaypersession` | `0` | Sleep delay (ms) between sessions |
| `$csv_insert_table` | `''` | Target table for CSV import |
| `$csv_delimiter` | `,` | CSV field delimiter |
| `$max_query_lines` | `1000` | Max lines a single query may span |

---

## Security Notes

> **⚠️ IMPORTANT:** Remove the script and all dump files from your server immediately after the import is complete. Leaving database dumps on a publicly accessible server is a major security risk.

- The script does not enforce user authentication — protect it with `.htaccess` (Apache) or equivalent if needed
- Dump files in the script's directory are listed and accessible; keep sensitive data secure
- Always use HTTPS in production environments

---

## Troubleshooting

| Issue | Solution |
|-------|----------|
| **Script timeout** | Use `'ultra'` profile or decrease `$linespersession` |
| **Memory exhausted** | Reduce chunk size via `DATA_CHUNK_LENGTH` constant |
| **MySQL connection failed** | Verify credentials and that the MySQL server is accessible |
| **GZip file not detected** | Ensure the `zlib` PHP extension is installed |
| **AJAX not working** | Set `$ajax = false` to use redirect-based refresh |
| **CSV import empty** | Verify `$csv_insert_table` is set and delimiter matches |

---

## Plugin Development

DB Migrator supports simple action hooks for extensibility:

```php
// Register a callback
add_action('script_started', function() {
    // Custom logic when import starts
});

add_action('script_finished', function() {
    // Custom logic when import finishes
});

add_action('end_of_body', function() {
    // Inject HTML before closing </body>
});
```

Place plugin files in `/plugins/` directory (auto-discovered on `end_of_body` hook).

---

## Changelog

### v1.5 (2026)
- Complete rewrite with PHP 8+ compatibility
- Performance profiles with auto-detection
- Modern CSS GUI with dark mode support
- AJAX real-time progress with throughput/ETA
- Drag-and-drop file upload
- CSV import support
- Plugin architecture
- Polyfills for PHP 7.x compatibility

---

## License

This project is licensed under the GPL v2+ License — see the script header for details.

---

*Built by [Ilias Giannaros](https://gnrs.gr/)*
