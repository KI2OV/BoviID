# BoviID: Digital Cattle Passport (project rules)

Read this file fully before writing any code.

## What we are building
A web app "Digital Cattle Passport" for a dairy farm in North Kazakhstan: a full life history per animal, import of 9 messy Excel tables, herd overview dashboard, role-based access, printable QR tags.

Project language policy:
- **UI text is in Russian.**
- **Code, identifiers, comments, commit messages are in English.**

## Hard hosting constraints
- PHP 8.x (Apache, PHP-CGI), MariaDB 10.4, charset utf8mb4.
- **Forbidden** (disabled on the server, they crash the script): `ini_get`, `get_cfg_var`, `phpinfo`, `exec`, `shell_exec`, `system`, `proc_open`, `passthru`. Do not use them and do not wrap them "just in case".
- No SSH, no Composer, no Python on the server. Third-party libraries only as prebuilt files in `lib/` (not `vendor/`).
- No frameworks: plain PHP + PDO + HTML/CSS/JS.
- The site lives in a subfolder (`/bovi/`), so **all links and paths must be relative**, never starting with `/`.
- Disk 500 MB, traffic 2 GB: no large images or video. Third-party JS/CSS assets are local files in `lib/` (no CDN).
- No external AI/LLM services: analytics and rules run locally on farm data. Do not send farm data to OpenAI or any other provider.
- Large imports must not depend on long PHP runs: the browser parses the xlsx and sends rows to the server in chunks (about 1000-2000 rows per request).

## Project structure
```
index.php           entry point
config.example.php  settings template (config.php is NOT in git, it exists only on the server)
api/                JSON endpoints (animals.php, herd.php, import.php ...)
src/                PHP classes (Db.php, Auth.php, ValueNormalizer.php, Importer.php)
pages/              UI pages
assets/             css, js
lib/                third-party libraries
db/schema.sql       database schema (not deployed to the server)
```

## Coding rules
- All DB access through PDO with **prepared statements**. Never concatenate SQL.
- Every table has `farm_id` and **every query filters by it** (groundwork for multi-farm).
- Passwords only via `password_hash` / `password_verify`. Auth via PHP sessions.
- Always escape HTML output with `htmlspecialchars`.
- Dates in the DB are `DATE` only (`YYYY-MM-DD`). Converting any input format to it is done by one class, `ValueNormalizer`.
- Data normalization (breeds, groups, diagnoses, bulls, statuses) is **not hardcoded as conditions**: synonyms live in the `aliases` table, code only looks them up.
- API responses are JSON: `{"ok": true, "data": ...}` or `{"ok": false, "error": "message"}`.
- Secrets (DB password, any API keys) only in `config.php`, never in the repo or in code.
- If something cannot be matched during import, it is not a fatal error: write a row to `import_issues` and continue.
- Keep functions small and readable; no copy-pasted blocks. Add a short comment for non-obvious logic.

## Domain glossary (Russian source data)
- ИНЖ = individual animal number (format `KZT` + 9 digits, imported animals may have a foreign format), column `inzh`.
- Инв. № = farm inventory number, column `inv_no`. Not unique in the source data (duplicates exist).
- Осеменение = insemination; Отёл = calving; Удой / контрольная дойка = milk test; Ветжурнал = treatment log; Ветмероприятие = vaccination or other procedure; Перемещение = group movement; Выбытие = disposal (sold / culled / died).
- Source data problems to expect: mixed date formats (`2022-06-07`, `08.06.2022`, `23.04.22`), many spellings of breeds, groups and diagnoses, bulls written as name and/or code, the animal referenced by inventory number or by name in the treatment log (names are not unique), invalid ИНЖ, missing parents for imported or purchased animals (this is normal, mark origin as unknown).

## Roles and access
| Role | Can view | Can edit |
|---|---|---|
| zootech | everything | inseminations, calvings, milk tests, movements |
| vet | passport, health | treatments, vaccinations |
| operator | passport, milk tests | milk tests, movements |
| manager | everything, dashboard, reports | disposals only |
| admin | everything | users, import |

Enforce the role check on the server in every API endpoint, not only in the UI.

## Herd groups (from the customer's presentation)
The customer (TOO "Yakor-SK", about 2000 head, 800 dairy cows) tracks five groups. The dashboard must show counts and state per group kind (`herd_groups.kind`):
`calf` (телята), `bull` (бычки), `heifer` (ремонтные тёлки), `pregnant_heifer` + `dry` (нетели и сухостойные), `dairy` (дойные коровы). `hospital` and `other` are service groups.

## Change journal (audit)
- Every write through the API (including import) must call `Audit::log()` which inserts into `audit_log`: who (name and role), when, what (entity, action, details), and `source` (`app` or `import`).
- The animal passport has a "Журнал изменений" tab that reads `audit_log` for that animal.

## Incomplete history rules
"Incomplete history" is computed by one class (`src/HistoryChecker.php`), one method per rule, each returning a code and a Russian message. Rules:
1. `NO_MILK_TEST_MONTH`: a cow in a `dairy` group has no milk test in a calendar month (between calving and today).
2. `CALVING_NO_INSEMINATION`: calving with no insemination about 270-295 days before it.
3. `PREGNANT_NO_CALVING`: ultrasound "pregnant" but no calving within about 300 days and the animal is still in herd.
4. `NO_ORIGIN`: no dam and no sire, and `origin_type` is not `import` or `purchase`.
5. `VET_UNMATCHED`: a treatment row could not be matched to an animal (`vet_cases.match_quality` is `ambiguous` or `unmatched`).
6. `INVALID_INZH`: `inzh_valid = 0`.
The herd dashboard shows the count per rule and a list of affected animals; the passport shows a checklist of the animal's own gaps.

## Product direction (what the jury wants)
The slogan "how to feed less and milk more" is about lean production, not cutting feed. Solve: duplicated data, manual document collection, lost history, decisions made blind. The extra feature should support decisions on insemination, treatment and culling with the full picture (for example, a per-cow decision card: days open, milk yield trend, repeated treatments, open gaps). The solution must not depend on special equipment; it works on data most farms already have.

## Documentation language
- `AGENTS.md` is in English (for AI tools).
- `README.md` is in Russian (for the jury and the customer). It must contain: how to run and deploy, how to import existing data, who enters new data, demo logins, and a section "Дополнительная задача" (what problem we found, where we learned about it, how the solution closes it), because there is no live defense.

## Git workflow and deploy
- `main` is what runs on the server (GitHub Actions deploys via FTP on every push to `main`). Only working code goes to `main`.
- Work in your own branch (`kirill/auth`, `mansur/passport`) and merge via Pull Request, or push to `main` only after `git pull`.
- Do not edit files owned by someone else without agreeing first.
- Never commit `config.php`, passwords, API keys, or the source xlsx.
