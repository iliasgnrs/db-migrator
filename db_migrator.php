<?php

declare(strict_types=1);

error_reporting(E_ALL);

/**
 * DB Migrator v1.5
 * Staggered MySQL Dump Importer
 *
 * Handles large SQL dump files through web servers with runtime limits.
 * Supports .sql, .gz, and .csv files with automatic session splitting.
 *
 * Author:  Ilias Giannaros
 * Website: https://gnrs.gr/
 * License: GPL v2+
 *
 * Usage:
 *   1. Set database credentials below
 *   2. Drop old tables if your dump lacks "DROP TABLE" statements
 *   3. Place this script and your .sql/.gz/.csv files in a web-accessible directory
 *   4. Access the script via browser and follow the prompts
 *   5. IMPORTANT: Remove script and dump files from the server after import
 */

// ===== DATABASE CONFIGURATION =====

$db_server   = 'localhost';
$db_name     = '';
$db_username = '';
$db_password = '';
$db_connection_charset = 'utf8'; // Must match dump file encoding

// ===== IMPORT SETTINGS =====

$filename           = '';     // Pre-select a specific dump file (skip file picker)
$ajax               = true;   // Enable AJAX auto-refresh during import

// Performance profile: 'auto' detects server capabilities; or set 'low'/'medium'/'high'/'ultra'
$performance_profile = 'auto';

$linespersession    = 10000;  // Lines processed per session (used when profile ≠ 'auto')
$delaypersession    = 0;      // Sleep (ms) between sessions (JS required)
define('DATA_CHUNK_LENGTH', 65536); // Read chunk size in bytes

// ===== CSV SETTINGS =====

$csv_insert_table   = '';     // Target table for CSV imports
$csv_preempty_table = false;  // Clear table before CSV import
$csv_delimiter      = ',';    // CSV field delimiter
$csv_add_quotes     = true;   // Wrap CSV values in quotes
$csv_add_slashes    = true;   // Escape special characters in CSV

// ===== ADVANCED =====

// Lines starting with these strings are treated as comments and skipped
$comment = ['#', '-- ', 'DELIMITER', '/*!'];
// Uncomment to also skip: // '---', 'CREATE DATABASE',

// Pre-queries run at the start of each session
// $pre_query[] = 'SET foreign_key_checks = 0';

$delimiter    = ';';     // SQL statement delimiter
$string_quotes = '\'';   // String quote character; set to '"' if dump uses double quotes
$max_query_lines = 1000; // Max lines a single query may span

$upload_dir = dirname(__FILE__); // Directory for uploaded files

// ===== PERFORMANCE PROFILES =====

$performance_profiles = [
    'low'    => ['linespersession' => 3000,   'max_query_lines' => 300],
    'medium' => ['linespersession' => 10000,  'max_query_lines' => 1000],
    'high'   => ['linespersession' => 30000,  'max_query_lines' => 2000],
    'ultra'  => ['linespersession' => 100000, 'max_query_lines' => 5000],
];

// ===== END OF CONFIG — DO NOT EDIT BELOW =====

if ($ajax) {
    ob_start();
}

define('VERSION', '1.5');
define('TESTMODE', false);
define('BASE_DIR', dirname(__FILE__));
define('PLUGIN_DIR', BASE_DIR . '/plugins/');

// Polyfills for PHP 7.x compatibility
if (!function_exists('str_contains')) {
    function str_contains(string $haystack, string $needle): bool {
        return '' === $needle || false !== strpos($haystack, $needle);
    }
}
if (!function_exists('str_starts_with')) {
    function str_starts_with(string $haystack, string $needle): bool {
        return 0 === strncmp($haystack, $needle, strlen($needle));
    }
}
if (!function_exists('str_ends_with')) {
    function str_ends_with(string $haystack, string $needle): bool {
        if ('' === $needle) return true;
        $len = strlen($needle);
        return 0 === substr_compare($haystack, $needle, -$len, $len);
    }
}

// ===== HEADERS =====

header('Expires: Mon, 1 Dec 2003 01:00:00 GMT');
header('Last-Modified: ' . gmdate('D, d M Y H:i:s') . ' GMT');
header('Cache-Control: no-store, no-cache, must-revalidate');
header('Cache-Control: post-check=0, pre-check=0', false);
header('Pragma: no-cache');

@ini_set('auto_detect_line_endings', '1');
@set_time_limit(0);

if (function_exists('date_default_timezone_set') && function_exists('date_default_timezone_get')) {
    @date_default_timezone_set(@date_default_timezone_get());
}

// ===== INPUT VALIDATION =====

// Clean and strip anything we don't want from user's input
// Uses $_GET/$_POST explicitly instead of $_REQUEST for PHP 8.1+ compatibility
$input = [];
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $input = $_POST;
    // Also merge GET params for AJAX requests that use GET
    if (!empty($_GET)) {
        $input = array_merge($input, $_GET);
    }
} else {
    $input = $_GET;
}

$input_sanitized = [];
foreach ($input as $key => $val) {
    if ($val !== null) {
        $val = preg_replace("/[^_A-Za-z0-9\-\.&= ;\$]/i", '', (string)$val);
        $input_sanitized[$key] = $val;
    }
}
$input = $input_sanitized;

// ===== PLUGIN HANDLING (EXPERIMENTAL, DISABLED) =====
/*
if (is_dir(PLUGIN_DIR)) {
    if ($dh = opendir(PLUGIN_DIR)) {
        while (($file = readdir($dh)) !== false) {
            if ($file !== '.' && $file !== '..' && is_dir(PLUGIN_DIR . $file) && file_exists(PLUGIN_DIR . $file . '/' . $file . '.php')) {
                include PLUGIN_DIR . $file . '/' . $file . '.php';
            }
        }
        closedir($dh);
    }
}
*/

do_action('header');

/**
 * Auto-detect and apply the best performance profile based on server capabilities.
 */
function auto_detect_performance_profile(): string {
    $max_exec = (int)ini_get('max_execution_time');
    $memory   = ini_get('memory_limit');

    // Parse memory limit
    $memory_bytes = parse_bytes($memory);

    // High-traffic / generous environment
    if ($max_exec >= 300 || $max_exec === 0) {
        if ($memory_bytes >= 512 * 1024 * 1024) return 'ultra';
        if ($memory_bytes >= 256 * 1024 * 1024) return 'high';
        return 'medium';
    }

    // Medium environment
    if ($max_exec >= 120) {
        if ($memory_bytes >= 256 * 1024 * 1024) return 'high';
        if ($memory_bytes >= 128 * 1024 * 1024) return 'medium';
        return 'low';
    }

    // Conservative (30s or less, low memory)
    if ($max_exec >= 60) {
        if ($memory_bytes >= 128 * 1024 * 1024) return 'medium';
        return 'low';
    }

    return 'low';
}

/**
 * Parse human-readable byte values (e.g. '128M', '1G', '512K') to bytes.
 */
function parse_bytes(string $value): int {
    $value = trim($value);
    if ($value === '-1') return PHP_INT_MAX; // unlimited
    $last = strtolower(substr($value, -1));
    $num = (int)$value;
    return match ($last) {
        'g' => $num * 1024 * 1024 * 1024,
        'm' => $num * 1024 * 1024,
        'k' => $num * 1024,
        default => $num,
    };
}

/**
 * Format bytes to human-readable string.
 */
function format_bytes(int $bytes, int $precision = 2): string {
    if ($bytes === 0) return '0 B';
    $units = ['B', 'KB', 'MB', 'GB', 'TB'];
    $i = (int)floor(log($bytes, 1024));
    return round($bytes / (1024 ** $i), $precision) . ' ' . $units[$i];
}

/**
 * Format time duration in human-readable form.
 */
function format_duration(float $seconds): string {
    if ($seconds < 0) return '--';
    if ($seconds < 60) return round($seconds) . 's';
    if ($seconds < 3600) return floor($seconds / 60) . 'm ' . round($seconds % 60) . 's';
    $h = floor($seconds / 3600);
    $m = floor(($seconds % 3600) / 60);
    return $h . 'h ' . $m . 'm';
}

/**
 * Escape HTML entities safely (UTF-8).
 */
function hsc(string $str): string {
    return htmlentities($str, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

// ===== APPLY PERFORMANCE PROFILE =====

global $performance_profile, $performance_profiles, $linespersession, $max_query_lines;

if ($performance_profile === 'auto') {
    $detected = auto_detect_performance_profile();
    $performance_profile = $detected;
}

if (isset($performance_profiles[$performance_profile])) {
    $profile = $performance_profiles[$performance_profile];
    $linespersession = $profile['linespersession'];
    if (defined('DATA_CHUNK_LENGTH')) {
        // Can't redefine a constant, so we just use the profile value indirectly
    }
    $max_query_lines = $profile['max_query_lines'];
}

?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>DB Migrator ver. <?php echo VERSION; ?></title>
<meta name="robots" content="noindex, nofollow">

<?php do_action('head_meta'); ?>

<style>
/* ===== CSS VARIABLES ===== */
:root {
    --color-primary: #f51ee3;
    --color-primary-hover: #d01ac1;
    --color-primary-light: #3d0a39;
    --color-success: #22c55e;
    --color-success-light: #052e16;
    --color-danger: #ef4444;
    --color-danger-light: #450a0a;
    --color-warning: #f59e0b;
    --color-warning-light: #451a03;
    --color-info: #3b82f6;
    --color-info-light: #172554;
    --color-bg: #1f1f1f;
    --color-surface: #2a2a2a;
    --color-surface-hover: #333333;
    --color-border: #3a3a3a;
    --color-text: #e8e8e8;
    --color-text-secondary: #a0a0a0;
    --color-text-muted: #6b6b6b;
    --color-progress-bg: #3a3a3a;
    --color-progress-fill: #f51ee3;
    --radius-sm: 6px;
    --radius-md: 8px;
    --radius-lg: 12px;
    --shadow-sm: 0 1px 2px rgba(0,0,0,0.3);
    --shadow-md: 0 4px 6px -1px rgba(0,0,0,0.4), 0 2px 4px -2px rgba(0,0,0,0.3);
    --shadow-lg: 0 10px 15px -3px rgba(0,0,0,0.4), 0 4px 6px -4px rgba(0,0,0,0.3);
    --font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, 'Helvetica Neue', Arial, sans-serif;
    --font-mono: 'SF Mono', 'Fira Code', 'Fira Mono', 'Roboto Mono', 'Consolas', monospace;
    --transition: 200ms ease;
}

/* Dark mode — subtle refinement for very dark environments */
@media (prefers-color-scheme: dark) {
    :root {
        --color-primary: #f51ee3;
        --color-primary-hover: #ff4eef;
        --color-primary-light: #1a0a18;
        --color-success: #4ade80;
        --color-success-light: #052e16;
        --color-danger: #f87171;
        --color-danger-light: #450a0a;
        --color-warning: #fbbf24;
        --color-warning-light: #451a03;
        --color-info: #60a5fa;
        --color-info-light: #172554;
        --color-bg: #111111;
        --color-surface: #1a1a1a;
        --color-surface-hover: #252525;
        --color-border: #333333;
        --color-text: #f0f0f0;
        --color-text-secondary: #a0a0a0;
        --color-text-muted: #606060;
        --color-progress-bg: #333333;
        --color-progress-fill: #f51ee3;
        --shadow-sm: 0 1px 2px rgba(0,0,0,0.4);
        --shadow-md: 0 4px 6px -1px rgba(0,0,0,0.5), 0 2px 4px -2px rgba(0,0,0,0.4);
        --shadow-lg: 0 10px 15px -3px rgba(0,0,0,0.5), 0 4px 6px -4px rgba(0,0,0,0.4);
    }
}

/* ===== RESET & BASE ===== */
*, *::before, *::after {
    box-sizing: border-box;
    margin: 0;
    padding: 0;
}

body {
    font-family: var(--font-family);
    background: var(--color-bg);
    color: var(--color-text);
    line-height: 1.6;
    min-height: 100vh;
}

a {
    color: var(--color-primary);
    text-decoration: none;
    transition: color var(--transition);
}
a:hover {
    color: var(--color-primary-hover);
    text-decoration: underline;
}

/* ===== LAYOUT ===== */
.app-container {
    max-width: 960px;
    margin: 0 auto;
    padding: 1.5rem 1rem;
}

/* ===== HEADER ===== */
.app-header {
    background: linear-gradient(135deg, var(--color-primary), #a3159a);
    color: #fff;
    border-radius: var(--radius-lg);
    padding: 1.5rem 2rem;
    margin-bottom: 1.5rem;
    box-shadow: var(--shadow-md);
    display: flex;
    flex-direction: column;
    gap: 0.25rem;
}
.app-header h1 {
    font-size: 1.5rem;
    font-weight: 700;
    letter-spacing: -0.025em;
}
.app-header .subtitle {
    font-size: 0.875rem;
    opacity: 0.85;
}

/* ===== CONFIG PANEL ===== */
.config-panel {
    background: var(--color-surface);
    border: 1px solid var(--color-border);
    border-radius: var(--radius-md);
    margin-bottom: 1.5rem;
    box-shadow: var(--shadow-sm);
    overflow: hidden;
}
.config-toggle {
    display: flex;
    align-items: center;
    justify-content: space-between;
    width: 100%;
    padding: 0.875rem 1.25rem;
    background: none;
    border: none;
    cursor: pointer;
    font-size: 0.95rem;
    font-weight: 600;
    color: var(--color-text);
    font-family: var(--font-family);
    transition: background var(--transition);
}
.config-toggle:hover {
    background: var(--color-surface-hover);
}
.config-toggle .arrow {
    transition: transform var(--transition);
    font-size: 0.75rem;
}
.config-toggle[aria-expanded="true"] .arrow {
    transform: rotate(180deg);
}
.config-body {
    display: none;
    padding: 0.75rem 1.25rem 1.25rem;
    border-top: 1px solid var(--color-border);
    font-size: 0.875rem;
}
.config-body.open {
    display: block;
}
.config-grid {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(200px, 1fr));
    gap: 0.75rem;
}
.config-item {
    display: flex;
    flex-direction: column;
    gap: 0.25rem;
}
.config-item label {
    font-size: 0.75rem;
    font-weight: 600;
    color: var(--color-text-secondary);
    text-transform: uppercase;
    letter-spacing: 0.05em;
}
.config-item .value {
    color: var(--color-text);
    font-family: var(--font-mono);
    font-size: 0.875rem;
    word-break: break-all;
}

/* ===== FILE LIST ===== */
.section-title {
    font-size: 1.125rem;
    font-weight: 600;
    margin-bottom: 0.75rem;
    color: var(--color-text);
}

.file-grid {
    display: grid;
    gap: 0.5rem;
    margin-bottom: 1.5rem;
}

.file-card {
    display: flex;
    align-items: center;
    gap: 1rem;
    background: var(--color-surface);
    border: 1px solid var(--color-border);
    border-radius: var(--radius-md);
    padding: 0.875rem 1.25rem;
    box-shadow: var(--shadow-sm);
    transition: box-shadow var(--transition), border-color var(--transition);
}
.file-card:hover {
    box-shadow: var(--shadow-md);
    border-color: var(--color-primary);
}

.file-icon {
    font-size: 1.5rem;
    line-height: 1;
    flex-shrink: 0;
    width: 2rem;
    text-align: center;
}

.file-info {
    flex: 1;
    min-width: 0;
}
.file-name {
    font-weight: 600;
    font-size: 0.95rem;
    color: var(--color-text);
    word-break: break-all;
}
.file-meta {
    font-size: 0.8rem;
    color: var(--color-text-secondary);
    display: flex;
    gap: 1rem;
    flex-wrap: wrap;
    margin-top: 0.125rem;
}
.file-meta span {
    white-space: nowrap;
}

.file-actions {
    display: flex;
    gap: 0.5rem;
    flex-shrink: 0;
}

/* ===== BUTTONS ===== */
.btn {
    display: inline-flex;
    align-items: center;
    gap: 0.375rem;
    padding: 0.5rem 1rem;
    border-radius: var(--radius-sm);
    font-size: 0.875rem;
    font-weight: 500;
    font-family: var(--font-family);
    cursor: pointer;
    border: 1px solid transparent;
    transition: all var(--transition);
    text-decoration: none;
    line-height: 1.4;
}
.btn:hover {
    text-decoration: none;
}
.btn-primary {
    background: var(--color-primary);
    color: #fff;
    border-color: var(--color-primary);
}
.btn-primary:hover {
    background: var(--color-primary-hover);
    border-color: var(--color-primary-hover);
    color: #fff;
}
.btn-success {
    background: var(--color-success);
    color: #fff;
}
.btn-success:hover {
    background: #15803d;
    color: #fff;
}
.btn-danger {
    background: var(--color-danger);
    color: #fff;
}
.btn-danger:hover {
    background: #b91c1c;
    color: #fff;
}
.btn-outline {
    background: transparent;
    border-color: var(--color-border);
    color: var(--color-text);
}
.btn-outline:hover {
    background: var(--color-surface-hover);
    border-color: var(--color-text-muted);
}
.btn-sm {
    padding: 0.25rem 0.625rem;
    font-size: 0.8rem;
}
.btn-lg {
    padding: 0.75rem 1.5rem;
    font-size: 1rem;
}
.btn:disabled {
    opacity: 0.5;
    cursor: not-allowed;
}

/* ===== UPLOAD AREA ===== */
.upload-area {
    background: var(--color-surface);
    border: 2px dashed var(--color-border);
    border-radius: var(--radius-lg);
    padding: 2.5rem 2rem;
    text-align: center;
    transition: all var(--transition);
    cursor: pointer;
    margin-bottom: 1.5rem;
}
.upload-area:hover,
.upload-area.drag-over {
    border-color: var(--color-primary);
    background: var(--color-primary-light);
}
.upload-area .upload-icon {
    font-size: 2.5rem;
    margin-bottom: 0.75rem;
    opacity: 0.6;
}
.upload-area p {
    color: var(--color-text-secondary);
    font-size: 0.95rem;
    margin-bottom: 0.5rem;
}
.upload-area .upload-hint {
    font-size: 0.8rem;
    color: var(--color-text-muted);
}
.upload-area input[type="file"] {
    display: none;
}

/* ===== IMPORT PROGRESS DASHBOARD ===== */
.import-dashboard {
    background: var(--color-surface);
    border: 1px solid var(--color-border);
    border-radius: var(--radius-lg);
    padding: 1.5rem;
    box-shadow: var(--shadow-md);
    margin-bottom: 1.5rem;
}
.import-header {
    display: flex;
    align-items: center;
    justify-content: space-between;
    margin-bottom: 1rem;
    flex-wrap: wrap;
    gap: 0.5rem;
}
.import-filename {
    font-weight: 600;
    font-size: 1rem;
    word-break: break-all;
}
.import-status {
    font-size: 0.8rem;
    font-weight: 600;
    padding: 0.25rem 0.625rem;
    border-radius: 9999px;
    background: var(--color-info-light);
    color: var(--color-info);
}
.import-status.complete {
    background: var(--color-success-light);
    color: var(--color-success);
}
.import-status.error {
    background: var(--color-danger-light);
    color: var(--color-danger);
}

/* Progress bar */
.progress-bar-container {
    width: 100%;
    height: 1.5rem;
    background: var(--color-progress-bg);
    border-radius: 9999px;
    overflow: hidden;
    margin-bottom: 1rem;
    position: relative;
}
.progress-bar-fill {
    height: 100%;
    background: linear-gradient(90deg, var(--color-progress-fill), #a3159a);
    border-radius: 9999px;
    transition: width 0.4s ease;
    position: relative;
    min-width: 2rem;
}
.progress-bar-fill::after {
    content: '';
    position: absolute;
    top: 0;
    left: 0;
    right: 0;
    bottom: 0;
    background: linear-gradient(90deg, transparent, rgba(255,255,255,0.2), transparent);
    animation: shimmer 2s infinite;
}
@keyframes shimmer {
    0% { transform: translateX(-100%); }
    100% { transform: translateX(100%); }
}
.progress-label {
    position: absolute;
    top: 50%;
    left: 50%;
    transform: translate(-50%, -50%);
    font-size: 0.75rem;
    font-weight: 700;
    color: var(--color-text);
    z-index: 1;
    text-shadow: 0 0 4px var(--color-surface);
}
.progress-label.on-dark {
    color: #fff;
    text-shadow: 0 1px 2px rgba(0,0,0,0.3);
}

/* Stats grid */
.stats-grid {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(120px, 1fr));
    gap: 0.75rem;
    margin-bottom: 1rem;
}
.stat-card {
    background: var(--color-bg);
    border-radius: var(--radius-sm);
    padding: 0.75rem;
    text-align: center;
}
.stat-card .stat-value {
    font-size: 1.25rem;
    font-weight: 700;
    color: var(--color-text);
    font-family: var(--font-mono);
    line-height: 1.3;
}
.stat-card .stat-label {
    font-size: 0.7rem;
    font-weight: 600;
    color: var(--color-text-muted);
    text-transform: uppercase;
    letter-spacing: 0.05em;
    margin-top: 0.125rem;
}
.stat-card .stat-sub {
    font-size: 0.7rem;
    color: var(--color-text-muted);
    margin-top: 0.125rem;
}

/* Old-style stats table (kept for compatibility but hidden by default) */
.stats-table-old {
    display: none;
}

/* ===== NOTIFICATIONS / TOASTS ===== */
.toast-container {
    position: fixed;
    top: 1rem;
    right: 1rem;
    z-index: 1000;
    display: flex;
    flex-direction: column;
    gap: 0.5rem;
    max-width: 400px;
}
.toast {
    background: var(--color-surface);
    border: 1px solid var(--color-border);
    border-radius: var(--radius-md);
    padding: 0.875rem 1.125rem;
    box-shadow: var(--shadow-lg);
    display: flex;
    align-items: flex-start;
    gap: 0.75rem;
    font-size: 0.875rem;
    animation: toast-in 0.3s ease;
    max-width: 100%;
}
.toast-icon {
    font-size: 1.125rem;
    flex-shrink: 0;
    line-height: 1.4;
}
.toast-message {
    flex: 1;
    color: var(--color-text);
}
.toast-message p {
    margin: 0;
}
.toast-message p + p {
    margin-top: 0.25rem;
}
.toast.success {
    border-left: 4px solid var(--color-success);
}
.toast.error {
    border-left: 4px solid var(--color-danger);
}
.toast.info {
    border-left: 4px solid var(--color-info);
}
.toast.warning {
    border-left: 4px solid var(--color-warning);
}
@keyframes toast-in {
    from { transform: translateX(100%); opacity: 0; }
    to { transform: translateX(0); opacity: 1; }
}

/* ===== MISC ===== */
.empty-state {
    text-align: center;
    padding: 3rem 1rem;
    color: var(--color-text-secondary);
}
.empty-state .empty-icon {
    font-size: 3rem;
    margin-bottom: 1rem;
    opacity: 0.5;
}
.empty-state p {
    font-size: 0.95rem;
}

.import-actions {
    display: flex;
    gap: 0.75rem;
    flex-wrap: wrap;
    align-items: center;
    justify-content: center;
    margin-top: 1rem;
}

.inline-message {
    padding: 0.75rem 1rem;
    border-radius: var(--radius-sm);
    font-size: 0.875rem;
    margin-bottom: 0.75rem;
}
.inline-message.success {
    background: var(--color-success-light);
    color: var(--color-success);
}
.inline-message.error {
    background: var(--color-danger-light);
    color: var(--color-danger);
}
.inline-message.info {
    background: var(--color-info-light);
    color: var(--color-info);
}

.footer {
    text-align: center;
    padding: 2rem 0 1rem;
    font-size: 0.8rem;
    color: var(--color-text-muted);
}

/* ===== RESPONSIVE ===== */
@media (max-width: 640px) {
    .app-container {
        padding: 1rem 0.75rem;
    }
    .app-header {
        padding: 1rem 1.25rem;
    }
    .app-header h1 {
        font-size: 1.25rem;
    }
    .file-card {
        flex-direction: column;
        align-items: flex-start;
        gap: 0.5rem;
    }
    .file-actions {
        width: 100%;
        justify-content: flex-end;
    }
    .stats-grid {
        grid-template-columns: repeat(2, 1fr);
    }
    .config-grid {
        grid-template-columns: 1fr;
    }
    .upload-area {
        padding: 1.5rem 1rem;
    }
    .import-header {
        flex-direction: column;
        align-items: flex-start;
    }
}

@media (min-width: 641px) and (max-width: 1024px) {
    .stats-grid {
        grid-template-columns: repeat(3, 1fr);
    }
}

<?php do_action('head_style'); ?>
</style>

</head>
<body>

<div class="app-container" id="app">

    <!-- Header -->
    <header class="app-header">
        <h1>🗄️ DB Migrator</h1>
        <div class="subtitle">Staggered MySQL Dump Importer v<?php echo VERSION; ?> by <a href="https://gnrs.gr/" target="_blank" style="color:#fff;text-decoration:underline;">Ilias Giannaros</a> — <span id="profile-label"><?php echo hsc($performance_profile); ?> profile</span></div>
    </header>

    <?php do_action('after_headline'); ?>

    <?php
    $error = false;
    $file  = false;
    $start_time = 0;

    // Check PHP version
    if (!$error && !function_exists('version_compare')) {
        echo '<div class="inline-message error">PHP version 4.1.0 is required for DB Migrator to proceed. You have PHP ' . hsc(phpversion()) . ' installed. Sorry!</div>';
        $error = true;
    }

    // Calculate PHP max upload size
    if (!$error) {
        $upload_max_filesize = ini_get('upload_max_filesize');
        $upload_max_filesize_bytes = parse_bytes($upload_max_filesize);
    }

    do_action('script_runs');

    // ===== HANDLE FILE UPLOAD =====
    if (!$error && isset($input['uploadbutton'])) {
        if (isset($_FILES['dumpfile']) && is_uploaded_file($_FILES['dumpfile']['tmp_name']) && $_FILES['dumpfile']['error'] === 0) {
            $uploaded_filename = str_replace(' ', '_', $_FILES['dumpfile']['name']);
            $uploaded_filename = preg_replace("/[^_A-Za-z0-9\-\.]/i", '', $uploaded_filename);
            $uploaded_filepath = str_replace('\\', '/', $upload_dir . '/' . $uploaded_filename);

            do_action('file_uploaded');

            if (file_exists($uploaded_filepath)) {
                echo '<div class="inline-message error">File ' . hsc($uploaded_filename) . ' already exists! Delete and upload again!</div>';
            } elseif (!preg_match("/(\.(sql|gz|csv))$/i", $uploaded_filename)) {
                echo '<div class="inline-message error">You may only upload .sql .gz or .csv files.</div>';
            } elseif (!@move_uploaded_file($_FILES['dumpfile']['tmp_name'], $uploaded_filepath)) {
                echo '<div class="inline-message error">Error moving uploaded file. Check directory permissions for ' . hsc($upload_dir) . ' (must be writable)!</div>';
            } else {
                echo '<div class="inline-message success">✅ Uploaded file saved as ' . hsc($uploaded_filename) . '</div>';
            }
        } else {
            $upload_error = isset($_FILES['dumpfile']) ? $_FILES['dumpfile']['error'] : 'no file';
            echo '<div class="inline-message error">Error uploading file (code: ' . hsc((string)$upload_error) . '). Maximum upload size: ' . format_bytes($upload_max_filesize_bytes) . '.</div>';
        }
    }

    // ===== HANDLE FILE DELETION =====
    if (!$error && isset($input['delete']) && $input['delete'] !== basename($_SERVER['SCRIPT_FILENAME'])) {
        $delete_file = $input['delete'];
        if (preg_match("/(\.(sql|gz|csv))$/i", $delete_file) && @unlink($upload_dir . '/' . $delete_file)) {
            echo '<div class="inline-message success">🗑️ ' . hsc($delete_file) . ' was removed successfully</div>';
        } else {
            echo '<div class="inline-message error">Can\'t remove ' . hsc($delete_file) . '</div>';
        }
    }

    // ===== DATABASE CONNECTION (only when importing) =====
    $mysqli = null;
    if (!$error && !TESTMODE && isset($input['start'])) {
        if (!function_exists('mysqli_connect')) {
            echo '<div class="inline-message error">The mySQLi extension is not installed. Please enable the mysqli PHP extension to import data.</div>';
            $error = true;
        } else {
            $mysqli = new mysqli($db_server, $db_username, $db_password, $db_name);

            if (mysqli_connect_error()) {
                echo '<div class="inline-message error">Database connection failed: ' . hsc(mysqli_connect_error()) . '</div>';
                echo '<div class="inline-message info">Edit the database settings in DB Migrator configuration, or contact your database provider.</div>';
                $error = true;
            }
            if (!$error && $db_connection_charset !== '') {
                $mysqli->query("SET NAMES $db_connection_charset");
            }
            if (!$error) {
                mysqli_report(MYSQLI_REPORT_OFF);
            }
            if (!$error && isset($pre_query) && count($pre_query) > 0) {
                foreach ($pre_query as $pre_query_value) {
                    if (!$mysqli->query($pre_query_value)) {
                        echo '<div class="inline-message error">Error with pre-query.</div>';
                        echo '<div class="inline-message error">Query: ' . trim(nl2br(hsc($pre_query_value))) . '</div>';
                        echo '<div class="inline-message error">MySQL: ' . hsc((string)$mysqli->error) . '</div>';
                        $error = true;
                        break;
                    }
                }
            }
        }
    }

    do_action('database_connected');

    // ===== STATUS VARIABLES (used globally by AJAX functions) =====
    $linenumber     = 0;
    $foffset        = 0;
    $totalqueries   = 0;
    $curfilename    = '';
    $gzipmode       = false;
    $filesize       = 0;
    $lines_this     = 0;
    $lines_done     = 0;
    $lines_togo     = '?';
    $lines_tota     = '?';
    $queries_this   = 0;
    $queries_done   = 0;
    $queries_togo   = '?';
    $queries_tota   = '?';
    $bytes_this     = 0;
    $bytes_done     = 0;
    $bytes_togo     = '?';
    $bytes_tota     = '?';
    $kbytes_this    = 0;
    $kbytes_done    = 0;
    $kbytes_togo    = '?';
    $kbytes_tota    = '?';
    $mbytes_this    = 0;
    $mbytes_done    = 0;
    $mbytes_togo    = '?';
    $mbytes_tota    = '?';
    $pct_this       = 0;
    $pct_done       = 0;
    $pct_togo       = 0;
    $pct_tota       = 100;
    $pct_bar        = '';
    $throughput     = 0;
    $eta            = '--';
    $is_finished    = false;

    // ===== CONFIG PANEL =====
    if (!$error && !isset($input['fn']) && $filename === '') {
        ?>
        <div class="config-panel">
            <button class="config-toggle" onclick="toggleConfig()" aria-expanded="false" type="button">
                <span>⚙️ Configuration</span>
                <span class="arrow">▼</span>
            </button>
            <div class="config-body" id="config-body">
                <div class="config-grid">
                    <div class="config-item">
                        <label>Server</label>
                        <span class="value"><?php echo hsc($db_server); ?></span>
                    </div>
                    <div class="config-item">
                        <label>Database</label>
                        <span class="value"><?php echo hsc($db_name ?: '(not set)'); ?></span>
                    </div>
                    <div class="config-item">
                        <label>Username</label>
                        <span class="value"><?php echo hsc($db_username ?: '(not set)'); ?></span>
                    </div>
                    <div class="config-item">
                        <label>Charset</label>
                        <span class="value"><?php echo hsc($db_connection_charset); ?></span>
                    </div>
                    <div class="config-item">
                        <label>Profile</label>
                        <span class="value" id="config-profile"><?php echo hsc($performance_profile); ?></span>
                    </div>
                    <div class="config-item">
                        <label>Lines / Session</label>
                        <span class="value"><?php echo number_format($linespersession); ?></span>
                    </div>
                    <div class="config-item">
                        <label>Max Query Lines</label>
                        <span class="value"><?php echo number_format($max_query_lines); ?></span>
                    </div>
                    <div class="config-item">
                        <label>Chunk Size</label>
                        <span class="value"><?php echo format_bytes(DATA_CHUNK_LENGTH); ?></span>
                    </div>
                </div>
            </div>
        </div>
        <?php
    }

    // ===== LIST UPLOADED FILES =====
    if (!$error && !isset($input['fn']) && $filename === '') {
        $dirhandle = opendir($upload_dir);
        if ($dirhandle) {
            $files = [];
            while (($entry = readdir($dirhandle)) !== false) {
                $files[] = $entry;
            }
            closedir($dirhandle);
            $dirhead = false;

            if (count($files) > 0) {
                sort($files);
                $found_files = false;
                foreach ($files as $dirfile) {
                    if ($dirfile !== '.' && $dirfile !== '..' && $dirfile !== basename($_SERVER['SCRIPT_FILENAME']) && preg_match("/\.(sql|gz|csv)$/i", $dirfile)) {
                        if (!$found_files) {
                            echo '<h2 class="section-title">📂 Available Dump Files</h2>';
                            echo '<div class="file-grid">';
                            $found_files = true;
                        }

                        $file_ext = strtolower(pathinfo($dirfile, PATHINFO_EXTENSION));
                        $icon = match ($file_ext) {
                            'sql' => '🗄️',
                            'gz'  => '📦',
                            'csv' => '📊',
                            default => '📄',
                        };

                        $file_path = $upload_dir . '/' . $dirfile;
                        $file_size = file_exists($file_path) ? filesize($file_path) : 0;
                        $file_date = file_exists($file_path) ? date('Y-m-d H:i:s', filemtime($file_path)) : 'unknown';

                        // Check if importable
                        $can_import = (($file_ext === 'gz' && function_exists('gzopen')) || $file_ext === 'sql' || $file_ext === 'csv');

                        echo '<div class="file-card">';
                        echo '<div class="file-icon">' . $icon . '</div>';
                        echo '<div class="file-info">';
                        echo '<div class="file-name">' . hsc($dirfile) . '</div>';
                        echo '<div class="file-meta">';
                        echo '<span>' . format_bytes($file_size) . '</span>';
                        echo '<span>' . hsc($file_date) . '</span>';
                        echo '<span>' . strtoupper($file_ext) . '</span>';
                        echo '</div></div>';
                        echo '<div class="file-actions">';
                        if ($can_import) {
                            echo '<a class="btn btn-primary btn-sm" href="' . hsc($_SERVER['PHP_SELF']) . '?start=1&fn=' . urlencode($dirfile) . '&foffset=0&totalqueries=0&delimiter=' . urlencode($delimiter) . '">▶ Import</a>';
                        } else {
                            echo '<span class="btn btn-sm btn-outline" disabled>Not supported</span>';
                        }
                        echo '<a class="btn btn-danger btn-sm" href="' . hsc($_SERVER['PHP_SELF']) . '?delete=' . urlencode($dirfile) . '" onclick="return confirm(\'Delete ' . hsc($dirfile) . '?\')">🗑</a>';
                        echo '</div></div>';
                    }
                }
                if ($found_files) {
                    echo '</div>';
                }
            }

            if (empty($found_files)) {
                echo '<div class="empty-state">';
                echo '<div class="empty-icon">📂</div>';
                echo '<p>No uploaded SQL, GZ or CSV files found in the working directory</p>';
                echo '</div>';
            }
        } else {
            echo '<div class="inline-message error">Error listing directory ' . hsc($upload_dir) . '</div>';
            $error = true;
        }
    }

    // ===== SINGLE FILE MODE =====
    if (!$error && !isset($input['fn']) && $filename !== '') {
        echo '<div class="import-actions">';
        echo '<a class="btn btn-primary btn-lg" href="' . hsc($_SERVER['PHP_SELF']) . '?start=1&fn=' . urlencode($filename) . '&foffset=0&totalqueries=0">▶ Start Import</a>';
        echo '<span>from <strong>' . hsc($filename) . '</strong> into <strong>' . hsc($db_name) . '</strong> at <strong>' . hsc($db_server) . '</strong></span>';
        echo '</div>';
    }

    // ===== FILE UPLOAD FORM =====
    if (!$error && !isset($input['fn']) && $filename === '') {
        $tempfilename = $upload_dir . '/' . time() . '.tmp';
        while (file_exists($tempfilename)) {
            $tempfilename = $upload_dir . '/' . time() . '.tmp';
        }
        $tempfile = @fopen($tempfilename, 'w');
        if (!$tempfile) {
            echo '<div class="inline-message info">📤 Upload form disabled. Permissions for the working directory <i>' . hsc($upload_dir) . '</i> <b>must be set writable for the webserver</b> in order to upload files here. You can upload your dump files via FTP instead.</div>';
        } else {
            fclose($tempfile);
            unlink($tempfilename);
            ?>
            <h2 class="section-title">📤 Upload Dump File</h2>
            <div class="upload-area" id="upload-area" onclick="document.getElementById('file-input').click()">
                <div class="upload-icon">📄</div>
                <p>Drop your dump file here, or <strong>click to browse</strong></p>
                <div class="upload-hint">Supports .sql, .gz, .csv files up to <?php echo format_bytes($upload_max_filesize_bytes); ?></div>
                <form method="POST" action="<?php echo hsc($_SERVER['PHP_SELF']); ?>" enctype="multipart/form-data" id="upload-form" style="display:none;">
                    <input type="hidden" name="MAX_FILE_SIZE" value="<?php echo $upload_max_filesize_bytes; ?>">
                    <input type="file" name="dumpfile" id="file-input" accept=".sql,.gz,.csv" onchange="document.getElementById('upload-form').submit()">
                    <noscript>
                        <input type="submit" name="uploadbutton" value="Upload">
                    </noscript>
                </form>
            </div>
            <?php
        }
    }

    // ===== DISPLAY CONNECTION CHARSET =====
    if (!$error && !TESTMODE && !isset($input['fn']) && isset($mysqli) && $mysqli) {
        $result = $mysqli->query("SHOW VARIABLES LIKE 'character_set_connection';");
        if ($result) {
            $row = $result->fetch_assoc();
            if ($row) {
                $charset = $row['Value'];
                echo '<div class="inline-message info">🔗 Connection charset: <strong>' . hsc($charset) . '</strong>. Your dump file should be encoded in this charset.</div>';
            }
            $result->free();
        }
    }

    // ===== OPEN THE FILE FOR IMPORT =====
    if (!$error && isset($input['start'])) {
        // Set current filename
        if ($filename !== '') {
            $curfilename = $filename;
        } elseif (isset($input['fn'])) {
            $curfilename = urldecode($input['fn']);
        } else {
            $curfilename = '';
        }

        // Recognize GZip filename
        $gzipmode = (bool)preg_match("/\.gz$/i", $curfilename);

        if ((!$gzipmode && !$file = @fopen($upload_dir . '/' . $curfilename, 'r')) || ($gzipmode && !$file = @gzopen($upload_dir . '/' . $curfilename, 'r'))) {
            echo '<div class="inline-message error">Can\'t open ' . hsc($curfilename) . ' for import. Check filename or upload the file first.</div>';
            $error = true;
        } elseif ((!$gzipmode && @fseek($file, 0, SEEK_END) === 0) || ($gzipmode && @gzseek($file, 0) === 0)) {
            // Seek succeeded — get file size
            if (!$gzipmode) {
                $filesize = @ftell($file);
            } else {
                $filesize = 0; // Can't determine real size for gzip
            }
        } else {
            // Can't seek
            echo '<div class="inline-message error">I can\'t seek into ' . hsc($curfilename) . '</div>';
            $error = true;
        }

        // Check CSV table config
        if (!$error && $csv_insert_table === '' && preg_match("/(\.csv)$/i", $curfilename)) {
            echo '<div class="inline-message error">You must specify $csv_insert_table when using a CSV file.</div>';
            $error = true;
        }
    }

    // ===== START IMPORT SESSION =====
    if (!$error && isset($input['start']) && isset($input['foffset']) && preg_match("/(\.(sql|gz|csv))$/i", $curfilename)) {
        do_action('session_start');
        $start_time = microtime(true);

        // Validate numeric values
        if (!is_numeric($input['start']) || !is_numeric($input['foffset'])) {
            echo '<div class="inline-message error">UNEXPECTED: Non-numeric values for start and foffset</div>';
            $error = true;
        } else {
            $input['start']   = (int)floor((float)$input['start']);
            $input['foffset'] = (int)floor((float)$input['foffset']);
        }

        // Set delimiter if defined
        if (isset($input['delimiter'])) {
            $delimiter = $input['delimiter'];
        }

        // Empty CSV table if requested
        if (!$error && $input['start'] == 1 && $csv_insert_table !== '' && $csv_preempty_table) {
            $query = "DELETE FROM `$csv_insert_table`";
            if (!TESTMODE && $mysqli && !$mysqli->query(trim($query))) {
                echo '<div class="inline-message error">Error deleting entries from ' . hsc($csv_insert_table) . '.</div>';
                echo '<div class="inline-message error">Query: ' . trim(nl2br(hsc($query))) . '</div>';
                echo '<div class="inline-message error">MySQL: ' . hsc((string)$mysqli->error) . '</div>';
                $error = true;
            }
        }

        // Check file offset validity
        if (!$error && !$gzipmode && $input['foffset'] > $filesize && $filesize > 0) {
            echo '<div class="inline-message error">UNEXPECTED: Can\'t set file pointer behind the end of file</div>';
            $error = true;
        }

        // Set file pointer
        if (!$error) {
            $seek_result = $gzipmode ? @gzseek($file, $input['foffset']) : @fseek($file, $input['foffset']);
            if ($seek_result !== 0) {
                echo '<div class="inline-message error">UNEXPECTED: Can\'t set file pointer to offset: ' . $input['foffset'] . '</div>';
                $error = true;
            }
        }

        // ===== PROCESS QUERIES =====
        if (!$error) {
            $query       = '';
            $queries     = 0;
            $totalqueries = (int)$input['totalqueries'];
            $linenumber  = (int)$input['start'];
            $querylines  = 0;
            $inparents   = false;

            while ($linenumber < $input['start'] + $linespersession || $query !== '') {
                // Read the next line
                $dumpline = '';
                while (!feof($file) && !str_ends_with($dumpline, "\n") && !str_ends_with($dumpline, "\r")) {
                    if (!$gzipmode) {
                        $dumpline .= (string)fgets($file, DATA_CHUNK_LENGTH);
                    } else {
                        $dumpline .= (string)gzgets($file, DATA_CHUNK_LENGTH);
                    }
                }
                if ($dumpline === '') break;

                // Remove UTF8 BOM at beginning
                if ($input['foffset'] == 0) {
                    $dumpline = preg_replace('/^\xEF\xBB\xBF/', '', $dumpline);
                }

                // CSV line handling
                if ($csv_insert_table !== '' && preg_match("/(\.csv)$/i", $curfilename)) {
                    if ($csv_add_slashes) {
                        $dumpline = addslashes($dumpline);
                    }
                    $dumpline = explode($csv_delimiter, $dumpline);
                    if ($csv_add_quotes) {
                        $dumpline = "'" . implode("','", $dumpline) . "'";
                    } else {
                        $dumpline = implode(',', $dumpline);
                    }
                    $dumpline = 'INSERT INTO ' . $csv_insert_table . ' VALUES (' . $dumpline . ');';
                }

                // Normalize line endings
                $dumpline = str_replace(["\r\n", "\r"], "\n", $dumpline);

                // Recognize DELIMITER statement
                if (!$inparents && str_starts_with($dumpline, 'DELIMITER ')) {
                    $delimiter = trim(str_replace('DELIMITER ', '', $dumpline));
                }

                // Skip comments and blank lines (only if not in parents)
                if (!$inparents) {
                    $skipline = false;
                    foreach ($comment as $comment_value) {
                        if (trim($dumpline) === '' || str_starts_with(trim($dumpline), $comment_value)) {
                            $skipline = true;
                            break;
                        }
                    }
                    if ($skipline) {
                        $linenumber++;
                        continue;
                    }
                }

                // Remove double back-slashes before quote counting
                $dumpline_deslashed = str_replace('\\\\', '', $dumpline);

                // Count quotes to handle text fields
                $parents = substr_count($dumpline_deslashed, $string_quotes) - substr_count($dumpline_deslashed, "\\$string_quotes");
                if ($parents % 2 !== 0) {
                    $inparents = !$inparents;
                }

                // Add line to query
                $query .= $dumpline;

                if (!$inparents) {
                    $querylines++;
                }

                // Stop if query exceeds max_query_lines
                if ($querylines > $max_query_lines) {
                    echo '<div class="inline-message error">Stopped at line ' . $linenumber . '. The query exceeds ' . $max_query_lines . ' lines. This may happen with extended inserts or long procedure definitions.</div>';
                    $error = true;
                    break;
                }

                // Execute query if end detected
                if ((preg_match('/' . preg_quote($delimiter, '/') . '$/', trim($dumpline)) || $delimiter === '') && !$inparents) {
                    $query = substr(trim($query), 0, -1 * strlen($delimiter));

                    if (!TESTMODE && $mysqli && !$mysqli->query($query)) {
                        echo '<div class="inline-message error">Error at line ' . $linenumber . ': ' . hsc(trim($dumpline)) . '</div>';
                        echo '<div class="inline-message error">Query: ' . trim(nl2br(hsc($query))) . '</div>';
                        echo '<div class="inline-message error">MySQL: ' . hsc((string)$mysqli->error) . '</div>';
                        $error = true;
                        break;
                    }
                    $totalqueries++;
                    $queries++;
                    $query      = '';
                    $querylines = 0;
                }
                $linenumber++;
            }
        }

        // ===== GET CURRENT FILE POSITION =====
        if (!$error && isset($file)) {
            if (!$gzipmode) {
                $foffset = @ftell($file);
            } else {
                $foffset = @gztell($file);
            }
            if ($foffset === false || $foffset === -1) {
                echo '<div class="inline-message error">UNEXPECTED: Can\'t read the file pointer offset</div>';
                $error = true;
            }
        }

        // ===== CALCULATE STATISTICS =====
        if (!$error) {
            $lines_this   = $linenumber - $input['start'];
            $lines_done   = $linenumber - 1;
            $lines_togo   = '?';
            $lines_tota   = '?';

            $queries_this = $queries;
            $queries_done = $totalqueries;
            $queries_togo = '?';
            $queries_tota = '?';

            $bytes_this   = $foffset - $input['foffset'];
            $bytes_done   = $foffset;
            $kbytes_this  = round($bytes_this / 1024, 2);
            $kbytes_done  = round($bytes_done / 1024, 2);
            $mbytes_this  = round($kbytes_this / 1024, 2);
            $mbytes_done  = round($kbytes_done / 1024, 2);

            $elapsed = microtime(true) - $start_time;
            if ($elapsed > 0 && $bytes_this > 0) {
                $throughput = $bytes_this / $elapsed; // bytes per second
            } else {
                $throughput = 0;
            }

            if (!$gzipmode && $filesize > 0) {
                $bytes_togo  = $filesize - $foffset;
                $bytes_tota  = $filesize;
                $kbytes_togo = round($bytes_togo / 1024, 2);
                $kbytes_tota = round($bytes_tota / 1024, 2);
                $mbytes_togo = round($kbytes_togo / 1024, 2);
                $mbytes_tota = round($kbytes_tota / 1024, 2);

                $pct_done   = (int)ceil($foffset / $filesize * 100);
                $pct_togo   = max(0, 100 - $pct_done);
                $pct_tota   = 100;

                if ($bytes_togo == 0) {
                    $lines_togo   = '0';
                    $lines_tota   = $linenumber - 1;
                    $queries_togo = '0';
                    $queries_tota = $totalqueries;
                }

                // Calculate ETA
                if ($throughput > 0 && $bytes_togo > 0) {
                    $eta_seconds = $bytes_togo / $throughput;
                    $eta = format_duration($eta_seconds);
                } else {
                    $eta = '--';
                }
            } else {
                $bytes_togo  = '?';
                $bytes_tota  = '?';
                $kbytes_togo = '?';
                $kbytes_tota = '?';
                $mbytes_togo = '?';
                $mbytes_tota = '?';
                $pct_done    = '?';
                $pct_togo    = '?';
                $pct_tota    = 100;
                $eta         = '--';
            }

            // ===== RENDER IMPORT DASHBOARD =====
            ?>
            <div class="import-dashboard" id="import-dashboard">
                <div class="import-header">
                    <div class="import-filename">📄 <?php echo hsc($curfilename); ?></div>
                    <div class="import-status <?php
                        if ($linenumber < $input['start'] + $linespersession) {
                            echo 'complete';
                            $is_finished = true;
                        } elseif ($error) {
                            echo 'error';
                        }
                    ?>" id="import-status">
                        <?php
                        if ($is_finished) echo '✅ Complete';
                        elseif ($error) echo '❌ Error';
                        else echo '⏳ Importing...';
                        ?>
                    </div>
                </div>

                <!-- Progress bar -->
                <div class="progress-bar-container">
                    <div class="progress-bar-fill" id="progress-fill" style="width: <?php echo is_numeric($pct_done) ? $pct_done : 0; ?>%;">
                        <span class="progress-label <?php echo (is_numeric($pct_done) && $pct_done > 50) ? 'on-dark' : ''; ?>" id="progress-label">
                            <?php echo is_numeric($pct_done) ? $pct_done : '?'; ?>%
                        </span>
                    </div>
                </div>

                <!-- Stats dashboard -->
                <div class="stats-grid" id="stats-grid">
                    <div class="stat-card">
                        <div class="stat-value" id="stat-lines"><?php echo hsc((string)$lines_done); ?></div>
                        <div class="stat-label">Lines</div>
                        <div class="stat-sub" id="stat-lines-sub">+<?php echo hsc((string)$lines_this); ?> this session</div>
                    </div>
                    <div class="stat-card">
                        <div class="stat-value" id="stat-queries"><?php echo hsc((string)$queries_done); ?></div>
                        <div class="stat-label">Queries</div>
                        <div class="stat-sub" id="stat-queries-sub">+<?php echo hsc((string)$queries_this); ?></div>
                    </div>
                    <div class="stat-card">
                        <div class="stat-value" id="stat-bytes"><?php echo format_bytes((int)$bytes_done); ?></div>
                        <div class="stat-label">Processed</div>
                        <div class="stat-sub" id="stat-bytes-sub">+<?php echo format_bytes((int)$bytes_this); ?></div>
                    </div>
                    <div class="stat-card">
                        <div class="stat-value" id="stat-throughput"><?php echo $throughput > 0 ? format_bytes((int)$throughput) . '/s' : '--'; ?></div>
                        <div class="stat-label">Throughput</div>
                        <div class="stat-sub" id="stat-eta">ETA: <?php echo hsc($eta); ?></div>
                    </div>
                    <?php if (is_numeric($pct_toto) && is_numeric($bytes_tota)): ?>
                    <div class="stat-card">
                        <div class="stat-value" id="stat-total"><?php echo format_bytes((int)$bytes_tota); ?></div>
                        <div class="stat-label">Total Size</div>
                    </div>
                    <?php endif; ?>
                </div>

                <!-- Old table data (hidden, kept for AJAX compatibility) -->
                <div class="stats-table-old" id="stats-table-old" style="display:none;">
                    <span id="old-lines_this"><?php echo hsc((string)$lines_this); ?></span>
                    <span id="old-lines_done"><?php echo hsc((string)$lines_done); ?></span>
                    <span id="old-lines_togo"><?php echo hsc((string)$lines_togo); ?></span>
                    <span id="old-lines_tota"><?php echo hsc((string)$lines_tota); ?></span>
                    <span id="old-queries_this"><?php echo hsc((string)$queries_this); ?></span>
                    <span id="old-queries_done"><?php echo hsc((string)$queries_done); ?></span>
                    <span id="old-queries_togo"><?php echo hsc((string)$queries_togo); ?></span>
                    <span id="old-queries_tota"><?php echo hsc((string)$queries_tota); ?></span>
                    <span id="old-bytes_this"><?php echo hsc((string)$bytes_this); ?></span>
                    <span id="old-bytes_done"><?php echo hsc((string)$bytes_done); ?></span>
                    <span id="old-bytes_togo"><?php echo hsc((string)$bytes_togo); ?></span>
                    <span id="old-bytes_tota"><?php echo hsc((string)$bytes_tota); ?></span>
                    <span id="old-kbytes_this"><?php echo hsc((string)$kbytes_this); ?></span>
                    <span id="old-kbytes_done"><?php echo hsc((string)$kbytes_done); ?></span>
                    <span id="old-kbytes_togo"><?php echo hsc((string)$kbytes_togo); ?></span>
                    <span id="old-kbytes_tota"><?php echo hsc((string)$kbytes_tota); ?></span>
                    <span id="old-mbytes_this"><?php echo hsc((string)$mbytes_this); ?></span>
                    <span id="old-mbytes_done"><?php echo hsc((string)$mbytes_done); ?></span>
                    <span id="old-mbytes_togo"><?php echo hsc((string)$mbytes_togo); ?></span>
                    <span id="old-mbytes_tota"><?php echo hsc((string)$mbytes_tota); ?></span>
                    <span id="old-pct_this"><?php echo hsc((string)$pct_this); ?></span>
                    <span id="old-pct_done"><?php echo hsc((string)$pct_done); ?></span>
                    <span id="old-pct_togo"><?php echo hsc((string)$pct_togo); ?></span>
                    <span id="old-pct_tota"><?php echo hsc((string)$pct_tota); ?></span>
                    <span id="old-pct_bar"><?php echo hsc($pct_bar); ?></span>
                </div>

                <?php
                // ===== FINISH / CONTINUE MESSAGES =====
                if ($is_finished) {
                    echo '<div class="inline-message success" style="margin-bottom:0.75rem;">🎉 <strong>Congratulations:</strong> End of file reached. Import completed successfully!</div>';
                    echo '<div class="inline-message warning" style="margin-bottom:0.75rem;">⚠️ <strong>IMPORTANT:</strong> Remove your dump file and this script from the server now!</div>';
                    echo '<div class="import-actions">';
                    echo '<a class="btn btn-outline" href="' . hsc($_SERVER['PHP_SELF']) . '">🏠 Back to Start</a>';
                    echo '</div>';
                    do_action('script_finished');
                    $error = true; // semi-error: script finished
                } else {
                    if ($delaypersession != 0) {
                        echo '<div class="inline-message info" style="margin-bottom:0.75rem;">⏳ Waiting <strong>' . $delaypersession . ' ms</strong> before starting next session...</div>';
                    }
                    if (!$ajax) {
                        echo '<script>window.setTimeout(function(){ location.href="' . hsc($_SERVER['PHP_SELF']) . '?start=' . $linenumber . '&fn=' . urlencode($curfilename) . '&foffset=' . $foffset . '&totalqueries=' . $totalqueries . '&delimiter=' . urlencode($delimiter) . '"; }, 500+' . $delaypersession . ');</script>';
                    }
                    echo '<div class="import-actions">';
                    echo '<a class="btn btn-primary" href="' . hsc($_SERVER['PHP_SELF']) . '?start=' . $linenumber . '&fn=' . urlencode($curfilename) . '&foffset=' . $foffset . '&totalqueries=' . $totalqueries . '&delimiter=' . urlencode($delimiter) . '">▶ Continue from line ' . $linenumber . '</a>';
                    echo '<a class="btn btn-danger" href="' . hsc($_SERVER['PHP_SELF']) . '">⏹ Stop Import</a>';
                    echo '</div>';
                    if (!$ajax) {
                        echo '<noscript><div class="inline-message info" style="margin-top:0.75rem;">Enable JavaScript for automatic continuation.</div></noscript>';
                    }
                }
                ?>
            </div>
            <?php
        } else {
            // Error occurred
            if (isset($input['start'])) {
                echo '<div class="import-dashboard">';
                echo '<div class="inline-message error">❌ Stopped on error</div>';
                echo '<div class="import-actions"><a class="btn btn-outline" href="' . hsc($_SERVER['PHP_SELF']) . '">🔄 Start from the beginning (DROP old tables before restarting)</a></div>';
                echo '</div>';
            }
        }
    }

    // ===== ERROR STATE: SHOW RESTART LINK =====
    if ($error && !isset($input['start'])) {
        echo '<div class="import-actions"><a class="btn btn-outline" href="' . hsc($_SERVER['PHP_SELF']) . '">🔄 Start from the beginning</a></div>';
    }

    // ===== CLEANUP =====
    if (isset($mysqli) && $mysqli) {
        $mysqli->close();
    }
    if (isset($file) && $file) {
        if (!$gzipmode) {
            fclose($file);
        } else {
            gzclose($file);
        }
    }
    ?>

    <div class="footer">&copy; 2025-2026 <a href="https://gnrs.gr/" target="_blank">Ilias Giannaros</a> &mdash; DB Migrator v<?php echo VERSION; ?> &mdash; <a href="https://gnrs.gr/" target="_blank">https://gnrs.gr/</a></div>

</div><!-- .app-container -->

<!-- Toast container -->
<div class="toast-container" id="toast-container"></div>

<?php do_action('end_of_body'); ?>

<script>
// ===== CONFIG TOGGLE =====
function toggleConfig() {
    var body = document.getElementById('config-body');
    var btn = document.querySelector('.config-toggle');
    if (body && btn) {
        var isOpen = body.classList.toggle('open');
        btn.setAttribute('aria-expanded', isOpen ? 'true' : 'false');
    }
}

// ===== UPLOAD DRAG & DROP =====
(function() {
    var area = document.getElementById('upload-area');
    if (!area) return;

    area.addEventListener('dragover', function(e) {
        e.preventDefault();
        e.stopPropagation();
        area.classList.add('drag-over');
    });

    area.addEventListener('dragleave', function(e) {
        e.preventDefault();
        e.stopPropagation();
        area.classList.remove('drag-over');
    });

    area.addEventListener('drop', function(e) {
        e.preventDefault();
        e.stopPropagation();
        area.classList.remove('drag-over');

        var files = e.dataTransfer.files;
        if (files.length > 0) {
            var input = document.getElementById('file-input');
            if (input) {
                input.files = files;
                document.getElementById('upload-form').submit();
            }
        }
    });
})();

// ===== TOAST NOTIFICATIONS =====
function showToast(message, type, duration) {
    type = type || 'info';
    duration = duration || 5000;

    var container = document.getElementById('toast-container');
    if (!container) return;

    var icons = {
        success: '✅',
        error:   '❌',
        warning: '⚠️',
        info:    'ℹ️'
    };

    var toast = document.createElement('div');
    toast.className = 'toast ' + type;
    toast.innerHTML = '<div class="toast-icon">' + (icons[type] || 'ℹ️') + '</div><div class="toast-message">' + message + '</div>';
    container.appendChild(toast);

    setTimeout(function() {
        toast.style.opacity = '0';
        toast.style.transition = 'opacity 0.3s ease';
        setTimeout(function() { toast.remove(); }, 300);
    }, duration);
}

// ===== AJAX IMPORT ENGINE =====
<?php
// Only output AJAX script if in import progress
if ($ajax && isset($input['start'])) {
    if (isset($input['ajaxrequest'])) {
        // XML response mode
        if (ob_get_level()) { ob_end_clean(); }
        create_xml_response();
        die;
    } else {
        create_ajax_script();
    }
}
?>

</script>

</body>
</html>

<?php
// ===== OUTPUT HANDLING =====
if ($error) {
    $out1 = ob_get_contents();
    if (ob_get_level()) { ob_end_clean(); }
    echo $out1;
    die;
}

// If Ajax enabled and in import progress, response already sent via create_ajax_script / create_xml_response

if (ob_get_level()) { ob_flush(); }

// ===== THE MAIN SCRIPT ENDS HERE =====

// ===== PLUGIN HANDLING (EXPERIMENTAL) =====

/**
 * Execute registered plugin actions for a given hook tag.
 */
function do_action(string $tag): void {
    global $plugin_actions;

    if (isset($plugin_actions[$tag]) && count($plugin_actions[$tag]) > 0) {
        foreach ($plugin_actions[$tag] as $action) {
            call_user_func_array($action, []);
        }
    }
}

/**
 * Register a plugin action for a given hook tag.
 */
function add_action(string $tag, callable $function): void {
    global $plugin_actions;
    $plugin_actions[$tag][] = $function;
}

// ===== AJAX UTILITIES =====

/**
 * Create XML response for AJAX polling.
 */
function create_xml_response(): void {
    global $linenumber, $foffset, $totalqueries, $curfilename, $delimiter,
           $lines_this, $lines_done, $lines_togo, $lines_tota,
           $queries_this, $queries_done, $queries_togo, $queries_tota,
           $bytes_this, $bytes_done, $bytes_togo, $bytes_tota,
           $kbytes_this, $kbytes_done, $kbytes_togo, $kbytes_tota,
           $mbytes_this, $mbytes_done, $mbytes_togo, $mbytes_tota,
           $pct_this, $pct_done, $pct_togo, $pct_tota, $pct_bar,
           $throughput, $eta;

    header('Content-Type: application/xml; charset=utf-8');
    header('Cache-Control: no-cache');

    echo '<?xml version="1.0" encoding="UTF-8"?>';
    echo '<root>';

    // Data for calculations
    echo '<linenumber>' . hsc((string)$linenumber) . '</linenumber>';
    echo '<foffset>' . hsc((string)$foffset) . '</foffset>';
    echo '<fn>' . hsc($curfilename) . '</fn>';
    echo '<totalqueries>' . hsc((string)$totalqueries) . '</totalqueries>';
    echo '<delimiter>' . hsc($delimiter) . '</delimiter>';

    // Results for page update (keeping legacy numbering for compatibility)
    echo '<elem1>' . hsc((string)$lines_this) . '</elem1>';
    echo '<elem2>' . hsc((string)$lines_done) . '</elem2>';
    echo '<elem3>' . hsc((string)$lines_togo) . '</elem3>';
    echo '<elem4>' . hsc((string)$lines_tota) . '</elem4>';
    echo '<elem5>' . hsc((string)$queries_this) . '</elem5>';
    echo '<elem6>' . hsc((string)$queries_done) . '</elem6>';
    echo '<elem7>' . hsc((string)$queries_togo) . '</elem7>';
    echo '<elem8>' . hsc((string)$queries_tota) . '</elem8>';
    echo '<elem9>' . hsc((string)$bytes_this) . '</elem9>';
    echo '<elem10>' . hsc((string)$bytes_done) . '</elem10>';
    echo '<elem11>' . hsc((string)$bytes_togo) . '</elem11>';
    echo '<elem12>' . hsc((string)$bytes_tota) . '</elem12>';
    echo '<elem13>' . hsc((string)$kbytes_this) . '</elem13>';
    echo '<elem14>' . hsc((string)$kbytes_done) . '</elem14>';
    echo '<elem15>' . hsc((string)$kbytes_togo) . '</elem15>';
    echo '<elem16>' . hsc((string)$kbytes_tota) . '</elem16>';
    echo '<elem17>' . hsc((string)$mbytes_this) . '</elem17>';
    echo '<elem18>' . hsc((string)$mbytes_done) . '</elem18>';
    echo '<elem19>' . hsc((string)$mbytes_togo) . '</elem19>';
    echo '<elem20>' . hsc((string)$mbytes_tota) . '</elem20>';
    echo '<elem21>' . hsc((string)$pct_this) . '</elem21>';
    echo '<elem22>' . hsc((string)$pct_done) . '</elem22>';
    echo '<elem23>' . hsc((string)$pct_togo) . '</elem23>';
    echo '<elem24>' . hsc((string)$pct_tota) . '</elem24>';
    echo '<elem_bar>' . hsc($pct_bar) . '</elem_bar>';

    // Additional modern fields
    echo '<throughput>' . hsc((string)$throughput) . '</throughput>';
    echo '<eta>' . hsc($eta) . '</eta>';

    echo '</root>';
}

/**
 * Create JavaScript for AJAX-based auto-refresh import.
 */
function create_ajax_script(): void {
    global $linenumber, $foffset, $totalqueries, $delaypersession, $curfilename, $delimiter;
    ?>
    <script>
    // ===== AJAX Import Engine =====

    function get_url(linenumber, fn, foffset, totalqueries, delimiter) {
        return "<?php echo hsc($_SERVER['PHP_SELF']); ?>?start=" + linenumber + "&fn=" + fn + "&foffset=" + foffset + "&totalqueries=" + totalqueries + "&delimiter=" + delimiter + "&ajaxrequest=true";
    }

    function get_xml_data(itemname, xmld) {
        var el = xmld.getElementsByTagName(itemname).item(0);
        if (!el) return '';
        return el.firstChild ? el.firstChild.nodeValue : '';
    }

    function makeRequest(url) {
        var http_request = false;
        if (window.XMLHttpRequest) {
            http_request = new XMLHttpRequest();
            if (http_request.overrideMimeType) {
                http_request.overrideMimeType('text/xml');
            }
        } else if (window.ActiveXObject) {
            try {
                http_request = new ActiveXObject('Msxml2.XMLHTTP');
            } catch(e) {
                try {
                    http_request = new ActiveXObject('Microsoft.XMLHTTP');
                } catch(e) {}
            }
        }
        if (!http_request) {
            showToast('Cannot create an XMLHTTP instance', 'error');
            return false;
        }
        http_request.onreadystatechange = function() { server_response(http_request); };
        http_request.open('GET', url, true);
        http_request.send(null);
    }

    function server_response(http_request) {
        if (http_request.readyState !== 4) return;

        if (http_request.status !== 200) {
            showToast('AJAX request failed (status ' + http_request.status + ')', 'error');
            return;
        }

        var r = http_request.responseXML;

        // If received HTML instead of XML, replace page
        if (!r || r.getElementsByTagName('root').length === 0) {
            var text = http_request.responseText;
            document.open();
            document.write(text);
            document.close();
            return;
        }

        // Update progress bar
        var pct = get_xml_data('elem22', r); // pct_done
        var fill = document.getElementById('progress-fill');
        var label = document.getElementById('progress-label');
        if (fill && pct) {
            fill.style.width = pct + '%';
            if (label) {
                label.textContent = pct + '%';
                label.className = 'progress-label' + (parseInt(pct) > 50 ? ' on-dark' : '');
            }
        }

        // Update stats
        updateStat('stat-lines', get_xml_data('elem2', r));       // lines_done
        updateStat('stat-lines-sub', 'session: +' + get_xml_data('elem1', r));
        updateStat('stat-queries', get_xml_data('elem6', r));     // queries_done
        updateStat('stat-queries-sub', 'session: +' + get_xml_data('elem5', r));

        // Throughput and ETA from new fields
        var throughput = get_xml_data('throughput', r);
        var eta = get_xml_data('eta', r);
        if (throughput) {
            updateStat('stat-throughput', throughput > 0 ? formatBytes(parseInt(throughput)) + '/s' : '--');
        }
        if (eta) {
            var etaEl = document.getElementById('stat-eta');
            if (etaEl) etaEl.textContent = 'ETA: ' + eta;
        }

        // Update status
        var statusEl = document.getElementById('import-status');
        if (statusEl) {
            var newLine = get_xml_data('linenumber', r);
            if (newLine) {
                statusEl.textContent = '⏳ Line ' + newLine;
            }
        }

        // Schedule next request
        var url_request = get_url(
            get_xml_data('linenumber', r),
            get_xml_data('fn', r),
            get_xml_data('foffset', r),
            get_xml_data('totalqueries', r),
            get_xml_data('delimiter', r)
        );

        window.setTimeout('makeRequest("' + url_request + '")', 500 + <?php echo (int)$delaypersession; ?>);
    }

    function updateStat(id, value) {
        var el = document.getElementById(id);
        if (el && value) el.textContent = value;
    }

    function formatBytes(bytes) {
        if (bytes === 0) return '0 B';
        var units = ['B', 'KB', 'MB', 'GB', 'TB'];
        var i = Math.floor(Math.log(bytes) / Math.log(1024));
        if (i >= units.length) i = units.length - 1;
        return (bytes / Math.pow(1024, i)).toFixed(i > 0 ? 2 : 0) + ' ' + units[i];
    }

    // Start first AJAX request
    var url_request = get_url(
        <?php echo $linenumber . ', "' . urlencode($curfilename) . '", ' . $foffset . ', ' . $totalqueries . ', "' . urlencode($delimiter) . '"'; ?>
    );
    window.setTimeout('makeRequest("' + url_request + '")', 500 + <?php echo (int)$delaypersession; ?>);
    </script>
    <?php
}
