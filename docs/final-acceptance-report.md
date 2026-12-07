# Final Acceptance Report — Step 8

> **Project:** Novel Forge AI — Docker → DDEV development-environment migration
> **Verification date:** 17-Nov-2026
> **Runtime basis:** `docs/runtime-verification-report.md`
> **Checklist:** `docs/final-runtime-verification-checklist.md`
> **Issue register:** `docs/final-migration-issues.md`

## Final classification

**PARTIALLY VERIFIED**

The migration is not `NOT ACCEPTED`: the core DDEV runtime, Laravel application, SQLite database, PHP/OPcache,
Redis, Memcached, queue worker, HTTP routing, Ollama service/model/connectivity, isolation, loopback-only AI
exposure and data preservation were verified with runtime evidence.

It is not `ACCEPTED` or `ACCEPTED WITH WARNINGS` because two requested developer capabilities remain
unverified or failed under the current constraints: Vite/HMR cannot start from the existing Windows-only
native bindings, and Qwen3 did not produce a visible textual response on this host (default-context inference
was killed; reduced-context API generation returned an empty string or timed out). GPU acceleration is also
not verifiable on this hardware.

## Scope of the decision

This acceptance covers the delivered migration under the constraints explicitly in force during Step 8:

- Runtime testing, image pulls/builds, Ollama start, model download and inference were authorised.
- Dependency installs/upgrades, migrations, seeders, production builds and destructive cleanup were not
  authorised.
- Protected application source was not edited.
- Persistent data was not deleted or overwritten.

The classification therefore records what was actually verified, not what would be possible after additional
authorisation or a different host.

## Verified component summary

| Component | Result | Decisive evidence |
| --- | --- | --- |
| Docker / Docker Desktop | PASS | Client 29.7.2, Desktop 4.87.0, Engine 29.7.2, `CPUs=8`, 3.66 GiB container memory visible. |
| DDEV project | PASS | v1.25.4; project started from `src/`; URL `https://novel-forge-ai.ddev.site`; explicit `ddev restart` rebuilt and restored it. |
| HTTP / Laravel boot | PASS | HTTPS and HTTP `/up` = 200, `/` = 302 → `/home`, `/login` = 200, `/home` = 200; Laravel 13.29.0 in `local`. |
| PHP / OPcache | PASS | FPM `php-fpm -i` confirmed all required values, including 1800 s timeouts, 1024M memory, 128M uploads, 5000 input vars, UTC, OPcache On, timestamp validation and 256 MB cache. |
| Extensions | PASS | `redis`, `memcached`, `pdo_sqlite`, `sqlite3`, `mbstring`, `intl`, `gd`, `zip`, `bcmath`, `exif`, `pcntl` observed. |
| SQLite | PASS | SQLite 3.46.1, 30 tables, 30 applied migrations, `users=16`, `novels=0`, `jobs=0`, `failed_jobs=0`, file 700,416 bytes. No migration was run. |
| Redis | PASS | Container up; ping and Laravel cache round-trip OK; `maxmemory=2147483648`, `allkeys-lfu`, RDB last save `ok`; project-scoped volume; no host listener; survived restart. |
| Memcached | PASS | Container up; set/get/delete and Laravel cache round-trip OK; `limit_maxbytes=134217728`; project-scoped; no host listener; survived restart. |
| Queue worker | PASS | Supervisord reported `success: queue entered RUNNING state` after restart; no queued or failed jobs. |
| Node/npm | PASS | Node v24.20.0 and npm 11.19.0 inside DDEV. |
| Ollama stack | PASS | `ollama/ollama:0.40.16`, healthy container, API version 0.40.16, loopback 200, LAN addresses refused. |
| Qwen3 model / persistence | PASS | `qwen3:4b` pulled and listed; model volume `novel-forge-ai-ollama-models` preserved on stop. |
| DDEV → Ollama connectivity | PASS | `host.docker.internal:11434/api/version` returned 0.40.16 from DDEV. |
| Project isolation | PASS | `ddev list` showed `novel-forge-ai` and separate `ddev-sqlite-test`; the unrelated project was untouched. |
| Corrective actions | PASS | CA-01–CA-04 resolved Mutagen lock, stale config cache, SQLite write permissions and stale storage symlink without source/data changes. |
| Preservation | PASS | SQLite file and backup unchanged in size; `.env` not edited; no destructive command or data deletion; protected hashes 351/351 after shutdown. |

## Items preventing full acceptance

### 1. Vite / HMR — BLOCKED

- `ddev npm install` was not authorised.
- The existing `node_modules/@rolldown` contains only `binding-win32-x64-msvc`, so Vite fails in the Linux
  container with `Cannot find native binding`.
- F3–F10 of the checklist could not be verified.
- FMI-03 remains independently blocked: `src/vite.config.js` hardcodes `protocol: 'ws'`, so full HMR from an
  HTTPS page requires a protected-source decision.
- Related issue: FMI-18 (and FMI-03).

### 2. Qwen3 inference — PARTIAL / FAILED

- Default 8192-context CLI inference failed after 322.39 s with `llama-server process has terminated:
  signal: killed`.
- A 2048-context API attempt timed out after 421.36 s.
- A 1024-context API request completed after 515.86 s with `Done=True`, `EvalCount=4` but an empty `response`.
- A second 1024-context request with `think=false` timed out after 600.9 s.
- There is therefore no evidence of a visible `OK` response or a successful UI generation.
- Related issue: FMI-17.

### 3. GPU acceleration — NOT VERIFIED / BLOCKED BY HARDWARE

- The host has an Intel UHD integrated GPU only; no NVIDIA/CUDA or ROCm device was observed.
- CPU fallback was verified, but it is slow and requires reduced context on this host.
- Related issue: FMI-05.

### 4. Remaining non-critical checklist gaps

The following were not exercised: 100 MB media upload, browser console check, Blade/Vue hot-reload test,
second-DDEV-project Ollama client, model persistence across container removal/recreation, and the declined
purge-safeguard test. These do not invalidate the verified core stack but prevent an unqualified acceptance.

## Configuration change carried by Step 8

`src/.ddev/config.yaml` gained `performance_mode: none` (CA-01 / FMI-16) to bypass a stale Mutagen daemon
lock. This is a DDEV performance setting only. The file remains staged as a new file from Step 7 with this
addition unstaged; nothing was committed during Step 8.

## Final state

- DDEV project `novel-forge-ai`: stopped; containers and volumes preserved.
- Ollama container: stopped (`Exited (0)`); model volume preserved.
- Redis and Ollama volumes remain; no host listener on 11434.
- `ddev-sqlite-test`: untouched.
- `ddev-router` and `ddev-ssh-agent`: left running as shared DDEV infrastructure.
- Final protected hash check: **351/351 match, 0 mismatch, 0 missing**.
- Final Git review: expected Step 7 change set plus Step 8 documentation edits, a new untracked
  `docs/runtime-verification-report.md`, and the unstaged CA-01 change; no unexpected protected-source drift.
  This report and the runtime report are also new untracked documentation at the time of writing.

## Required decisions before full acceptance

1. Authorise container-side dependency installation, then verify Vite start, HMR and production build.
2. Decide whether to edit protected `src/vite.config.js` for HTTPS HMR or retain the documented fallback.
3. Decide whether to lower the application/Ollama context window for this host, or retest on a host with more
   memory and a supported GPU.
4. Confirm whether `performance_mode: none` should be kept permanently and staged/committed with the DDEV
   configuration.

## Conclusion

Step 8 was executed and recorded. The development environment is operational for the Laravel/DDEV, database,
cache, queue, service-isolation and Ollama connectivity requirements. It is **PARTIALLY VERIFIED** until the
Vite and visible AI-generation gaps are resolved or explicitly accepted by the user.


---

## Idea-driven refactor acceptance and handover

This section records the 16-phase refactor against baseline `c74b310`. The preceding Step 8 report covers the earlier Docker-to-DDEV migration and retains its own acceptance classification.

### Executive summary

Novel Forge AI turns a creative brief into a novel that can be reviewed by chapter. The create form now asks for an idea and a text-capable AI Brain. The Foundation prompt instructs the model to infer genre, setting, tone, characters, audience, and output language from the brief. Authors can express those choices in their own words. Four code-owned stages replace the former category configuration and database-defined step graph.

### Final architecture

| Component | Responsibility |
| --- | --- |
| Vue 3 and Inertia | Submit the brief and AI Brain, render progress and errors, and show story and chapter output. |
| Laravel 13 HTTP layer | Validate input, authorize requests, and return Inertia props and redirects. |
| `NovelGenerationStage` | Define the persisted values `foundation`, `plan`, `chapters`, and `complete`. |
| `NovelGeneratorService` | Orchestrate stage transitions, transactional writes, per-novel locks, failure recovery, and final validation. |
| `NovelChapterService` | Synchronize planned chapters, select the next unwritten chapter, and save content and word count. |
| `NovelPromptBuilder` and `OllamaService` | Render the prompt, send it to the configured Ollama-compatible endpoint, and parse the response. |
| `NovelGenerationStateService` | Expose stage, status, progress, chapter counts, and error fields to Inertia. |

| Canonical prompt | Lookup code | Input and output |
| --- | --- | --- |
| Foundation | `Foundation` | User idea to title, foundation, characters, and world context. |
| Plan Chapter | `PlanChapter` | Structured Foundation output to story structure, scenes, and chapter plans. |
| Chapter Content | `ChapterContent` | Chapter-specific plan, scene, and dialogue context to chapter prose. |

Generation loads these prompts by code. A fresh seeded database contains exactly these three records. The supported operator workflow edits the seeded prompt body. The legacy prompt save route remains registered, but generation uses the canonical codes and the handover does not rely on creating prompts through that route.

Foundation replaces `{{idea}}` when present. Otherwise it appends one `EXTENSION — USER IDEA` block. Its output-language instruction follows the language of the brief, with English as the fallback when the language is unclear. The builder includes that instruction even if a custom template omits its placeholder. A configured token limit is included in the instructions and sent as Ollama's `num_predict` option. Unresolved template placeholders fail before the provider request. Each stage expects its existing JSON response contract, and malformed JSON, missing required response fields, and provider failures enter the failed-stage flow. [Stage definitions](../src/app/Enums/NovelGenerationStage.php) · [Prompt builder](../src/app/Services/BackOffice/NovelPromptBuilder.php) · [Transport](../src/app/Services/BackOffice/OllamaService.php)

### Generation workflow

1. **Foundation.** Submitting a valid idea and AI Brain creates a novel in `Pending` at `foundation`. The initial request generates and persists the story foundation, then advances to `plan` when successful.
2. **Plan Chapter.** A generation request creates the story structure and synchronizes the chapter records. It advances to `chapters`.
3. **Chapter Content.** Each generation request writes the next eligible chapter, saves its word count, and preserves content already written. The per-novel cache lock prevents simultaneous generation.
4. **Complete.** After the last chapter, final validation confirms that all planned chapters contain content. The controller redirects to the index, and authorized users can reopen the completed novel and read its chapters.

`Ongoing` indicates active generation or a novel awaiting its next request. `Failed` preserves the stage and records `generation_error` and `generation_error_stage`. Retry runs the saved stage and clears the previous error when the new attempt begins. `Stopped` pauses progression and retains saved chapters and the current stage. Resume continues from that stage. `Complete` locks further generation.

Displayed progress is 0% before Foundation, 25% after Foundation, and 50% after Plan with zero chapters written. During chapter writing it is `50 + round(50 × completed / total)`, or 75% if there are zero planned rows. Completion reports 100%. When eligible, the UI uses a three-second auto-continue countdown and caps consecutive request-level errors at three. [State service](../src/app/Services/BackOffice/NovelGenerationStateService.php)

### Database and migration guidance

| Retained schema | Purpose |
| --- | --- |
| `novels` | Idea, AI Brain and author references, slug, status, generation stage and errors, and existing story JSON. |
| `novel_chapters` | Novel reference, chapter number and title, summary stored as `summery`, generated content, word count, slug, and author. |
| `ai_prompts` | Name, code, prompt body, slug, owner, and timestamps. |
| `ai_brains` | Provider, model and endpoint, context window, timeout, and token budget. The existing output-type association identifies text-capable Brains. |
| `user_permissions` and `user_user_permission` | Permissions and user assignments for User, Ai Brain, Kdp Layout, Document Style, Ai Prompt, Ai Brain Output Type, and Novel. |
| `activity_log` | Historical entries, including entries for models that have since been removed. |

The retired tables are `genres`, `audiences`, `languages`, `novel_types`, `novel_generator_steps`, `genre_novel`, and `genre_audience`. The removed novel columns are `audience_id`, `novel_type_id`, `language_id`, `additional_information`, and `generation_steps`. The removed prompt columns are `step_number` and `depend_on_prompt_ids`. The Phase 14 migration removes permission rows and assignments for the five retired modules.

1. [Add idea and generation state](../src/database/migrations/2026_12_05_000001_add_idea_and_generation_state_to_novels_table.php) adds and backfills the new fields while legacy values are still available.
2. [Remove legacy metadata schema](../src/database/migrations/2026_12_05_000002_drop_legacy_metadata_schema.php) removes dependent pivots and the step table, drops the retired foreign keys, columns and tables, and cleans up the related permission assignments. Guards handle objects already absent. On SQLite the migration runs in a transaction and restores the prior foreign-key enforcement setting.

A fresh database runs the historical migrations in order, then these two forward migrations. For an existing database, review `php artisan migrate:status`, make a verified backup, rehearse on a copy, and apply only pending migrations with `php artisan migrate --force` during the planned upgrade. Never edit historical migrations or use `migrate:fresh` on a database that holds application data. The local database inspected in Phase 15 had legacy cleanup from earlier work and still reported both repository forward migrations as pending. The verification runs used copies or temporary databases.

### Backup information

The verified Phase 14 **pre-migration** backup is [database.sqlite.phase14-backup-20261206-002104-e72295df.bak](../src/database/database.sqlite.phase14-backup-20261206-002104-e72295df.bak).

```text
C:\development\Laravel\novel-forge-ai\src\database\database.sqlite.phase14-backup-20261206-002104-e72295df.bak
```

It was created on December 6, 2026 at 00:21:04 Asia/Dhaka, is 700,416 bytes, and passed SQLite integrity checks in Phases 14 and 16. It represents the local database at the start of Phase 14. Keep it intact. Use a new timestamped destination for each future backup. For SQLite, use an online backup or make a consistent copy after all writers are stopped. Verify integrity on the backup and retain the database and code revision together.

### Operational rollback

1. Stop the application and pause workers or other writers. Prevent new generation requests.
2. Preserve the current database, application release, and relevant configuration separately. Assess how to retain newer production records before choosing a recovery point.
3. Restore the appropriate pre-migration backup to a separate location. Review its timestamp and contents before switching the database connection. The included Phase 14 backup is specific to the local installation.
4. Restore the compatible code revision, dependency lockfiles, and built assets for the chosen backup.
5. Verify database integrity and foreign keys. Check `php artisan migrate:status` against the restored database and confirm that the history matches the selected code.
6. Run the application tests against an isolated database. Smoke-test the restored application with a mocked provider, then reopen traffic when the checks pass.

The destructive migration's `down()` recreates empty tables and nullable columns. Deleted values, records, and permission assignments require recovery from a suitable backup.

### Deployment and operations

Use PHP 8.3 or later as allowed by `composer.json`, Laravel 13, Composer, and Node/npm compatible with the locked Vite release. Vite 8.2.2 declares Node `^20.19.0 || >=22.12.0`. Install the PDO driver for the configured database. SQLite is the verified deployment database for this refactor. Validate the migrations in staging before using another Laravel-supported database.

Configure the deployment from [`.env.example`](../src/.env.example) and the [database configuration](../src/config/database.php). Set `APP_ENV`, `APP_URL`, and `APP_KEY` for the environment, preserve the existing application key on upgrades, and keep `APP_DEBUG` disabled in production. For SQLite use `DB_CONNECTION=sqlite` and set `DB_DATABASE` to the intended absolute file path if overriding the default `database/database.sqlite`. Check that `DB_URL` does not override the intended connection. Other database connections use the relevant `DB_HOST`, `DB_PORT`, `DB_DATABASE`, `DB_USERNAME`, and `DB_PASSWORD` settings. Configure `CACHE_STORE`, `SESSION_DRIVER`, and `QUEUE_CONNECTION` for the deployment. The generation lock requires a lock-capable cache shared by application processes.

Configure an active text-capable AI Brain with a model and a reachable Ollama-compatible generate endpoint. The database record supplies the runtime model, endpoint, timeout, and token budget. `AI_BRAIN_URL`, `AI_BRAIN_MODEL`, `AI_BRAIN_CONTEXT_WINDOW`, `AI_BRAIN_MAX_OUTPUT_TOKENS`, and `AI_BRAIN_TIMEOUT_SECONDS` supply defaults for seeding. Updating those environment variables alone does not update an existing Brain. [AI Brain configuration](../src/config/ai-brain.php)

Run these commands from `src/` when preparing a deployment:

```sh
composer install
npm ci
npm run build
php artisan route:list
php artisan migrate:status
```

After confirming the target database, preserving a verified backup, and rehearsing the upgrade, run:

```sh
php artisan migrate --force
php artisan migrate:status
```

Use `php artisan test` in the development or CI environment with `APP_ENV=testing`, `DB_CONNECTION=sqlite`, `DB_DATABASE=:memory:`, and empty `DB_URL`. Use the full seeded fresh-install command only on a disposable test database. Full seeding includes routines that replace user and AI Brain records. For a new persistent deployment, provision the administrator, permissions, canonical prompts, and a text AI Brain through the deployment's controlled provisioning process.

### Verification evidence

| Phase 15 check | Recorded result |
| --- | --- |
| PHPUnit | 119 passed, 943 assertions, zero failures or skips. |
| Production frontend build | Vite 8.2.2 transformed 1,157 modules successfully. |
| Routes | 105 listed. Required Novel routes verified and retired pages and searches returned 404. |
| Syntax, formatting, Git | All 45 PHP syntax checks, Pint, and both staged and unstaged diff checks passed. |
| Fresh database | 32 migrations, three canonical prompts, seven retained permission modules, and intact SQLite foreign keys. |
| Mocked generation | HTTP and Inertia workflow, error recovery, concurrency lock, output access, and historical activity were exercised. |

Phase 16 reviewed the evidence, verified the published backup path and checked the documentation diffs. The Phase 15 evidence remains the basis for runtime acceptance. [Requirements and evidence](temp-development-requirement.md) · [Task tracker](temp-development-requirement-task.md)

### Outstanding limitations

1. Manual browser acceptance was not executed. Vue source, frontend helper checks, the production build, and mocked HTTP tests provide the recorded frontend evidence.
2. Live AI generation was outside automated acceptance. HTTP provider interactions were mocked.
3. Migration execution was verified on SQLite. Other database engines require deployment-specific verification.

### Manual Browser Checklist — Not Executed

The repository has no browser test harness. Use an isolated migrated SQLite file and a local fake provider to verify these browser interactions without live AI.

1. Open New Novel. Confirm the only generation inputs are idea and AI Brain. Submit blank and short ideas, then a brief longer than 20,000 characters, and submit without a brain. Confirm inline messages and no generation request.
2. Submit an accepted brief. In the Network panel confirm the create request sends only the idea and AI Brain, then observe the edit page at Plan and 25%.
3. Return a two-chapter plan and distinct chapter responses. Confirm the progress display reaches 50%, 75%, and 100%, that automatic requests are approximately three seconds apart after each settled response, and that concurrent attempts do not duplicate a chapter.
4. Stop between chapters and confirm the countdown ends and the first chapter remains readable. Resume and confirm the next chapter is selected. In a separate run, return a failed stage and confirm the banner shows its stage and message. Retry and verify the same stage resumes.
5. Return three consecutive request-level errors while the server state remains eligible. Confirm auto-continue pauses and selecting Continue resets the counter. Confirm a server-reported failed stage stops automatic requests immediately.
6. After completion, reopen the novel from the index. Confirm the chapter tab shows both saved chapters and the completed view offers no generation controls. Spot-check the retained back-office menu and check the browser console.

### Final sign-off

All 16 development phases and all 79 tracked tasks are complete. The refactor is handed over with the above acceptance evidence and limitations. Manual browser acceptance and live production acceptance remain separate from this sign-off.
