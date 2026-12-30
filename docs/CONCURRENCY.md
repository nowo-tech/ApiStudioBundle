# Concurrency (REQ-RUNTIME-003)

## Table of contents

- [Conflict answers](#conflict-answers)
- [Write paths](#write-paths)
- [Seed API and scope mover (1.17)](#seed-api-and-scope-mover-117)
- [Limit checks (1.26)](#limit-checks-126)
- [Test cases and collection runs (1.27.0)](#test-cases-and-collection-runs-1270)
- [Row versions of the edit forms (1.20)](#row-versions-of-the-edit-forms-120)
- [Tests](#tests)
- [Host options](#host-options)
- [Residual risks](#residual-risks)

How Api Studio stays correct when the same data is written at the same time (two users, two workers, a retried
request). First written for 1.17.0 (workspace scopes and the seed API); paths marked *pre-1.17* were not reworked in
that release and are listed with their current control.

## Conflict answers

Since 1.17 every Api Studio route (`nowo_api_studio_*`, the scoped twins `nowo_api_studio_scoped_*` and
`security.host_routes`) answers a **lock conflict** — a deadlock (MySQL / MariaDB 1213, PostgreSQL 40P01), a lock wait
timeout (1205, 55P03), a serialization failure (40001, MariaDB 1020), a transaction-contract `TransientStorageFailure`
or a transaction-doctrine `ConcurrencyConflict` anywhere in the failure (its `getPrevious()` chain and, since the
UA2-5 fix, the exceptions a Messenger wrapper such as a synchronous `HandlerFailedException` carries, through
transaction-doctrine's bounded walk `TransientFailureClassifier::findConflict()`, at most 256 throwables; a
`HandlerFailedException` with a `HandledStamp` means `CONFLICT_002`) — with
(`EventListener\ConcurrencyConflictSubscriber`, through transaction-doctrine's `ConflictCode` and
`ConflictResponsePolicy`):

| Case | Status | Headers | Body (console JSON routes) |
| --- | --- | --- | --- |
| Nothing committed | 409 (or 503) | `X-Conflict-Code: CONFLICT_001`, `Retry-After` | `{"error":"concurrency_conflict","code":"CONFLICT_001"}` |
| Part committed (`ConcurrencyConflict::$committed`, or the transaction-doctrine request watermark saw a commit) | 409 (or 503) | `X-Conflict-Code: CONFLICT_002`, no `Retry-After` | `{"error":"concurrency_conflict","code":"CONFLICT_002"}` |

Pages get an HTTP exception with that status and headers, rendered by the host's error page. Unique violations,
lost connections and other database errors are **not** mapped (the slug forms answer their own 422). When the host
registers `NowoTransactionDoctrineBundle`, its responder (priority 64) answers first; the bundle's subscriber
(priority 32) is the fallback. Clients key on `code` or `X-Conflict-Code`, never on `error`.

A **domain** conflict is not one of these and never carries a `CONFLICT_00x`. Since 1.21 a stale edit — an edit form
saved on a row version that is no longer current, `Concurrency\StaleEditException` — answers:

| Case | Status | Headers | Body (console JSON routes) |
| --- | --- | --- | --- |
| Stale edit (nothing written, retrying can never succeed) | **409**, always | `X-Error-Code: API_STUDIO_STALE_EDIT`; no `X-Conflict-Code`, no `Retry-After` | `{"error":"stale_edit","code":"API_STUDIO_STALE_EDIT"}` |

The status is 409 even with `concurrency.conflict_status: 503`, which configures the lock-conflict answer only. Until
1.20 a stale edit answered `CONFLICT_001` + `Retry-After` (the transaction contract's retryable code), and on a host
that chose 503 it answered 503 + `Retry-After`. Both are wrong for a refusal that is **permanent**: `row_version` only
grows, so the submitted version can never match again and every repeat of that request is refused in the same way
(nothing of it is ever written). A client obeying the contract therefore retried for ever instead of re-reading the
row, and a 503 + `Retry-After` reads to proxies and monitoring as an outage. The house convention is
`X-Error-Code: <THING>_STALE_EDIT`, no `X-Conflict-Code`, no `Retry-After`; the client re-reads the stored row and
decides. Cross-origin browser clients need `X-Error-Code` in the host's `Access-Control-Expose-Headers`.

## Write paths

| Path | Transaction | Control | Conflict answer |
| --- | --- | --- | --- |
| `WorkspaceSeeder::seed()` (1.17) | One per attempt, transaction-doctrine `forHostEntityManager()` runner | Workspace row `FOR UPDATE` (lookup before the transaction, no gap lock); unique (tenant, scope, slug) + catch for a new workspace; unique (workspace, slug) / (environment, key) for children; up to 3 attempts from a fresh read (outermost only) | `ConcurrencyConflict` (`CONFLICT_001`) after the last lock conflict; the last unique violation is rethrown |
| `WorkspaceScopeMover::move()` (1.17) | One, transaction-doctrine runner | Row `FOR UPDATE`; unique (tenant, scope, slug) decides a collision | `WorkspaceSlugTakenException` (domain, nothing changed); a lock conflict propagates as `TransientStorageFailure` (one attempt) |
| Workspace create (UI, also on a scoped mount) | Explicit transaction (created event inside, committed event after) | Unique (tenant, scope, slug) + catch → 422 on the slug field | 409 on lock conflicts (1.17) |
| Workspace / service / environment / endpoint edit (UI, *1.20*) | Explicit transaction: claim, then flush | Row version: guarded atomic `UPDATE … row_version = row_version + 1 … AND row_version = ?` (the row lock until the commit); unique slug keys + catch → 422 | Stale version → domain 409 + `X-Error-Code: API_STUDIO_STALE_EDIT` (*1.21*; form again with the stored data); 409 + `CONFLICT_00x` on lock conflicts |
| Workspace / service / environment / endpoint delete (UI, *pre-1.17*) | One ORM flush (implicit transaction) | Type-to-confirm (workspace, service); the delete wins over a concurrent edit (that edit then answers 404) | 409 on lock conflicts (1.17) |
| Environment create (UI, *1.21.1*) | Explicit transaction (`RowVersionEditTrait::saveNew()`): workspace lock, then flush | Workspace row `FOR UPDATE` first; a new default clears every stored default in one statement (`DefaultEnvironmentSwitch::prepareCreate()`); unique (workspace, slug) + catch → 422 | 409 + `CONFLICT_00x` on lock conflicts |
| Folder edit (UI, *1.23*) | Explicit transaction (`RowVersionEditTrait::saveEdit()`): service lock and rule checks (`FolderTree::guardEdit()`), claim, then flush | Service row `FOR UPDATE`, rules re-checked on rows read under the lock, then the row version (guarded atomic `UPDATE … row_version = row_version + 1 … AND row_version = ?`) | Stale version → domain 409 + `X-Error-Code: API_STUDIO_STALE_EDIT` (form again with the stored data); a broken rule → 422 on `parent`; 409 + `Retry-After` on lock conflicts |
| Folder tree moves, folder deletes (*1.14*) | Explicit transaction | Service row `FOR UPDATE`, rules re-checked on rows read under the lock | 409 + `Retry-After` (audit RJ-L1) |
| Imports: OpenAPI, Postman, environment variables, into a workspace, a service or an environment (*1.21.1*; into a service since *1.14*) | One unit (`Doctrine\WorkspaceImportUnit`) | Workspace row `FOR UPDATE` first, then the service row for an import into a service, then the workspace's environments in id order (an environment's edit page locks its own row, after the workspace when it sets the default: the same order); the import reads its rows after the locks and merges into them (no duplicate, one default environment). Writers inserting a service or an environment of the workspace wait too: their foreign key check locks the workspace row | 409 + `Retry-After` + `import.error.busy` on a lock conflict (the retry is safe). A unique violation is an import error (422 + `import.error`): under these locks it comes from the file itself (two names giving one slug once truncated to 128 characters) and would be refused again |
| `pm.globals` / `pm.collectionVariables` saves (*1.15*) | Explicit transaction, DBAL statements | Workspace row lock, caps checked under it | 409 + `Retry-After` (audit RW-D-I1) |
| Environment variable sync, request / response examples, documentation (*pre-1.17*) | One ORM flush | Unique (environment, key); since 1.20 a variable or documentation write moves the parent's row version (atomic, `RowVersionListener`) | 409 on lock conflicts (1.17) |
| Console execute → history row (*pre-1.17*) | One insert | Append-only | 409 on lock conflicts (1.17) |
| Commands `tenant:move`, `tenant:unsuffix-slugs`, `seed-demo`, `sync-schema` (*pre-1.17*) | Per command | Operator tools, not concurrent by design | Exception |
| History purge: `nowo:api-studio:history:purge`, `PurgeApiStudioHistory` message (*1.24*) | One per batch (`history.purge_batch_size`), transaction-doctrine `forConnection()` runner; refused inside an open transaction | Ids of the oldest expired rows read without a lock (index `executed_at`), then one `DELETE … WHERE id = ?` per row: primary-key point locks only, never a range or a scan of the live end of the table (an `IN (…)` list may be run as a table scan, which MariaDB does on small tables); idempotent (a row another run deleted counts 0) | A lock conflict on a batch is retried (3 attempts), then `TransientStorageFailure` (command: exit code 1; Messenger: the retry strategy) |
| GDPR erasure: `ApiStudioPersonalDataEraserInterface::erase()`, UserKit eraser `api_studio` (*1.24*) | One per keyset page (`id > last`), same runner: a savepoint of UserKit's transaction when the Api Studio manager is on UserKit's connection, its own transaction otherwise (another connection: committed before UserKit commits, not atomic with it; idempotent) | Rows read by actor id (index `idx_history_actor`), re-checked byte-exact, then one `DELETE` / `UPDATE folder SET created_by = NULL, row_version = row_version + 1` per row by primary key; erasing twice is harmless | Standalone: retried (3 attempts), then `TransientStorageFailure`. Inside the caller's transaction: propagates at once (UserKit rolls the whole erasure back); the nesting level is repaired savepoint-aware first |

The bundle never clears or resets an open host entity manager: the runners use `forHostEntityManager()` (replaced
only when a failure closed it), and the seeder refuses to start over pending changes of the manager.

## Seed API and scope mover (1.17)

- **Idempotent by natural keys**: re-running a seed changes nothing but `updated_at`; a replayed call (a retried
  request, a Messenger message handled twice) has exactly one effect.
- **Two writers creating the same workspace**: the unique key (tenant, scope, slug) admits one; the other's insert
  fails, its attempt rolls back, and the next attempt finds the winner's row, locks it and updates it.
- **Two seeds of one workspace**: the second waits for the first's row lock, then reads the first's rows (the lock is
  the transaction's first read, so MySQL / MariaDB REPEATABLE READ takes its snapshot after it) and writes last.
- **A child row inserted concurrently** (a service added from the UI during a seed): the unique key refuses the
  duplicate and the seed runs again from a fresh read.
- **Lock wait / deadlock**: the attempt rolls back (the connection's nesting level is repaired by the runner) and the
  seed runs again after a short full-jitter pause; after 3 attempts a `ConcurrencyConflict` (nothing committed) goes
  to the caller — on an Api Studio route that is a 409 `CONFLICT_001`.
- **Inside a caller's transaction** the seed runs once and propagates: the database may already have rolled back the
  caller's work, so only the caller may retry.
- **Events after the commit** (`ApiWorkspaceSeededEvent`, `ApiWorkspaceScopeChangedEvent`), ids only.
- No HTTP, mail or file I/O under the locks.

## Limit checks (1.26)

- `serviceCount()` of `ApiServiceCreateCheckEvent` / `ApiWorkspaceMoveCheckEvent` (`Doctrine\TenantServiceCounter`) is
  locked per tenant inside the write unit until it commits: PostgreSQL takes a transaction-scoped advisory lock on the
  tenant key; MySQL / MariaDB lock the tenant's workspace rows `FOR UPDATE` (id order), then read the services of exactly
  those workspaces with a locking read. While those rows are locked no service can be added to them (the foreign key
  check of an insert waits for the parent row), and the locking read sees every row committed before the locks were
  granted. A plain read could not be used under REPEATABLE READ: it may come from a snapshot older than the locks (a
  read earlier in the unit, e.g. the seeder's services collection) and miss a racing create.
- **Audit ZHO-L1**: on MySQL / MariaDB the counting write units (*New service*, the imports, `WorkspaceSeeder`, the demo
  seed, `tenant:move`, `WorkspaceScopeMover`) open their own transaction, when a check dispatcher is wired (audit
  ZHQ-I2: without one they keep the host's default isolation and send no extra statement), at READ COMMITTED
  (`Doctrine\CountingUnitIsolation`: `SET TRANSACTION ISOLATION LEVEL READ COMMITTED` right before the begin, that
  transaction only). InnoDB then takes no gap locks, so another tenant's insert never waits for the count. Not inside a
  transaction already open (the host's isolation level is never changed: REPEATABLE READ there also locks the gaps around
  the tenant's rows, so another tenant's insert into a workspace whose id falls between them waits), and not with
  `binlog_format=STATEMENT` (InnoDB refuses writes at READ COMMITTED there).
  - **Audit ZHQ-I1**: the `SET TRANSACTION` is one-shot and is issued right before the unit begins. If the transaction
    runner refuses before it begins (the host's entity manager has pending changes), the setting applies to the
    session's next transaction, once. This is harmless: that transaction only runs at READ COMMITTED, and the
    session's level is untouched.
  - **Audit ZHQ-I3**: a transaction opened outside DBAL (a raw `START TRANSACTION` through `executeStatement`) is not
    seen by DBAL's nesting counter, so MySQL answers error 1568 to the `SET` and the unit fails loudly; hosts must use
    DBAL transactions.
- Two counting writers in two workspaces of one tenant lock the other's workspace row the other way round on MySQL /
  MariaDB: InnoDB rolls one back (deadlock). The seeder retries it (the limit check runs before the seed changes the
  workspace entity, so the retry starts clean, audit ZHO-I4), the pages answer 409 `CONFLICT_001`, imports 409 +
  `Retry-After`. Never more services than the limit.
- Without tenancy every workspace row is locked: the counting writes of the instance run one after the other.

## Test cases and collection runs (1.27.0)

- **Assertion limit.** Saving a new assertion locks the endpoint row (`PESSIMISTIC_WRITE`) inside the write unit, then
  counts and inserts: two saves never pass `runner.max_assertions_per_endpoint`. Edits carry a row version (stale tab:
  409, nothing written); deleting an assertion that is already gone answers 404.
- **Runs.** Each run is its own `run` row; concurrent runs of one service (two users, two workers, the CLI) share no
  row. Every result is flushed on its own and detached (the identity map stays flat in long runs and in worker mode);
  nothing of a run is kept in a service between requests. A run reads its list of endpoints once when it starts (an endpoint
  added meanwhile waits for the next run) and each endpoint's enabled assertions right after its answer. A run stopped by the host's run check is finished `denied` at once.
- **Concurrent-run limit (1.28.0, `runner.max_concurrent_runs`, off by default).** A start locks the workspace row
  (`PESSIMISTIC_WRITE`) in a write unit (`ApiStudioWriteUnit`, READ COMMITTED on MySQL / MariaDB, lost-savepoint safe),
  counts the actor's running runs of the workspace and inserts the new run row before the commit: two starts never pass
  the limit (real-database test on MySQL 8.4, MariaDB 11.4, PostgreSQL 16). Only the start takes the lock; the requests
  of the run hold none.
- **An exception inside a run (1.28.0)** finishes it `failed` / `aborted` with the counts so far (when the entity manager
  is still open) and dispatches the completed event before it is rethrown.
- **A process that dies mid-run** leaves its run `running` with the results written so far; the retention purge removes
  it with the others once it is old enough, and `max_concurrent_runs` stops counting it after `max_run_seconds` + 5
  minutes (1 hour without it). No lock is held across requests.
- **Purge.** `nowo:api-studio:runs:purge` reads the ids of the oldest expired runs (no lock), then deletes their results
  and the runs by id in one short transaction per batch (`BatchWriter`, retried on a lock conflict, at most 3 attempts);
  running runs keep writing meanwhile. It refuses to run inside an open transaction.
- **GDPR.** The erasure anonymises `run.started_by` by primary key in short batches, like the history.

## Row versions of the edit forms (1.20)

REQ-RUNTIME-003 rule 4 for the read-modify-write that spans two requests (render the form, save it):

- **Column**: `row_version INTEGER NOT NULL DEFAULT 1` on the workspace, service, endpoint and environment, and (1.23) on
  the folder, when `folders.enabled` maps it (`Entity\RowVersionTrait`). Not a Doctrine `#[ORM\Version]`: the bundle moves it with atomic statements, so writers
  that carry no version (seed API, documentation, folder moves, variables) never fail on it.
- **Edit form**: a hidden, unmapped `rowVersion` field holds the version the form was rendered from (a 422 shows the
  submitted one again). The save (`Controller\RowVersionEditTrait::saveEdit()`) opens a transaction, runs
  `RowVersionGuard::claim()` — `UPDATE <table> SET row_version = row_version + 1 WHERE id = ? AND row_version = ?` — and
  flushes. One row changed: the save owns the row (its lock is held until the commit). No row: someone saved it (or
  deleted it) after the form was rendered: `StaleEditException`, the transaction is rolled back (only the level the
  save opened), nothing is written.
- **Failure repair** (audit ZH-M1): any failure inside the save rolls back the levels it opened, savepoint-aware. After a
  MySQL / MariaDB deadlock in the flush the server has already rolled the whole transaction back and the flush's
  savepoint is gone (1305 on DBAL 4): the save then closes the connection (its nesting level goes back to 0, the next
  statement reconnects) and rethrows the **original** failure, so the deadlock stays in the chain and answers 409 +
  `CONFLICT_001`. The worker's connection is never left at a wrong nesting level.
- **Lock order** (audit ZH-I2): an edit locks the parent row first (the claim), then its children (the flush). Writers
  without a version lock the child first, then the parent (the listener's bump runs after the child statement): the
  documentation save, variable sync, the seed API. Under contention on the same endpoint or environment the two orders
  can deadlock; the loser answers 409 + `CONFLICT_001` (retry is safe) and nothing of it is stored.
- **Default environment** (audit ZH-L1): an edit that makes its environment the default first locks the workspace row,
  then clears the other defaults with one `UPDATE … SET is_default = false, row_version = row_version + 1` and only then
  claims its own row (`Doctrine\DefaultEnvironmentSwitch`): two such edits run one after the other and the second clears
  the first, so a workspace keeps one default. Since 1.21.1 the create page does the same before its insert
  (`DefaultEnvironmentSwitch::prepareCreate()`: the workspace lock, then every stored default cleared), and an import
  takes the workspace lock before it reads the environments, so creates, edits and imports that set a default run one
  after the other and the last one wins.
- **Two editors on the same version**: the second one's `UPDATE` waits for the first one's row lock, then matches no
  row (MySQL / MariaDB read the latest committed row for an `UPDATE`; PostgreSQL READ COMMITTED re-checks the condition
  on the new row version; under REPEATABLE READ / SERIALIZABLE PostgreSQL raises a serialization failure, which is a
  409 `CONFLICT_001` — a real lock conflict, retryable, unlike the stale edit). Exactly one saves.
- **Stale answer** (HTML): the page re-reads the rows the refused form changed (the main row, its translations or
  variables; orphan removals of the form are cancelled), shows the form again
  with the stored data and the error flash `conflict.stale_edit`, with the status and headers of
  `ConcurrencyConflictSubscriber::answerForStaleEdit()`: 409 + `X-Error-Code: API_STUDIO_STALE_EDIT`, no
  `X-Conflict-Code` and no `Retry-After` (1.21; until 1.20 it was `CONFLICT_001` + `Retry-After`).
  A row deleted meanwhile answers 404. Anywhere else the exception escapes, the conflict subscriber answers it the same
  way (a JSON console route gets `{"error":"stale_edit","code":"API_STUDIO_STALE_EDIT"}`); it is deliberately **not** a
  transaction-doctrine `LockConflictExceptionInterface` any more, so no conflict responder turns it into a retryable
  `CONFLICT_001`.
- **Other writers** (`Doctrine\RowVersionListener`, `postUpdate` / `postPersist` / `postRemove`, every manager): an ORM
  update of a versioned row that does not set `rowVersion` itself, and any write of an endpoint translation or an
  environment variable, runs `UPDATE … SET row_version = row_version + 1 WHERE id = ?` in the flush's transaction and
  records the stored value on the entity. A flush that writes a row and its children moves it once per written row;
  only growth matters. New rows (inserted at 1), claimed rows and rows being deleted are skipped.
- **Worker mode**: the guard is static and the listener stateless; the version lives on the entity (one row per
  request) and in the database, never on a service.
- **Template overrides** that drop the hidden field: the save uses the version this request loaded (last writer wins
  only between two page loads). A malformed value never matches (409 + `X-Error-Code: API_STUDIO_STALE_EDIT`).

## Tests

- `tests/Database/WorkspaceSeedRaceTest.php` (testsuite `Database`): MySQL 8.4, MariaDB 11.4, PostgreSQL 16, a second
  session in its own process (`tests/Database/Support/second-connection.php`):
  - two writers racing for the same new workspace (unique key) — one row, the loser updates it;
  - two seeds of one workspace (row lock) — no lost update, no duplicate;
  - a child row inserted by another session — no duplicate service;
  - a lock held past the lock wait timeout — `ConcurrencyConflict` after 3 attempts, its 409 + `CONFLICT_001` +
    `Retry-After` answer, nothing half-saved, the connection usable for the next seed;
  - scopes compared byte-exact on the server (`project:a`, `project:A`, `project:a.` are three scopes);
  - a scope move into a taken slug — nothing changed, connection usable;
  - a look-alike tenant (`ACME` vs `acme`) sees nothing and does not collide; variable keys that differ in case are two
    variables;
  - a seed after a concurrent move, and the mover with a stale copy in the manager, read the locked row.
- `tests/Integration/Seed` (SQLite): idempotent re-run, update, additive, retry of a unique violation and of transient
  failures, a conflict from below passed on, nested transaction (one attempt), pending changes refused.
- `tests/Unit/EventListener/ConcurrencyConflictSubscriberTest.php`: 409 / 503, `CONFLICT_001` / `CONFLICT_002`
  (committed flag and request watermark), JSON routes, unmapped failures; and the domain stale edit (page and JSON
  route: 409 with `X-Error-Code`, no `X-Conflict-Code`, no `Retry-After`, also with `conflict_status: 503`).
- `tests/Database/RowVersionRaceTest.php` (testsuite `Database`, the same three servers and second session): two
  editors on the same version (the second waits for the lock, then writes nothing); the first editor holding the lock
  while the second's guarded `UPDATE` waits (no lost update); a lock wait timeout on the claim (409 + `CONFLICT_001` +
  `Retry-After`, nothing written, connection usable); a writer without a version after a concurrent bump (atomic: 3,
  never a second 2; a form at the old version is refused); translation and variable writes moving their parent; a
  deadlock in the edit's flush (a second session holds the child, then bumps the parent: on MySQL / MariaDB the edit
  loses with 409 + `CONFLICT_001`, nesting level 0, nothing half-saved, the next save works; PostgreSQL is the control
  where either side may lose); two edits making different environments the default (one default left). 1.21.1: two creates of a
  new default, and a create racing an edit that sets a default (one default left, the last one); a create that cannot
  get the workspace lock (409 + `CONFLICT_001` + `Retry-After`, nothing inserted, connection usable); two imports of the
  same environment (the second waits for the workspace lock and merges: one row); an import of variables racing an edit of
  their environment, into that environment and through a workspace payload (the import waits for the edit's commit and
  merges: one variable, the imported value, nesting level 0). The tests go through the pages' own
  saves (`RowVersionEditTrait::saveEdit()` / `saveNew()`, `WorkspaceImportUnit::run()`).
- `tests/Functional/StaleEditTest.php` (SQLite kernel): each of the four edit pages saved after another save (409,
  `X-Error-Code: API_STUDIO_STALE_EDIT`, no `X-Conflict-Code` and no `Retry-After`, the message, the stored data
  unchanged, the new form saves); two tabs; malformed and missing versions; a 422 keeping the submitted version; a refused environment save changing no default flag; a
  documentation save refusing an older endpoint form; a row deleted meanwhile (404).
- `tests/Functional/TransactionDoctrineHostConflictTest.php` (1.21): a host registering `NowoTransactionDoctrineBundle`
  (its responder at priority 64) with `conflict_status: 503` — a stale edit, bare and wrapped, still answers the plain
  409 + `X-Error-Code` with no `X-Conflict-Code` and no `Retry-After`, while a real deadlock keeps `CONFLICT_001` +
  `Retry-After` (`tests/Functional/App/TransactionDoctrineTestKernel.php`, `App/ConflictProbeController.php`).
- `tests/Integration/Doctrine/RowVersionTest.php` (SQLite): claim, stale claim, bump of a deleted row, child writes,
  ignored entities, the domain stale answer (`API_STUDIO_STALE_EDIT`, and no lock conflict for the classifier).
  1.21.1: a new default created clears every stored default, a new non-default keeps it.
- `tests/Integration/Doctrine/WorkspaceImportUnitTest.php` (SQLite, 1.21.1): an import committed as one unit, a failure
  rolling back only its own level, which failures are retryable (lock conflicts, a lost savepoint, unique violations).
- `tests/Database/HistoryPrivacyDatabaseTest.php` (1.24, the same three servers and second session): the history purge
  while a live writer holds a recent row and an uncommitted new row (no wait, every expired row gone, the writer
  commits); erasure and export byte-exact on the server (`u:UserA`, `u:usera`, `u:UserA `), and the PHP re-check on an
  older case-insensitive MySQL / MariaDB column; a standalone erasure retrying a held row lock then reporting
  `TransientStorageFailure` with nothing half-erased and the connection usable; the same conflict inside a caller's
  transaction propagating at once at the caller's level.
- `tests/Integration/Privacy` (SQLite, 1.24): keyset batches, the folder row version, a caller's transaction joined and
  rolled back, schema fallback, purge batches, `maxBatches`, refusal inside a transaction. `tests/Unit/Privacy/BatchWriterTest.php`:
  retry outside a transaction only, the nesting level repaired.
- `tests/Database/ServiceLimitRaceTest.php` and `ServiceLimitWritersTest.php` (1.26, the same three servers): a create
  that waits for another create's committed service counts it and is refused; another tenant's service insert into an
  interleaved workspace id goes through at once while a count is held (audit ZHO-L1: `ERR 1205` after the lock wait
  before the fix on MySQL / MariaDB); two real counting writers (`Support/counting-writer.php`, the seeder in a second
  process) racing for the last free place: one created, the other refused (or a `ConcurrencyConflict`), never above the
  limit.
- CI job **Databases** (DBAL 3 and DBAL 4) runs the race suite with `--fail-on-skipped`; locally `make test-with-db`.

## Host options

```yaml
nowo_api_studio:
    concurrency:
        conflict_status: 409   # or 503
        retry_after: 1         # seconds, CONFLICT_001 only (never on a stale edit)
```

With transaction-doctrine's bundle registered and `commit_detection` on, the request commit watermark lets the
answer say `CONFLICT_002` when the host or another bundle committed earlier in the same request.

## Residual risks

- (Closed in 1.20: the edit pages of workspaces, services, endpoints and environments are no longer last-writer-wins.)
- (Closed in 1.21.1: creating or importing environments can no longer leave two default environments, and two
  imports into one workspace no longer insert duplicates.)
- Imports lock the workspace's environments with a locking read on the `workspace_id` index: under REPEATABLE READ
  (MySQL default) its next-key locks can also make an environment create of the neighbouring workspace id wait until
  the import commits. Since 1.26.0 an import that opens its own transaction runs at READ COMMITTED on MySQL / MariaDB when a check dispatcher
  is wired (see *Limit checks* below), so this remains only inside a transaction the host opened at REPEATABLE READ, with
  `binlog_format=STATEMENT`, or with no check dispatcher.
- A unique violation inside an import is answered as an import error (422), never retried: the locks leave only the
  file itself as its cause. A writer outside Api Studio's pages (your own SQL) that stores an endpoint translation or a
  folder of the same service meanwhile also gets the import a 422; importing again then merges.
- The inline documentation editor of an endpoint (`…/documentation`, JSON) carries no version: it overwrites the title
  and description of one locale (last writer wins between two documentation saves), but it moves the endpoint's
  version, so an older endpoint edit form is refused instead of reverting it.
- A folder edit form (1.23) is refused after any ORM write of the folder: another edit, a drag & drop of the tree (a move
  renumbers the siblings, so their forms are refused too) or a delete of a folder above it that moves it up. Before 1.23 the
  folder edit was last writer wins; hosts that still run 1.22 keep that.
- Host SQL writes (DBAL, raw SQL) to the five tables that do not add `row_version = row_version + 1` are not seen by
  older forms.
- Hosts that skip the 1.17 column migration (binary tenant columns and variable keys on MySQL / MariaDB, see
  [UPGRADING](UPGRADING.md#to-1170)) keep a case-insensitive unique key: a seed for a tenant id or a variable key that
  differs only in case is refused after its retries instead of creating a second row.
- A nested seed (inside the caller's transaction) reads child rows from the caller's snapshot; the unique keys cover that
  (a row it did not see is refused on insert, not duplicated).
