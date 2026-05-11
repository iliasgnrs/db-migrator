# DB Migrator (BigDump) Improvement Plan

## Overview

This plan outlines improvements to [`db_migrator.php`](../db_migrator.php) (BigDump v0.37b), a staggered MySQL dump importer. Three key areas: PHP 8+ compatibility, large database support, and modern UI.

---

## 1. PHP 8+ Compatibility

### Analysis
The script claims PHP8 compatibility in its changelog, but several areas need hardening for PHP 8.0–8.4+:

| Issue | Location | Risk | Fix |
|-------|----------|------|-----|
| `sizeof()` alias usage | Lines 404, 436 | Low - deprecated style | Replace with `count()` |
| `while (false !== ($files[] = readdir(...)))` | Line 432 | Medium - creates `false` array element in PHP 8.1+ | Refactor to avoid appending `false` |
| `htmlentities()` without charset | Lines 409, 776 | Low - default charset may differ | Add explicit `'UTF-8'` charset parameter |
| `@` error suppression on critical ops | Lines 117, 118, 121, 365, 500 | Low - masks errors | Replace with proper checks where possible |
| `$_REQUEST` superglobal usage | Lines 125–129, 350, 381, etc. | Medium - security + EDI deprecation | Replace with `$_GET`/`$_POST` and add input validation |
| Missing type declarations | Throughout | Low - no strict types | Add `declare(strict_types=1)` and parameter/return types |
| `mysqli_report(MYSQLI_REPORT_OFF)` | Line 402 | Low - still valid | Keep, but verify behavior |
| Undefined variable `$mysqli` access | Line 933 | Medium - accessed even if connection failed | Guard with `isset()` |

### Tasks
- [ ] **1.1** Replace deprecated `sizeof()` with `count()`
- [ ] **1.2** Refactor the `readdir()` loop to prevent `false` being appended to `$files` array
- [ ] **1.3** Add explicit charset parameter to all `htmlentities()` calls
- [ ] **1.4** Replace `$_REQUEST` with `$_GET`/`$_POST` and add proper input validation/sanitization
- [ ] **1.5** Guard undefined variable access (`$mysqli`, `$file`, etc.) with `isset()` before use
- [ ] **1.6** Add `declare(strict_types=1)` where safe, add parameter/return type hints to functions
- [ ] **1.7** Replace `@` error suppression on critical operations with proper error handling
- [ ] **1.8** Test with PHP 8.0, 8.1, 8.2, 8.3, 8.4 for any deprecation notices

---

## 2. Large Database Support

### Analysis
The current default of `$linespersession = 3000` and `DATA_CHUNK_LENGTH = 16384` is conservative for shared hosting from 2003. Modern servers can handle much more:

| Setting | Current | Recommended | Rationale |
|---------|---------|-------------|-----------|
| `$linespersession` | 3000 | 10000 (configurable) | Modern servers have higher time/execution limits |
| `DATA_CHUNK_LENGTH` | 16384 (16KB) | 65536 (64KB) or configurable | Larger read chunks reduce I/O overhead |
| `$max_query_lines` | 300 | 1000 | Extended inserts from mysqldump often exceed 300 lines |
| `$delaypersession` | 0 | Keep 0 default | No wait between sessions by default |

### Key Improvements
- **Auto-adjust `linespersession`** based on server capabilities (check `max_execution_time`, memory)
- **Memory-efficient reading** for multi-gigabyte files — avoid loading entire lines into memory unnecessarily
- **Better progress estimation** — track bytes processed vs total for both gzipped and uncompressed files
- **Resume from exact position** — ensure zero data loss/corruption on very large imports
- **Batch INSERT rewriting** — optionally rewrite multiple single INSERTs into extended INSERTs for speed

### Tasks
- [ ] **2.1** Increase default `$linespersession` to 10000 and `DATA_CHUNK_LENGTH` to 65536
- [ ] **2.2** Increase default `$max_query_lines` to 1000 to handle extended inserts
- [ ] **2.3** Add auto-detection of PHP `max_execution_time` to dynamically adjust session size
- [ ] **2.4** Add option to auto-detect optimal settings based on available memory (`memory_limit`)
- [ ] **2.5** Add a "performance profile" dropdown in UI: Low/Medium/High/Ultra
- [ ] **2.6** Improve progress/ETA calculation — estimate remaining time based on throughput
- [ ] **2.7** Ensure cleanup routines work correctly for multi-gigabyte files (temp files, memory)

---

## 3. Modern GUI

### Analysis
The current UI uses early-2000s HTML with inline CSS, table-based layout, fixed 780px width, and dated color schemes. Needs complete modernization.

### Design Goals
- **Responsive** — works on mobile, tablet, and desktop
- **Clean & professional** — modern color palette, proper typography
- **Accessible** — proper contrast, focus states, ARIA labels
- **User-friendly** — clear file listing, intuitive import flow, real-time progress
- **Self-contained** — no external dependencies (no CDN, no build steps) for portability

### Proposed UI Layout

```
┌─────────────────────────────────────────────────────┐
│ 🗄️  DB Migrator — Staggered MySQL Dump Importer    │
│ v0.38                                                │
├─────────────────────────────────────────────────────┤
│ [Configuration Panel - collapsible]                  │
│  Server: localhost  │  DB: mydb  │  User: root      │
│  Charset: utf8      │  Session: 10,000 lines        │
├─────────────────────────────────────────────────────┤
│ [File Listing / Upload Area]                         │
│ ┌─────────────────────────────────────────────────┐ │
│ │  📁 my_dump.sql      245 MB  2024-01-15  Import │ │
│ │  📁 another_dump.gz  1.2 GB  2024-01-16  Import │ │
│ │  [Upload New File]  [Drag & Drop Zone]           │ │
│ └─────────────────────────────────────────────────┘ │
├─────────────────────────────────────────────────────┤
│ [Import Progress - visible during import]            │
│ ┌─────────────────────────────────────────────────┐ │
│ │  ████████████████░░░░░░░░░░░░  62%              │ │
│ │  Processing: my_dump.sql                         │ │
│ │  Lines: 18,450 / 30,000  │  Queries: 1,230      │ │
│ │  Throughput: 2.4 MB/s  │  ETA: ~45 seconds      │ │
│ │  [⏹ Stop Import]                                │ │
│ └─────────────────────────────────────────────────┘ │
└─────────────────────────────────────────────────────┘
```

### CSS Strategy
- Use **modern CSS** (Grid, Flexbox, CSS Variables, transitions) — no framework needed
- Define CSS variables for theming at the top
- Mobile-first responsive design
- Smooth transitions for progress updates
- Dark mode support via `prefers-color-scheme` media query (optional enhancement)

### Tasks
- [ ] **3.1** Replace all inline/embedded CSS with a modern CSS system using CSS variables
- [ ] **3.2** Replace table-based layout with CSS Grid/Flexbox
- [ ] **3.3** Implement responsive design (mobile, tablet, desktop breakpoints)
- [ ] **3.4** Redesign file listing as a card/sheet UI with file type icons
- [ ] **3.5** Redesign the upload area with drag-and-drop support
- [ ] **3.6** Replace the progress statistics table with a visual dashboard
- [ ] **3.7** Add a real animated progress bar (currently a thin `<div>`)
- [ ] **3.8** Add throughput/ETA display during import
- [ ] **3.9** Add configuration panel with inline editing (collapsible)
- [ ] **3.10** Improve typography with system font stack
- [ ] **3.11** Add success/error notification toasts instead of inline messages
- [ ] **3.12** Ensure AJAX progress updates still work with the new UI
- [ ] **3.13** Test across modern browsers (Chrome, Firefox, Edge, Safari)

---

## Architecture Diagram

```mermaid
flowchart TD
    A[Browser] --> B[db_migrator.php]
    B --> C{Request Type?}
    C -->|Initial| D[Upload Form / File List]
    C -->|Import Start| E[Import Engine]
    C -->|AJAX Poll| F[XML Response]
    
    E --> G[Open dump file .sql/.gz/.csv]
    G --> H[Read chunk from file pointer]
    H --> I{End of query?}
    I -->|No| H
    I -->|Yes| J{Valid SQL?}
    J -->|No| K[Log error]
    J -->|Yes| L[Execute via mysqli]
    L --> M{More lines in session?}
    M -->|Yes| H
    M -->|No| N[Return progress + auto-refresh]
    
    F --> O[Return XML stats]
    O --> P[AJAX handler updates DOM]
    P --> Q{Import complete?}
    Q -->|No| R[Continue polling]
    Q -->|Yes| S[Show completion]
    
    D --> T{User action}
    T -->|Upload file| U[File upload handler]
    T -->|Start import| V[Redirect to import]
    T -->|Delete file| W[Delete handler]
```

---

## Implementation Order

The tasks should be implemented in this order to minimize risk:

1. **PHP 8+ fixes** (Section 1) — foundation changes, no functionality altered
2. **Large DB support** (Section 2) — settings adjustments first, then algorithm improvements
3. **Modern GUI** (Section 3) — visual overhaul last, reusing the refactored backend

---

## Risk Assessment

| Risk | Impact | Mitigation |
|------|--------|------------|
| PHP 8+ changes break edge cases | Medium | Keep backward-compatible patterns; test each change |
| Larger session sizes cause timeouts | Medium | Add auto-detection of server limits |
| GUI overhaul breaks AJAX functionality | High | Keep AJAX response format intact; test thoroughly |
| Drag-and-drop upload browser incompatibility | Low | Fall back to standard file input |
