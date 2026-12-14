# Referensi tool agen

Dokumen ini menjelaskan setiap tool (function calling) yang dapat dipanggil model AI di TRACE: nama, parameter, batasan, dan bentuk hasilnya. Isi tabel diambil langsung dari deklarasi tool di kode, sehingga nama dan batas parameternya sama dengan yang dikirim ke penyedia model.

Ada dua kelompok tool:

- **Agen QA browser** (5 tool), dideklarasikan di `App\Services\GuidedBrowserReview::tools()`.
- **Agen perbaikan kode** (13 tool), dideklarasikan di `App\Services\NativeRepair::tools()`.

> Catatan: bila deklarasi tool di kode berubah, perbarui dokumen ini. Test `tests/Unit/AgentToolDeclarationsTest.php` akan gagal bila nama tool atau parameter wajib berubah tanpa dokumen ini ikut diperbarui.

## Daftar isi

- [Alur pemanggilan tool](#alur-pemanggilan-tool)
- [Format error tool](#format-error-tool)
- [Agen QA browser](#agen-qa-browser)
  - [`navigate`](#navigate)
  - [`inspect_page`](#inspect_page)
  - [`interact`](#interact)
  - [`report_bug`](#report_bug)
  - [`finish_qa`](#finish_qa)
- [Agen perbaikan kode](#agen-perbaikan-kode)
  - [`search_source`](#search_source)
  - [`read_source`](#read_source)
  - [`read_files`](#read_files)
  - [`stage_edit`](#stage_edit)
  - [`stage_edits`](#stage_edits)
  - [`write_file`](#write_file)
  - [`sandbox_exec`](#sandbox_exec)
  - [`sandbox_http_check`](#sandbox_http_check)
  - [`candidate_diff`](#candidate_diff)
  - [`verification_capability`](#verification_capability)
  - [`stage_regression`](#stage_regression)
  - [`verify_candidate`](#verify_candidate)
  - [`finish_repair`](#finish_repair)

## Alur pemanggilan tool

```mermaid
sequenceDiagram
    participant U as Pengguna
    participant A as Aplikasi TRACE
    participant M as Model AI
    participant W as Browser worker / Docker sandbox
    U->>A: Start check and fix (run setup + guidance)
    A->>M: Prompt sistem + observasi awal + daftar tool
    loop sampai finish_qa / finish_repair atau batas langkah
        M-->>A: tool_call(nama, argumen JSON)
        A->>A: Validasi argumen (tipe, panjang, origin, field password)
        alt argumen valid
            A->>W: Jalankan aksi
            W-->>A: Observasi / hasil perintah
            A->>A: Simpan run_steps + bukti
        else argumen ditolak
            A->>A: Bentuk error terstruktur + corrective_hint
        end
        A->>M: tool_result (JSON)
    end
    A-->>U: Temuan, verifikasi sandbox, draft pull request
```

Setiap pemanggilan tool dicatat sebagai langkah di tabel `run_steps` dan tampil di bagian **Model activity** dan **Run timeline** pada halaman detail run.

## Format error tool

Jika argumen tidak valid, tool tidak dijalankan. Model menerima objek error dengan bentuk tetap supaya dapat memperbaiki argumen yang sama pada langkah berikutnya:

```json
{
  "code": "password_field_blocked",
  "error": "input[type=\"password\"] is protected by TRACE credential policy and cannot be filled via interact.",
  "field": "role_or_selector",
  "actual": "e3-4",
  "limit_or_allowed": "Non-password controls only (text, email, tel, search, textarea, select)",
  "corrective_hint": "Do not call or retry fill on password fields. If authentication.pre_authenticated is true, the harness already signed in."
}
```

| Field | Arti |
|---|---|
| `code` | Kode error singkat yang stabil, misalnya `invalid_arguments`, `password_field_blocked`, `stale_element_ref`, `blocked_sensitive_control`, `unvisited_navigate_url`, `worker_policy_rejected`, `edit_path_unavailable`, `empty_candidate`, `verification_budget`, `credential_like_content`, `sandbox_unavailable`. |
| `error` | Penjelasan untuk manusia. |
| `field` | Argumen yang bermasalah. |
| `actual` | Nilai (atau ringkasan nilai) yang dikirim model. |
| `limit_or_allowed` | Batas atau nilai yang diizinkan. |
| `corrective_hint` | Instruksi perbaikan yang harus diikuti model pada panggilan berikutnya. |

## Agen QA browser

Sumber: `App\Services\GuidedBrowserReview::tools()`. Dipakai saat agen menjelajahi website target di Chromium terisolasi. Batas langkah memakai `AUTOQA_MAX_STEPS` (bawaan 40), dikali dua untuk review *Extended*, dengan batas atas 100.

| Tool | Fungsi |
|---|---|
| [`navigate`](#navigate) | Open a visible same-origin link or a previously visited page from this session. Returns fresh browser observations. |
| [`inspect_page`](#inspect_page) | Read the current accessibility tree and inspect desktop (1024x768) and narrow (375x812) viewport screenshots. Takes no arguments. |
| [`interact`](#interact) | Interact with one visible control from the latest controls array. Fill works for text, email, textarea, and <select> dropdowns using ordinary synthetic text only; NEVER call fill on input[type=password]. |
| [`report_bug`](#report_bug) | Record one observed defect whose reproduction and proposed fix follow from live browser evidence. Prerequisite: call navigate, inspect_page, or interact before calling report_bug. |
| [`finish_qa`](#finish_qa) | Complete the browser review with a summary of checked flows, blockers, and untested areas. |

### `navigate`

Open a visible same-origin link or a previously visited page from this session. Returns fresh browser observations.

**Input**

| Parameter | Tipe | Wajib | Batasan | Keterangan |
|---|---|---|---|---|
| `url` | `string` | ya | - | Same-origin URL from controls[*].read_only_url or a previously visited page in this session (max 1024 chars). |

**Output**

Observasi browser terbaru: URL, judul, daftar `controls` yang terlihat (dengan `ref` seperti `e2-7`), serta `passive_errors` dari console dan jaringan.

<details>
<summary>Deklarasi JSON schema lengkap</summary>

```json
{
  "type": "object",
  "properties": {
    "url": {
      "type": "string",
      "description": "Same-origin URL from controls[*].read_only_url or a previously visited page in this session (max 1024 chars)."
    }
  },
  "required": [
    "url"
  ],
  "additionalProperties": false
}
```

</details>

### `inspect_page`

Read the current accessibility tree and inspect desktop (1024x768) and narrow (375x812) viewport screenshots. Takes no arguments.

**Input**

Tool ini tidak menerima argumen.

**Output**

Pohon aksesibilitas halaman dan dua screenshot (desktop 1024x768 dan mobile 375x812) yang dikirim ke model sebagai gambar.

<details>
<summary>Deklarasi JSON schema lengkap</summary>

```json
{
  "type": "object",
  "properties": {},
  "required": [],
  "additionalProperties": false
}
```

</details>

### `interact`

Interact with one visible control from the latest controls array. Fill works for text, email, textarea, and <select> dropdowns using ordinary synthetic text only; NEVER call fill on input[type=password].

**Input**

| Parameter | Tipe | Wajib | Batasan | Keterangan |
|---|---|---|---|---|
| `action` | `string` | ya | salah satu: `click`, `fill`, `hover`, `scroll`, `press` | Interaction type: 'click', 'fill' (for text, email, textarea, and <select> dropdowns), 'hover', 'scroll', or 'press'. |
| `role_or_selector` | `string` | ya | - | EXACT element id (e.g. 'e2-7') copied verbatim from the latest controls array. NEVER pass a CSS selector, XPath, label text, or ARIA role. |
| `value` | `string` | tidak | - | Required for fill (ordinary synthetic text <= 300 chars; for <select>, pass an exact option text or value from controls[*].options; NEVER call fill on input[type=password]) and press (EXACT key: Enter, Tab, Escape, Space, ArrowDown, or ArrowUp). Omit for click/hover/scroll. |

**Output**

Observasi browser setelah aksi dijalankan. Jika `ref` sudah tidak berlaku, tool mengembalikan error `stale_element_ref`.

<details>
<summary>Deklarasi JSON schema lengkap</summary>

```json
{
  "type": "object",
  "properties": {
    "action": {
      "type": "string",
      "enum": [
        "click",
        "fill",
        "hover",
        "scroll",
        "press"
      ],
      "description": "Interaction type: 'click', 'fill' (for text, email, textarea, and <select> dropdowns), 'hover', 'scroll', or 'press'."
    },
    "role_or_selector": {
      "type": "string",
      "description": "EXACT element id (e.g. 'e2-7') copied verbatim from the latest controls array. NEVER pass a CSS selector, XPath, label text, or ARIA role."
    },
    "value": {
      "type": "string",
      "description": "Required for fill (ordinary synthetic text <= 300 chars; for <select>, pass an exact option text or value from controls[*].options; NEVER call fill on input[type=password]) and press (EXACT key: Enter, Tab, Escape, Space, ArrowDown, or ArrowUp). Omit for click/hover/scroll."
    }
  },
  "required": [
    "action",
    "role_or_selector"
  ],
  "additionalProperties": false
}
```

</details>

### `report_bug`

Record one observed defect whose reproduction and proposed fix follow from live browser evidence. Prerequisite: call navigate, inspect_page, or interact before calling report_bug.

**Input**

| Parameter | Tipe | Wajib | Batasan | Keterangan |
|---|---|---|---|---|
| `title` | `string` | ya | - | Concise defect title (1..180 chars, non-empty). |
| `severity` | `string` | ya | salah satu: `critical`, `high`, `medium`, `low` | Defect severity: critical, high, medium, or low. |
| `category` | `string` | ya | salah satu: `ui`, `functional`, `console_error`, `network_error` | Defect category: ui, functional, console_error, or network_error. |
| `reproduction_steps` | `array<string>` | ya | - | Ordered list of 1..10 concise non-empty reproduction steps (each <= 500 chars). |
| `root_cause_analysis` | `string` | ya | - | Concrete root-cause analysis grounded in observed browser evidence (1..1600 chars, non-empty). |
| `suggested_code_fix` | `string` | ya | - | Actionable code fix grounded in observed behavior or supplied source excerpts (1..2200 chars, non-empty). |

**Output**

Temuan disimpan beserta screenshot sebagai bukti.

```json
{
  "recorded": true,
  "passive_errors": []
}
```

<details>
<summary>Deklarasi JSON schema lengkap</summary>

```json
{
  "type": "object",
  "properties": {
    "title": {
      "type": "string",
      "description": "Concise defect title (1..180 chars, non-empty)."
    },
    "severity": {
      "type": "string",
      "enum": [
        "critical",
        "high",
        "medium",
        "low"
      ],
      "description": "Defect severity: critical, high, medium, or low."
    },
    "category": {
      "type": "string",
      "enum": [
        "ui",
        "functional",
        "console_error",
        "network_error"
      ],
      "description": "Defect category: ui, functional, console_error, or network_error."
    },
    "reproduction_steps": {
      "type": "array",
      "description": "Ordered list of 1..10 concise non-empty reproduction steps (each <= 500 chars).",
      "items": {
        "type": "string",
        "description": "One concise non-empty reproduction step (1..500 chars)."
      }
    },
    "root_cause_analysis": {
      "type": "string",
      "description": "Concrete root-cause analysis grounded in observed browser evidence (1..1600 chars, non-empty)."
    },
    "suggested_code_fix": {
      "type": "string",
      "description": "Actionable code fix grounded in observed behavior or supplied source excerpts (1..2200 chars, non-empty)."
    }
  },
  "required": [
    "title",
    "severity",
    "category",
    "reproduction_steps",
    "root_cause_analysis",
    "suggested_code_fix"
  ],
  "additionalProperties": false
}
```

</details>

### `finish_qa`

Complete the browser review with a summary of checked flows, blockers, and untested areas.

**Input**

| Parameter | Tipe | Wajib | Batasan | Keterangan |
|---|---|---|---|---|
| `summary` | `string` | ya | - | Required concise summary (1..1600 chars). |

**Output**

Review browser ditutup dan ringkasan disimpan pada run.

```json
{
  "completed": true,
  "passive_errors": []
}
```

<details>
<summary>Deklarasi JSON schema lengkap</summary>

```json
{
  "type": "object",
  "properties": {
    "summary": {
      "type": "string",
      "description": "Required concise summary (1..1600 chars)."
    }
  },
  "required": [
    "summary"
  ],
  "additionalProperties": false
}
```

</details>

## Agen perbaikan kode

Sumber: `App\Services\NativeRepair::tools()`. Dipakai saat mode *Check and fix* menyusun dan memverifikasi patch. Batas per run: 240 pemanggilan tool, 80 giliran model, berkas maks. 512 KiB (lockfile 1,5 MiB), dan 12 digest kandidat yang boleh diverifikasi.

| Tool | Fungsi |
|---|---|
| [`search_source`](#search_source) | Find repository paths matching a query, or search for literal text inside 1..16 specific paths. Pass an empty query "" (with optional prefix) to list repository paths. |
| [`read_source`](#read_source) | Read 1..800 numbered lines of an eligible source, manifest, config, migration, or test file at the pinned revision. Defaults to start=1 and lines=250. |
| [`read_files`](#read_files) | Batch read 1..12 repository files in a single tool call to minimize API turns. Preferred over multiple sequential read_source calls. |
| [`stage_edit`](#stage_edit) | Replace a unique exact snippet in an eligible application, config, migration, or manifest file within the isolated proposal. Prerequisite: read the target file via preloaded_files, read_files, or read_source first. |
| [`stage_edits`](#stage_edits) | Batch 1..20 anchored edits across one or more files in a single turn to apply comprehensive multi-file repairs efficiently. |
| [`write_file`](#write_file) | Create a new eligible application, component, page, middleware, config, style, script, migration, or test file, OR write complete updated content for an existing file (1..131072 bytes). |
| [`sandbox_exec`](#sandbox_exec) | Primary verification & package tool: execute an allowlisted engineering command inside the isolated disposable Docker sandbox across any detected stack (composer, npm, pnpm, yarn, npx, node --check/--test, php -l/artisan/vendor/bin/*, python3/pytest/pip/ruff/mypy, go, cargo, bundle/rspec). Fresh snapshots omit installed dependency folders (node_modules/, vendor/), so follow the Stack Playbook install/upgrade command first when applicable. Automatically syncs staged edits & tests into the sandbox and captures updated manifests/lockfiles back into the proposal. |
| [`sandbox_http_check`](#sandbox_http_check) | Auto-detect the app runtime (Plain HTML static server, Vite/React/Next.js/Nuxt/Node, PHP/Laravel, or Python/Django) inside an isolated --network none container on loopback and inspect live HTTP status codes, security headers, and rendered titles across 1..8 relative paths. |
| [`candidate_diff`](#candidate_diff) | Inspect the current isolated candidate diff across all staged files. Takes no parameters. |
| [`verification_capability`](#verification_capability) | Discover supported isolated verification methods (interactive_sandbox AND optional legacy 6-gate runner), prerequisites, and any blockers. Takes no parameters. |
| [`stage_regression`](#stage_regression) | Add a new regression test matching the repository's stack convention (e.g. tests/Feature/*Test.php, tests/*.test.ts, src/**/*.test.tsx, tests/test_*.py, *_test.go, spec/*_spec.rb). Stage this BEFORE running the test suite in sandbox_exec so the new test executes and is verified. |
| [`verify_candidate`](#verify_candidate) | Legacy prebuilt 6-gate runner ONLY when verification_capability.method !== "unavailable". Do NOT call this when interactive_sandbox.available is true and method is "unavailable" — use sandbox_exec and sandbox_http_check instead. |
| [`finish_repair`](#finish_repair) | Summarize evidence-based diagnosis, list every addressed finding ID, and document any genuinely unfixable external-only findings. Call finish_repair on its own after all edits and checks. |

### `search_source`

Find repository paths matching a query, or search for literal text inside 1..16 specific paths. Pass an empty query "" (with optional prefix) to list repository paths.

**Input**

| Parameter | Tipe | Wajib | Batasan | Keterangan |
|---|---|---|---|---|
| `query` | `string` | ya | - | Literal case-insensitive substring to search (max 120 bytes). Required non-empty (1..120 bytes) when paths is provided; pass "" without paths to list paths. |
| `prefix` | `string` | tidak | - | Optional path prefix filter (max 160 bytes) when listing repository paths without paths. |
| `paths` | `array<string>` | tidak | - | Optional list of 1..16 exact repository file paths to search for literal query text. Requires a non-empty query. |

**Output**

Daftar baris yang cocok (maks. 80) atau daftar path repositori bila `query` kosong.

```json
{
  "matches": [
    {
      "path": "app/Http/Middleware/SecurityHeaders.php",
      "line": 21,
      "excerpt": "$response->headers->set('Content-Security-Policy', ..."
    }
  ],
  "truncated": false
}
```

<details>
<summary>Deklarasi JSON schema lengkap</summary>

```json
{
  "type": "object",
  "properties": {
    "query": {
      "type": "string",
      "description": "Literal case-insensitive substring to search (max 120 bytes). Required non-empty (1..120 bytes) when paths is provided; pass \"\" without paths to list paths."
    },
    "prefix": {
      "type": "string",
      "description": "Optional path prefix filter (max 160 bytes) when listing repository paths without paths."
    },
    "paths": {
      "type": "array",
      "description": "Optional list of 1..16 exact repository file paths to search for literal query text. Requires a non-empty query.",
      "items": {
        "type": "string",
        "description": "Exact repository file path (1..512 bytes)."
      }
    }
  },
  "required": [
    "query"
  ]
}
```

</details>

### `read_source`

Read 1..800 numbered lines of an eligible source, manifest, config, migration, or test file at the pinned revision. Defaults to start=1 and lines=250.

**Input**

| Parameter | Tipe | Wajib | Batasan | Keterangan |
|---|---|---|---|---|
| `path` | `string` | ya | - | Exact repository file path (1..512 bytes, non-empty) from repository_paths or search_source. |
| `start` | `integer` | tidak | - | Optional 1-based starting line number (integer >= 1 and <= total_lines). Defaults to 1. |
| `lines` | `integer` | tidak | - | Optional number of lines to read (integer 1..800). Defaults to 250. |

**Output**

Potongan isi berkas mulai baris `start`.

```json
{
  "path": "routes/web.php",
  "start": 1,
  "total_lines": 48,
  "text": "<?php\n..."
}
```

<details>
<summary>Deklarasi JSON schema lengkap</summary>

```json
{
  "type": "object",
  "properties": {
    "path": {
      "type": "string",
      "description": "Exact repository file path (1..512 bytes, non-empty) from repository_paths or search_source."
    },
    "start": {
      "type": "integer",
      "description": "Optional 1-based starting line number (integer >= 1 and <= total_lines). Defaults to 1."
    },
    "lines": {
      "type": "integer",
      "description": "Optional number of lines to read (integer 1..800). Defaults to 250."
    }
  },
  "required": [
    "path"
  ]
}
```

</details>

### `read_files`

Batch read 1..12 repository files in a single tool call to minimize API turns. Preferred over multiple sequential read_source calls.

**Input**

| Parameter | Tipe | Wajib | Batasan | Keterangan |
|---|---|---|---|---|
| `paths` | `array<string>` | ya | - | List of 1..12 exact repository file paths to read in one batch. |
| `max_lines_per_file` | `integer` | tidak | - | Optional max lines per file (integer 1..800). Defaults to 300. |

**Output**

Isi beberapa berkas sekaligus; path yang tidak ada dicantumkan di `unavailable`.

```json
{
  "files": [
    {
      "path": "routes/web.php",
      "text": "<?php\n..."
    }
  ],
  "unavailable": []
}
```

<details>
<summary>Deklarasi JSON schema lengkap</summary>

```json
{
  "type": "object",
  "properties": {
    "paths": {
      "type": "array",
      "description": "List of 1..12 exact repository file paths to read in one batch.",
      "items": {
        "type": "string",
        "description": "Exact repository file path (1..512 bytes)."
      }
    },
    "max_lines_per_file": {
      "type": "integer",
      "description": "Optional max lines per file (integer 1..800). Defaults to 300."
    }
  },
  "required": [
    "paths"
  ]
}
```

</details>

### `stage_edit`

Replace a unique exact snippet in an eligible application, config, migration, or manifest file within the isolated proposal. Prerequisite: read the target file via preloaded_files, read_files, or read_source first.

**Input**

| Parameter | Tipe | Wajib | Batasan | Keterangan |
|---|---|---|---|---|
| `path` | `string` | ya | - | Exact path of an eligible file already read and not in reserved_paths (1..512 bytes). |
| `before` | `string` | ya | - | Exact verbatim snippet currently in the file (1..32000 bytes, non-empty) with a unique match (1 occurrence). |
| `after` | `string` | ya | - | Replacement text (0..64000 bytes, must differ from before and produce a safe non-empty change). |
| `finding_ids` | `array<integer>` | ya | - | Non-empty list of 1..50 valid integer finding IDs from findings[*].id supported by this edit. |

**Output**

Edit ditambahkan ke kandidat patch. `digest` berubah setiap kali isi kandidat berubah.

```json
{
  "staged": true,
  "path": "app/Http/Middleware/SecurityHeaders.php",
  "digest": "sha256:..."
}
```

<details>
<summary>Deklarasi JSON schema lengkap</summary>

```json
{
  "type": "object",
  "properties": {
    "path": {
      "type": "string",
      "description": "Exact path of an eligible file already read and not in reserved_paths (1..512 bytes)."
    },
    "before": {
      "type": "string",
      "description": "Exact verbatim snippet currently in the file (1..32000 bytes, non-empty) with a unique match (1 occurrence)."
    },
    "after": {
      "type": "string",
      "description": "Replacement text (0..64000 bytes, must differ from before and produce a safe non-empty change)."
    },
    "finding_ids": {
      "type": "array",
      "description": "Non-empty list of 1..50 valid integer finding IDs from findings[*].id supported by this edit.",
      "items": {
        "type": "integer",
        "description": "Valid integer finding ID from findings[*].id."
      }
    }
  },
  "required": [
    "path",
    "before",
    "after",
    "finding_ids"
  ]
}
```

</details>

### `stage_edits`

Batch 1..20 anchored edits across one or more files in a single turn to apply comprehensive multi-file repairs efficiently.

**Input**

| Parameter | Tipe | Wajib | Batasan | Keterangan |
|---|---|---|---|---|
| `edits` | `array<object>` | ya | - | Ordered list of 1..20 edits to apply sequentially. |
| `edits[].path` | `string` | ya | - | Exact path of an eligible file already read and not in reserved_paths. |
| `edits[].before` | `string` | ya | - | Exact verbatim snippet (1..32000 bytes) matching once. |
| `edits[].after` | `string` | ya | - | Replacement snippet (0..64000 bytes). |
| `edits[].finding_ids` | `array<integer>` | ya | - | 1..50 valid integer finding IDs supported by this edit. |

**Output**

Semua edit diterapkan secara atomik; bila satu gagal, tidak ada yang diterapkan.

```json
{
  "staged": true,
  "staged_paths": [
    "app/Http/Middleware/SecurityHeaders.php"
  ],
  "digest": "sha256:..."
}
```

<details>
<summary>Deklarasi JSON schema lengkap</summary>

```json
{
  "type": "object",
  "properties": {
    "edits": {
      "type": "array",
      "description": "Ordered list of 1..20 edits to apply sequentially.",
      "items": {
        "type": "object",
        "properties": {
          "path": {
            "type": "string",
            "description": "Exact path of an eligible file already read and not in reserved_paths."
          },
          "before": {
            "type": "string",
            "description": "Exact verbatim snippet (1..32000 bytes) matching once."
          },
          "after": {
            "type": "string",
            "description": "Replacement snippet (0..64000 bytes)."
          },
          "finding_ids": {
            "type": "array",
            "description": "1..50 valid integer finding IDs supported by this edit.",
            "items": {
              "type": "integer",
              "description": "Valid integer finding ID from findings[*].id."
            }
          }
        },
        "required": [
          "path",
          "before",
          "after",
          "finding_ids"
        ]
      }
    }
  },
  "required": [
    "edits"
  ]
}
```

</details>

### `write_file`

Create a new eligible application, component, page, middleware, config, style, script, migration, or test file, OR write complete updated content for an existing file (1..131072 bytes).

**Input**

| Parameter | Tipe | Wajib | Batasan | Keterangan |
|---|---|---|---|---|
| `path` | `string` | ya | - | Exact safe path inside permitted scope (e.g. index.html, src/components/Header.tsx, app/Http/Middleware/SecurityHeaders.php, next.config.mjs, package.json, composer.json, tests/...). |
| `content` | `string` | ya | - | Complete UTF-8 file content (1..131072 bytes, non-empty, no secrets/credentials). |
| `finding_ids` | `array<integer>` | ya | - | Non-empty list of 1..50 valid integer finding IDs from findings[*].id supported by this file. |

**Output**

Berkas baru atau isi lengkap pengganti ditambahkan ke kandidat.

```json
{
  "staged": true,
  "path": "tests/Feature/SecurityHeadersTest.php",
  "digest": "sha256:..."
}
```

<details>
<summary>Deklarasi JSON schema lengkap</summary>

```json
{
  "type": "object",
  "properties": {
    "path": {
      "type": "string",
      "description": "Exact safe path inside permitted scope (e.g. index.html, src/components/Header.tsx, app/Http/Middleware/SecurityHeaders.php, next.config.mjs, package.json, composer.json, tests/...)."
    },
    "content": {
      "type": "string",
      "description": "Complete UTF-8 file content (1..131072 bytes, non-empty, no secrets/credentials)."
    },
    "finding_ids": {
      "type": "array",
      "description": "Non-empty list of 1..50 valid integer finding IDs from findings[*].id supported by this file.",
      "items": {
        "type": "integer",
        "description": "Valid integer finding ID from findings[*].id."
      }
    }
  },
  "required": [
    "path",
    "content",
    "finding_ids"
  ]
}
```

</details>

### `sandbox_exec`

Primary verification & package tool: execute an allowlisted engineering command inside the isolated disposable Docker sandbox across any detected stack (composer, npm, pnpm, yarn, npx, node --check/--test, php -l/artisan/vendor/bin/*, python3/pytest/pip/ruff/mypy, go, cargo, bundle/rspec). Fresh snapshots omit installed dependency folders (node_modules/, vendor/), so follow the Stack Playbook install/upgrade command first when applicable. Automatically syncs staged edits & tests into the sandbox and captures updated manifests/lockfiles back into the proposal.

**Input**

| Parameter | Tipe | Wajib | Batasan | Keterangan |
|---|---|---|---|---|
| `command` | `string` | ya | - | Single direct command without shell operators matching the detected stack (e.g. "npm ci", "npm run build", "npm test", "node --check app.js", "composer update ...", "php artisan test", "pytest"). |
| `finding_ids` | `array<integer>` | tidak | - | Optional list of 0..50 valid integer finding IDs addressed if this command updates dependency manifests or lockfiles. |

**Output**

Hasil perintah di Docker sandbox tanpa jaringan. Berkas yang berubah karena perintah (mis. lockfile) ikut masuk ke kandidat dan dicantumkan di `captured_files`.

```json
{
  "ok": true,
  "exit_code": 0,
  "duration_ms": 4210,
  "command": "vendor/bin/phpunit",
  "mode": "docker",
  "stdout": "OK (12 tests, 149 assertions)",
  "stderr": "",
  "captured_files": []
}
```

<details>
<summary>Deklarasi JSON schema lengkap</summary>

```json
{
  "type": "object",
  "properties": {
    "command": {
      "type": "string",
      "description": "Single direct command without shell operators matching the detected stack (e.g. \"npm ci\", \"npm run build\", \"npm test\", \"node --check app.js\", \"composer update ...\", \"php artisan test\", \"pytest\")."
    },
    "finding_ids": {
      "type": "array",
      "description": "Optional list of 0..50 valid integer finding IDs addressed if this command updates dependency manifests or lockfiles.",
      "items": {
        "type": "integer",
        "description": "Valid integer finding ID from findings[*].id."
      }
    }
  },
  "required": [
    "command"
  ]
}
```

</details>

### `sandbox_http_check`

Auto-detect the app runtime (Plain HTML static server, Vite/React/Next.js/Nuxt/Node, PHP/Laravel, or Python/Django) inside an isolated --network none container on loopback and inspect live HTTP status codes, security headers, and rendered titles across 1..8 relative paths.

**Input**

| Parameter | Tipe | Wajib | Batasan | Keterangan |
|---|---|---|---|---|
| `paths` | `array<string>` | ya | - | List of 1..8 relative URL paths starting with / (e.g. ["/", "/about.html", "/dashboard"]). |

**Output**

Status HTTP tiap path saat aplikasi kandidat dijalankan di sandbox. `ok` bernilai `true` hanya jika semua status 200 sampai 399. Bila `vendor/` belum terpasang, hasilnya `ok: false` dengan `hint` untuk menjalankan `composer install` lewat `sandbox_exec` terlebih dulu.

```json
{
  "ok": true,
  "mode": "docker",
  "responses": [
    {
      "path": "/",
      "status": 302
    },
    {
      "path": "/login",
      "status": 200
    },
    {
      "path": "/up",
      "status": 200
    }
  ],
  "error": null
}
```

<details>
<summary>Deklarasi JSON schema lengkap</summary>

```json
{
  "type": "object",
  "properties": {
    "paths": {
      "type": "array",
      "description": "List of 1..8 relative URL paths starting with / (e.g. [\"/\", \"/about.html\", \"/dashboard\"]).",
      "items": {
        "type": "string",
        "description": "Relative URL path starting with /."
      }
    }
  },
  "required": [
    "paths"
  ]
}
```

</details>

### `candidate_diff`

Inspect the current isolated candidate diff across all staged files. Takes no parameters.

**Input**

Tool ini tidak menerima argumen.

**Output**

Diff unified per berkas terhadap commit sumber (patch dipotong pada 12.000 karakter).

```json
{
  "digest": "sha256:...",
  "changes": {
    "app/Http/Middleware/SecurityHeaders.php": {
      "added": 6,
      "removed": 2,
      "patch": "@@ ..."
    }
  }
}
```

<details>
<summary>Deklarasi JSON schema lengkap</summary>

```json
{
  "type": "object",
  "properties": {},
  "required": []
}
```

</details>

### `verification_capability`

Discover supported isolated verification methods (interactive_sandbox AND optional legacy 6-gate runner), prerequisites, and any blockers. Takes no parameters.

**Input**

Tool ini tidak menerima argumen.

**Output**

Cara verifikasi yang tersedia untuk repositori ini.

```json
{
  "method": "phpunit",
  "blocker": null,
  "requires": "new tests/Feature/*Test.php",
  "interactive_sandbox": {
    "available": true,
    "mode": "docker",
    "commands": [
      "composer install/update/require/audit",
      "npm install/run build/test",
      "php -l",
      "php artisan test",
      "vendor/bin/phpunit",
      "vendor/bin/pint"
    ]
  }
}
```

<details>
<summary>Deklarasi JSON schema lengkap</summary>

```json
{
  "type": "object",
  "properties": {},
  "required": []
}
```

</details>

### `stage_regression`

Add a new regression test matching the repository's stack convention (e.g. tests/Feature/*Test.php, tests/*.test.ts, src/**/*.test.tsx, tests/test_*.py, *_test.go, spec/*_spec.rb). Stage this BEFORE running the test suite in sandbox_exec so the new test executes and is verified.

**Input**

| Parameter | Tipe | Wajib | Batasan | Keterangan |
|---|---|---|---|---|
| `path` | `string` | ya | - | New regression test path matching the repository stack (e.g. ^tests/Feature/[A-Za-z0-9_/]+Test\.php$ for PHPUnit, tests/*.test.ts or src/**/*.test.tsx for JS/TS, tests/test_*.py for Python, *_test.go for Go; 1..512 bytes, must not already exist). |
| `source` | `string` | ya | - | Complete synthetic test source (1..32000 bytes, non-empty, no credentials or external services). |

**Output**

Test regresi ditambahkan ke kandidat dan dipakai saat verifikasi.

```json
{
  "staged": true,
  "path": "tests/Feature/SecurityHeadersTest.php",
  "digest": "sha256:..."
}
```

<details>
<summary>Deklarasi JSON schema lengkap</summary>

```json
{
  "type": "object",
  "properties": {
    "path": {
      "type": "string",
      "description": "New regression test path matching the repository stack (e.g. ^tests/Feature/[A-Za-z0-9_/]+Test\\.php$ for PHPUnit, tests/*.test.ts or src/**/*.test.tsx for JS/TS, tests/test_*.py for Python, *_test.go for Go; 1..512 bytes, must not already exist)."
    },
    "source": {
      "type": "string",
      "description": "Complete synthetic test source (1..32000 bytes, non-empty, no credentials or external services)."
    }
  },
  "required": [
    "path",
    "source"
  ]
}
```

</details>

### `verify_candidate`

Legacy prebuilt 6-gate runner ONLY when verification_capability.method !== "unavailable". Do NOT call this when interactive_sandbox.available is true and method is "unavailable" — use sandbox_exec and sandbox_http_check instead.

**Input**

Tool ini tidak menerima argumen.

**Output**

Hasil verifikasi kandidat (disimpan per `digest`, maks. 12 digest berbeda per run).

<details>
<summary>Deklarasi JSON schema lengkap</summary>

```json
{
  "type": "object",
  "properties": {},
  "required": []
}
```

</details>

### `finish_repair`

Summarize evidence-based diagnosis, list every addressed finding ID, and document any genuinely unfixable external-only findings. Call finish_repair on its own after all edits and checks.

**Input**

| Parameter | Tipe | Wajib | Batasan | Keterangan |
|---|---|---|---|---|
| `diagnosis` | `string` | ya | - | Comprehensive evidence-based diagnosis and summary of all applied fixes and test results (1..8000 bytes, non-empty, no credentials). |
| `finding_ids` | `array<integer>` | ya | - | List of 0..60 valid integer finding IDs from findings[*].id addressed by this proposal. |
| `unfixable_findings` | `array<object>` | tidak | - | Optional explicit explanation for any finding that truly cannot be fixed in repository code (e.g. external CDN/TLS infrastructure). |
| `unfixable_findings[].finding_id` | `integer` | ya | - | Integer finding ID from findings[*].id. |
| `unfixable_findings[].reason` | `string` | ya | - | Concrete technical reason why this cannot be fixed in repository source (1..400 chars). |
| `unfixable_findings[].manual_action` | `string` | ya | - | Concrete operator/infrastructure step required to resolve it (1..400 chars). |

**Output**

Keputusan akhir disimpan; hanya `finding_ids` yang benar-benar dicoba yang dipertahankan.

```json
{
  "accepted": true
}
```

<details>
<summary>Deklarasi JSON schema lengkap</summary>

```json
{
  "type": "object",
  "properties": {
    "diagnosis": {
      "type": "string",
      "description": "Comprehensive evidence-based diagnosis and summary of all applied fixes and test results (1..8000 bytes, non-empty, no credentials)."
    },
    "finding_ids": {
      "type": "array",
      "description": "List of 0..60 valid integer finding IDs from findings[*].id addressed by this proposal.",
      "items": {
        "type": "integer",
        "description": "Valid integer finding ID from findings[*].id."
      }
    },
    "unfixable_findings": {
      "type": "array",
      "description": "Optional explicit explanation for any finding that truly cannot be fixed in repository code (e.g. external CDN/TLS infrastructure).",
      "items": {
        "type": "object",
        "properties": {
          "finding_id": {
            "type": "integer",
            "description": "Integer finding ID from findings[*].id."
          },
          "reason": {
            "type": "string",
            "description": "Concrete technical reason why this cannot be fixed in repository source (1..400 chars)."
          },
          "manual_action": {
            "type": "string",
            "description": "Concrete operator/infrastructure step required to resolve it (1..400 chars)."
          }
        },
        "required": [
          "finding_id",
          "reason",
          "manual_action"
        ]
      }
    }
  },
  "required": [
    "diagnosis",
    "finding_ids"
  ]
}
```

</details>

## Lihat juga

- [BROWSER_WORKER.md](BROWSER_WORKER.md): cara kerja browser worker yang menjalankan tool agen QA.
- [REPAIR_RUNNER.md](REPAIR_RUNNER.md): image Docker yang dipakai `sandbox_exec` dan `verify_candidate`.
- [DATABASE.md](DATABASE.md): tabel `run_steps`, `findings`, dan `repair_candidates` tempat hasil tool disimpan.
