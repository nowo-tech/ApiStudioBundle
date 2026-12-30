# Upgrading

## Table of contents

- [From 1.0.19 to 1.0.20](#from-1019-to-1020)
- [From 1.0.19 to 1.0.20](#from-1019-to-1020-1)
- [To 1.30.0](#to-1300)
  - [Folder and history indexes (MySQL 9.7 foreign key check)](#folder-and-history-indexes-mysql-97-foreign-key-check)
- [To 1.29.0](#to-1290)
- [To 1.28.0](#to-1280)
- [To 1.27.0](#to-1270)
- [To 1.26.0](#to-1260)
- [To 1.25.0](#to-1250)
- [To 1.24.0](#to-1240)
  - [To 1.24.0](#to-1240-1)
- [To 1.23.1](#to-1231)
- [To 1.23.0](#to-1230)
- [To 1.22.0](#to-1220)
- [To 1.21.1](#to-1211)
- [To 1.21.0](#to-1210)
- [To 1.20.0](#to-1200)
  - [To 1.20.0](#to-1200-1)
- [To 1.19.1](#to-1191)
- [To 1.19.0](#to-1190)
- [To 1.18.0](#to-1180)
- [To 1.17.1](#to-1171)
- [To 1.17.0](#to-1170)
  - [To 1.17.0](#to-1170-1)
- [To 1.16.0](#to-1160)
- [To 1.15.0](#to-1150)
- [To 1.14.0](#to-1140)
- [To 1.13.2](#to-1132)
- [To 1.13.1](#to-1131)
- [To 1.13.0](#to-1130)
- [To 1.12.4](#to-1124)
- [To 1.12.3](#to-1123)
- [To 1.12.2](#to-1122)
- [To 1.12.1](#to-1121)
- [To 1.12.1](#to-1121-1)
- [To 1.12.0](#to-1120)
- [To 1.11.0](#to-1110)
- [To 1.10.1](#to-1101)
- [To 1.10.0](#to-1100)
  - [Security changes (BW audit)](#security-changes-bw-audit)
  - [Template contract (UiKit page contract, REQ-UI-003)](#template-contract-uikit-page-contract-req-ui-003)
  - [Configuration](#configuration)
  - [Behaviour](#behaviour)
- [To 1.9.2](#to-192)
- [To 1.9.1](#to-191)
- [To 1.9.0](#to-190)
- [To 1.8.1](#to-181)
- [To 1.8.0](#to-180)
- [To 1.7.0](#to-170)
- [To 1.6.1](#to-161)
- [To 1.6.0](#to-160)
- [To 1.5.2](#to-152)
- [To 1.5.1](#to-151)
- [To 1.5.0](#to-150)
- [To 1.4.1](#to-141)
- [To 1.4.0](#to-140)
- [To 1.3.1](#to-131)
- [To 1.3.0](#to-130)
- [To 1.2.0](#to-120)
- [To 1.1.0](#to-110)
- [To 1.0.23](#to-1023)
- [To 1.0.22](#to-1022)
- [To 1.0.21](#to-1021)
- [To 1.0.19](#to-1019)
- [To 1.0.18](#to-1018)
- [To 1.0.17](#to-1017)
- [To 1.0.16](#to-1016)
- [General](#general)
- [Before upgrading](#before-upgrading)
- [To 1.0.15](#to-1015)
- [To 1.0.14](#to-1014)
- [To 1.0.13](#to-1013)
- [To 1.0.12](#to-1012)
- [To 1.0.11](#to-1011)
- [To 1.0.10](#to-1010)
- [To 1.0.9](#to-109)
- [To 1.0.8](#to-108)
- [To 1.0.7](#to-107)
- [To 1.0.6](#to-106)
- [To 1.0.5](#to-105)
- [To 1.0.4](#to-104)
- [To 1.0.3](#to-103)
- [To 1.0.2](#to-102)
- [To 1.0.1](#to-101)
- [To 1.0.0](#to-100)
- [Database schema](#database-schema)

## From 1.0.19 to 1.0.20

No breaking changes. **No application upgrade steps.**

```bash
composer update nowo-tech/api-studio-bundle
```

## From 1.0.19 to 1.0.20

No breaking changes. **No application upgrade steps.**

```bash
composer update nowo-tech/api-studio-bundle
```

## To 1.30.0

From **1.29.0**: `composer update nowo-tech/api-studio-bundle`. No configuration change, no API break. With
`folders.enabled: true`, one index of `folder` changes; a `request_history` table that has the index
`api_studio_idx_history_endpoint_actor` (created with `history.scope: user`, whatever the scope is now) changes too.
Run the statements below once per database. With folders off and no such index there is nothing to do.

```bash
composer update nowo-tech/api-studio-bundle
```

### Folder and history indexes (MySQL 9.7 foreign key check)

MySQL 9.7 checks foreign keys in the SQL layer (`innodb_native_foreign_keys=OFF` by default) and skips the child-side
check when the first index led by the foreign key column is composite and the written row has NULL in a later column
of it. Up to 1.29 two indexes had that shape:

- `folder.service_id`: `api_studio_idx_folder_service_parent (service_id, parent_id, sort_order)`; a top-level folder
  (`parent_id` NULL) could be written for a service that does not exist;
- `request_history.endpoint_id`, once `history.scope: user` was used: `api_studio_idx_history_endpoint_actor
  (endpoint_id, executed_by, executed_at)`; a run without an actor (`executed_by` NULL) could be written for a missing
  endpoint. Switching back to `history.scope: endpoint` keeps the index and the `executed_by` column, and every new run
  then has `executed_by` NULL, so MySQL 9.7 never checks the key.

MySQL 8.x, MariaDB, PostgreSQL and SQLite always enforced both keys. 1.30 replaces them with
`api_studio_idx_folder_parent_service (parent_id, service_id, sort_order)` (the children of a folder, or the root
folders of a service, in tree order) and `api_studio_idx_history_actor_endpoint (executed_by, endpoint_id,
executed_at)` (the last runs of a user on an endpoint); the first index led by each foreign key is then its
single-column one (`IDX_A1E4B7ACED5CA9E6` on `folder.service_id`, `IDX_11E70A9F21AF7E36` on
`request_history.endpoint_id`, which Doctrine already created next to the composite index; MySQL used the composite
one, created first). Every other foreign key of the bundle was checked (the test suite writes an orphan row
for each on a fresh schema, every option off and on, on MySQL 8.4 and 9.7, MariaDB 11.4, PostgreSQL 16 and SQLite).

The statements use the default `api_studio_` prefix. With another `table_prefix`, prefix the tables and the named
indexes the same way and take the names of the single-column indexes from `doctrine:schema:update --dump-sql`
(Doctrine derives them from the table name). Run the `folder` statements with folders on. The history statements
depend on the index, not on the current scope. Check whether your database has it (a row means yes):

```sql
-- MySQL / MariaDB
SHOW INDEX FROM api_studio_request_history WHERE Key_name = 'api_studio_idx_history_endpoint_actor';
-- PostgreSQL
SELECT indexname FROM pg_indexes WHERE indexname = 'api_studio_idx_history_endpoint_actor';
-- SQLite
SELECT name FROM sqlite_master WHERE type = 'index' AND name = 'api_studio_idx_history_endpoint_actor';
```

No row: skip the history statements. A row and `history.scope: user`: run them as below. A row and
`history.scope: endpoint`: run the folder statements if they apply, and for the history only drop the index (see
[History index left by a scope switch](#history-index-left-by-a-scope-switch)).

With folders on or `history.scope: user`, `doctrine:migrations:diff` generates the same change (a `DROP INDEX` and a
`CREATE INDEX` per table; the test below runs the schema diff of a 1.29 schema too).

**1. Look for orphan rows** (rows such a server accepted). Run these before and after the change; they must return no
row:

```sql
SELECT f.id, f.service_id FROM api_studio_folder f LEFT JOIN api_studio_service s ON s.id = f.service_id WHERE s.id IS NULL;
SELECT h.id, h.endpoint_id FROM api_studio_request_history h LEFT JOIN api_studio_endpoint e ON e.id = h.endpoint_id WHERE e.id IS NULL;
```

A folder of no service and a run of no endpoint are shown nowhere; delete them (the folders' subfolders belong to the
same missing service; endpoints in them keep their `folder_id` set to NULL through its `ON DELETE SET NULL`):

```sql
UPDATE api_studio_folder SET parent_id = NULL WHERE service_id NOT IN (SELECT id FROM api_studio_service);
DELETE FROM api_studio_folder WHERE service_id NOT IN (SELECT id FROM api_studio_service);
DELETE FROM api_studio_request_history WHERE endpoint_id NOT IN (SELECT id FROM api_studio_endpoint);
```

**2. Change the indexes.**

MySQL / MariaDB:

```sql
ALTER TABLE api_studio_folder DROP INDEX api_studio_idx_folder_service_parent, ADD INDEX api_studio_idx_folder_parent_service (parent_id, service_id, sort_order);
ALTER TABLE api_studio_request_history DROP INDEX api_studio_idx_history_endpoint_actor, ADD INDEX api_studio_idx_history_actor_endpoint (executed_by, endpoint_id, executed_at);
```

If `SHOW INDEX FROM api_studio_folder WHERE Key_name = 'IDX_A1E4B7ACED5CA9E6';` (or the same for
`api_studio_request_history` and `IDX_11E70A9F21AF7E36`) lists no row (MySQL then refuses the statement above with
error 1553, an index needed by a foreign key), use instead, in one statement per table so the foreign key always has
an index:

```sql
ALTER TABLE api_studio_folder ADD INDEX IDX_A1E4B7ACED5CA9E6 (service_id), DROP INDEX api_studio_idx_folder_service_parent, ADD INDEX api_studio_idx_folder_parent_service (parent_id, service_id, sort_order);
ALTER TABLE api_studio_request_history ADD INDEX IDX_11E70A9F21AF7E36 (endpoint_id), DROP INDEX api_studio_idx_history_endpoint_actor, ADD INDEX api_studio_idx_history_actor_endpoint (executed_by, endpoint_id, executed_at);
```

Do not only add a single-column index next to the composite one: MySQL keeps the order of creation among plain
indexes, so the composite one stays first.

PostgreSQL / SQLite:

```sql
DROP INDEX api_studio_idx_folder_service_parent;
CREATE INDEX api_studio_idx_folder_parent_service ON api_studio_folder (parent_id, service_id, sort_order);
CREATE INDEX IF NOT EXISTS IDX_A1E4B7ACED5CA9E6 ON api_studio_folder (service_id);
DROP INDEX api_studio_idx_history_endpoint_actor;
CREATE INDEX api_studio_idx_history_actor_endpoint ON api_studio_request_history (executed_by, endpoint_id, executed_at);
CREATE INDEX IF NOT EXISTS IDX_11E70A9F21AF7E36 ON api_studio_request_history (endpoint_id);
```

The test `tests/Database/ForeignKeyIndexOrderDdlTest.php` rebuilds the 1.29 indexes, runs these statements and checks
that the schema diff is empty afterwards and both keys are enforced (MySQL 8.4 and 9.7, MariaDB 11.4, PostgreSQL 16,
SQLite).

Rollback (1.29): the same statements with the old indexes, `api_studio_idx_folder_service_parent (service_id,
parent_id, sort_order)` and `api_studio_idx_history_endpoint_actor (endpoint_id, executed_by, executed_at)`.

#### History index left by a scope switch

With `history.scope: endpoint` and the index still there, drop it; nothing replaces it (the per-user index of 1.30 is
not mapped with this scope). Run this instead of the history statements above.

MySQL / MariaDB:

```sql
ALTER TABLE api_studio_request_history DROP INDEX api_studio_idx_history_endpoint_actor;
```

If `SHOW INDEX FROM api_studio_request_history WHERE Key_name = 'IDX_11E70A9F21AF7E36';` lists no row, use instead:

```sql
ALTER TABLE api_studio_request_history ADD INDEX IDX_11E70A9F21AF7E36 (endpoint_id), DROP INDEX api_studio_idx_history_endpoint_actor;
```

PostgreSQL / SQLite:

```sql
DROP INDEX api_studio_idx_history_endpoint_actor;
CREATE INDEX IF NOT EXISTS IDX_11E70A9F21AF7E36 ON api_studio_request_history (endpoint_id);
```

The `executed_by` column and `api_studio_idx_history_actor` stay: the personal-data erasure and export still read the
rows stored with the `user` scope. A schema diff keeps proposing to drop both, as it did before 1.30; leave those
statements out of your migration unless you no longer need the stored actor ids.

## To 1.29.0

From **1.28.0**: a minor release, no schema change, no API break.

```bash
composer update nowo-tech/api-studio-bundle
```

**New route.** `nowo_api_studio_io_import_openapi_new` (`{ui.path}/workspaces/import/openapi`, GET and POST) imports an
OpenAPI document into a new workspace. It is mapped to `workspace.create` in `ApiStudioRouteActions` (and has a
`nowo_api_studio_scoped_*` twin with `scope.path`). A host that keeps its own list of the bundle's routes — route-based
listeners for plan limits, firewall or `access_control` rules, route tests — adds it there: it creates a workspace
**and** a service. Inside the transaction, after `ApiWorkspaceCreatedEvent`, the import is checked as
`workspace.import` **on the new workspace**: a permission checker that grants the creator's rights only from
`ApiWorkspaceCreatedCommittedEvent` (after the commit) refuses it (403, nothing kept); grant them from
`ApiWorkspaceCreatedEvent`, or decide `workspace.import` from the tenant-level role. The request's memoised visible
ids are read again before that check (`ApiStudioAuthorization::forgetScope()`). On this route
`ApiWorkspaceCreatedEvent` fires before the `workspace.import` check and the import, so a refused check, a refused
limit or a failed import rolls back what its listeners wrote: keep side effects outside the transaction (mails,
queues, caches, other connections) on `ApiWorkspaceCreatedCommittedEvent`. The page logs an unexpected failure at
warning level (exception class and route) on the controller's logger.

**Dashboard.** Without any workspace the page renders the empty state (block `as_dashboard_empty`) instead of the KPI
tiles and the workbench. An override of `dashboard/index.html.twig` that replaces `nowo_ui_dashboard_cards` keeps
working; to keep only the bundle's empty state, drop an override that drew its own. The workspaces card title moved
from `dashboard.projects` to `dashboard.workspaces`: move an override of that key to the new one.

**Tree filter.** The *Filter endpoints* field of the tree is rendered only while the tree lists an endpoint. To keep it
on every page:

```yaml
nowo_api_studio:
    ui:
        tree_filter: always   # default auto
```

A CSS rule that hid the field on an empty tree can go.

**Wording.** es / fr / pt now say the full name (*Espacios de trabajo*, *Espaces de travail*, *Espaços de trabalho*) for
`nav.workspaces`, `dashboard.stat.workspaces` and `action.new_workspace`: drop translation overrides that only did
that.

## To 1.28.0

From **1.27.0**: a minor release (folds of audits ZIC and ZIH), no schema change, no API break; the behaviour changes
are listed below.

```bash
composer update nowo-tech/api-studio-bundle
```

**Optional run limits (off by default).** `runner.max_concurrent_runs` (running runs per actor and workspace) and
`runner.max_run_seconds` (wall-clock time of one run; past it the run finishes `failed` with the code `time_limit`).
Runs from the pages execute inside the HTTP request: setting `max_run_seconds` below your request time limit lets a long
run end with a report instead of a timeout.

```yaml
nowo_api_studio:
    runner:
        max_concurrent_runs: 2      # null (default) = no limit
        max_run_seconds: 25         # null (default) = no limit
        assertion_time_limit_ms: 2000
        assertion_max_xml_nodes: 5000  # largest XML document an XPath assertion is evaluated on
        assertion_max_xml_bytes: 262144  # its text, attribute, comment and PI values, in bytes
```

**Assertions that may now answer differently (security bounds, audits ZIC-1 and ZIH-1/2).** Check your saved XPath
assertions:

- an XPath assertion on an XML response of more than `runner.assertion_max_xml_nodes` nodes (default 5000: elements,
  text nodes, comments and attributes) answers `too_large`; raise the cap if your responses are larger (the cost of a
  quadratic expression grows with its square); the same when its text, attribute, comment and processing-instruction
  values, with the namespace URIs declared, exceed `runner.assertion_max_xml_bytes` (default 256 KiB), when an element
  has more than 64 namespace declarations in scope, or when a namespace URI is longer than 2 KiB;
- the `namespace` axis (`namespace::*`) is refused in expressions;
- refused when saved, and answering `too_complex` when evaluated: the `following` / `preceding` axes anywhere; the
  `following-sibling` / `preceding-sibling` axes outside a predicate (`//a[following-sibling::b]` is fine,
  `//a/following-sibling::b` is not); predicates nested deeper than 2; inside a predicate the union `|`, the
  `ancestor` axes or an absolute path (`//a[/r/b = .]`, `//a[//b]`); more than one of `..`, `parent::`, the sibling
  axes, `//` or `descendant::` inside the predicates of one expression (`//a[../b][.//c]`), or any of them together
  with a nested predicate (`//a[b[. = ../b]]`). Rewrite them with child paths (`//item[@id='3']/name`), split them
  into several assertions, or move the wide part outside the predicate (`count(//item)`);
- the assertions of one response stop after `runner.assertion_time_limit_ms` (default 2000 ms; `0` turns the deadline
  off, the step and node limits stay);
- a JSON Schema over an object with very many members, `patternProperties` or a long `enum` may now stop at
  `JsonSchemaCheck::MAX_STEPS` (`schema_too_complex`): every member, pattern test and enum candidate counts.

**Runs interrupted by an exception** are now finished `failed` with the code `aborted` and dispatch
`ApiRunCompletedEvent` (status `failed`) before the exception is rethrown: a listener that counted completed runs also
sees these. When the exception closed the entity manager the row is finished through the connection, only while it is
still `running`. A pm.sendRequest refused by the run check carries `code` in the server runner's reply (custom sidecars
may read it).

**`denied_code` of a failed run.** The run report (`RunReport::toArray()`, `report.json`) and `ApiRun::getDeniedCode()`
keep the key `denied_code`; besides the refusal reason of a `denied` run it now carries `time_limit` or `aborted` for a
`failed` run that stopped early (null for a run that ran to the end). A consumer that read a non-null `denied_code` as
"denied" must check `status` too. `ApiRunCompletedEvent` is unchanged (read the run by `runId` for the code).

## To 1.27.0

From **1.26.x**: a minor release, no breaking change for a host that keeps `runner.enabled: false` (the default: no
new table, the assertion and run pages answer 404, the schema is exactly 1.26's).

```bash
composer update nowo-tech/api-studio-bundle
```

**Server script runner: fail closed without a target (the host application Q-AS-1).** If your host listens to
`ApiRequestRunCheckEvent` and runs server scripts through `ApiStudioScriptRunnerInterface` / `ProcessScriptRunner`,
pass `ScriptRunRequest::$target` (`Script\Runner\ScriptRunTarget`): a run without it now gets every `pm.sendRequest`
refused (`{error: 'pm.sendRequest: The request was not sent: a limit of the account was reached.', code:
'run_target_missing'}`, one `warning` per run with `reason: run_target_missing`) instead of being sent unchecked. A host
without a run-check listener (or without an event dispatcher wired to the bundle) sees no change. A PSR-14 dispatcher that
is not Symfony's cannot say whether it has listeners and counts as wired.

**Personal-data export.** The JSON export (`ApiStudioPersonalDataExport::toArray()`, the UserKit export provider) gains
the key `runs_started` (empty while the runner was never enabled); `ApiStudioErasureResult` gains `$runsAnonymised`.

**Turning the runner on** (`nowo_api_studio.runner.enabled: true`, see [CONFIGURATION](CONFIGURATION.md)) maps three
tables. Migrate the Api Studio entity manager (`php bin/console doctrine:migrations:diff --em=<api studio manager>` or
`php bin/console nowo:api-studio:sync-schema`). Reference DDL with the default `api_studio_` prefix, as Doctrine
generates it (the schema test `RunnerSchemaTest` keeps these blocks in step with the mapping):

```sql
-- MySQL 8.4
CREATE TABLE api_studio_run_result (id INT AUTO_INCREMENT NOT NULL, seq_no INT NOT NULL, iteration INT NOT NULL, endpoint_id INT DEFAULT NULL, endpoint_name VARCHAR(255) NOT NULL, method VARCHAR(16) NOT NULL, outcome VARCHAR(16) NOT NULL, response_status INT DEFAULT NULL, duration_ms INT DEFAULT 0 NOT NULL, assertions JSON NOT NULL, error VARCHAR(255) DEFAULT NULL, history_id INT DEFAULT NULL, run_id INT NOT NULL, INDEX api_studio_idx_run_result_run (run_id, seq_no), INDEX IDX_FB4266FC84E3FEC4 (run_id), PRIMARY KEY (id));
CREATE TABLE api_studio_run (id INT AUTO_INCREMENT NOT NULL, folder_id INT DEFAULT NULL, target_name VARCHAR(255) NOT NULL, environment_id INT DEFAULT NULL, environment_name VARCHAR(128) DEFAULT NULL, started_by VARCHAR(64) DEFAULT NULL COLLATE `utf8mb4_0900_bin`, source VARCHAR(16) NOT NULL, status VARCHAR(16) NOT NULL, iterations INT NOT NULL, request_count INT DEFAULT 0 NOT NULL, passed_count INT DEFAULT 0 NOT NULL, failed_count INT DEFAULT 0 NOT NULL, assertions_passed INT DEFAULT 0 NOT NULL, assertions_failed INT DEFAULT 0 NOT NULL, denied_code VARCHAR(64) DEFAULT NULL, started_at DATETIME NOT NULL, finished_at DATETIME DEFAULT NULL, workspace_id INT NOT NULL, service_id INT DEFAULT NULL, INDEX api_studio_idx_run_workspace (workspace_id, started_at), INDEX api_studio_idx_run_started_at (started_at), INDEX api_studio_idx_run_actor (started_by, id), INDEX IDX_798930F82D40A1F (workspace_id), INDEX IDX_798930FED5CA9E6 (service_id), PRIMARY KEY (id));
CREATE TABLE api_studio_assertion (id INT AUTO_INCREMENT NOT NULL, type VARCHAR(32) NOT NULL, target VARCHAR(512) DEFAULT NULL, comparator VARCHAR(32) NOT NULL, expected LONGTEXT DEFAULT NULL, enabled TINYINT DEFAULT 1 NOT NULL, sort_order INT DEFAULT 0 NOT NULL, row_version INT DEFAULT 1 NOT NULL, endpoint_id INT NOT NULL, INDEX api_studio_idx_assertion_endpoint (endpoint_id, sort_order), INDEX IDX_CEBDCA5021AF7E36 (endpoint_id), PRIMARY KEY (id));
ALTER TABLE api_studio_run_result ADD CONSTRAINT FK_FB4266FC84E3FEC4 FOREIGN KEY (run_id) REFERENCES api_studio_run (id) ON DELETE CASCADE;
ALTER TABLE api_studio_run ADD CONSTRAINT FK_798930F82D40A1F FOREIGN KEY (workspace_id) REFERENCES api_studio_workspace (id) ON DELETE CASCADE;
ALTER TABLE api_studio_run ADD CONSTRAINT FK_798930FED5CA9E6 FOREIGN KEY (service_id) REFERENCES api_studio_service (id) ON DELETE SET NULL;
ALTER TABLE api_studio_assertion ADD CONSTRAINT FK_CEBDCA5021AF7E36 FOREIGN KEY (endpoint_id) REFERENCES api_studio_endpoint (id) ON DELETE CASCADE;
```

```sql
-- MariaDB 11.4
CREATE TABLE api_studio_run_result (id INT AUTO_INCREMENT NOT NULL, seq_no INT NOT NULL, iteration INT NOT NULL, endpoint_id INT DEFAULT NULL, endpoint_name VARCHAR(255) NOT NULL, method VARCHAR(16) NOT NULL, outcome VARCHAR(16) NOT NULL, response_status INT DEFAULT NULL, duration_ms INT DEFAULT 0 NOT NULL, assertions JSON NOT NULL, error VARCHAR(255) DEFAULT NULL, history_id INT DEFAULT NULL, run_id INT NOT NULL, INDEX api_studio_idx_run_result_run (run_id, seq_no), INDEX IDX_FB4266FC84E3FEC4 (run_id), PRIMARY KEY (id));
CREATE TABLE api_studio_run (id INT AUTO_INCREMENT NOT NULL, folder_id INT DEFAULT NULL, target_name VARCHAR(255) NOT NULL, environment_id INT DEFAULT NULL, environment_name VARCHAR(128) DEFAULT NULL, started_by VARCHAR(64) DEFAULT NULL COLLATE `utf8mb4_nopad_bin`, source VARCHAR(16) NOT NULL, status VARCHAR(16) NOT NULL, iterations INT NOT NULL, request_count INT DEFAULT 0 NOT NULL, passed_count INT DEFAULT 0 NOT NULL, failed_count INT DEFAULT 0 NOT NULL, assertions_passed INT DEFAULT 0 NOT NULL, assertions_failed INT DEFAULT 0 NOT NULL, denied_code VARCHAR(64) DEFAULT NULL, started_at DATETIME NOT NULL, finished_at DATETIME DEFAULT NULL, workspace_id INT NOT NULL, service_id INT DEFAULT NULL, INDEX api_studio_idx_run_workspace (workspace_id, started_at), INDEX api_studio_idx_run_started_at (started_at), INDEX api_studio_idx_run_actor (started_by, id), INDEX IDX_798930F82D40A1F (workspace_id), INDEX IDX_798930FED5CA9E6 (service_id), PRIMARY KEY (id));
CREATE TABLE api_studio_assertion (id INT AUTO_INCREMENT NOT NULL, type VARCHAR(32) NOT NULL, target VARCHAR(512) DEFAULT NULL, comparator VARCHAR(32) NOT NULL, expected LONGTEXT DEFAULT NULL, enabled TINYINT DEFAULT 1 NOT NULL, sort_order INT DEFAULT 0 NOT NULL, row_version INT DEFAULT 1 NOT NULL, endpoint_id INT NOT NULL, INDEX api_studio_idx_assertion_endpoint (endpoint_id, sort_order), INDEX IDX_CEBDCA5021AF7E36 (endpoint_id), PRIMARY KEY (id));
ALTER TABLE api_studio_run_result ADD CONSTRAINT FK_FB4266FC84E3FEC4 FOREIGN KEY (run_id) REFERENCES api_studio_run (id) ON DELETE CASCADE;
ALTER TABLE api_studio_run ADD CONSTRAINT FK_798930F82D40A1F FOREIGN KEY (workspace_id) REFERENCES api_studio_workspace (id) ON DELETE CASCADE;
ALTER TABLE api_studio_run ADD CONSTRAINT FK_798930FED5CA9E6 FOREIGN KEY (service_id) REFERENCES api_studio_service (id) ON DELETE SET NULL;
ALTER TABLE api_studio_assertion ADD CONSTRAINT FK_CEBDCA5021AF7E36 FOREIGN KEY (endpoint_id) REFERENCES api_studio_endpoint (id) ON DELETE CASCADE;
```

```sql
-- PostgreSQL 16
CREATE TABLE api_studio_run_result (id INT GENERATED BY DEFAULT AS IDENTITY NOT NULL, seq_no INT NOT NULL, iteration INT NOT NULL, endpoint_id INT DEFAULT NULL, endpoint_name VARCHAR(255) NOT NULL, method VARCHAR(16) NOT NULL, outcome VARCHAR(16) NOT NULL, response_status INT DEFAULT NULL, duration_ms INT DEFAULT 0 NOT NULL, assertions JSON NOT NULL, error VARCHAR(255) DEFAULT NULL, history_id INT DEFAULT NULL, run_id INT NOT NULL, PRIMARY KEY (id));
CREATE INDEX api_studio_idx_run_result_run ON api_studio_run_result (run_id, seq_no);
CREATE INDEX IDX_FB4266FC84E3FEC4 ON api_studio_run_result (run_id);
CREATE TABLE api_studio_run (id INT GENERATED BY DEFAULT AS IDENTITY NOT NULL, folder_id INT DEFAULT NULL, target_name VARCHAR(255) NOT NULL, environment_id INT DEFAULT NULL, environment_name VARCHAR(128) DEFAULT NULL, started_by VARCHAR(64) DEFAULT NULL, source VARCHAR(16) NOT NULL, status VARCHAR(16) NOT NULL, iterations INT NOT NULL, request_count INT DEFAULT 0 NOT NULL, passed_count INT DEFAULT 0 NOT NULL, failed_count INT DEFAULT 0 NOT NULL, assertions_passed INT DEFAULT 0 NOT NULL, assertions_failed INT DEFAULT 0 NOT NULL, denied_code VARCHAR(64) DEFAULT NULL, started_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, finished_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL, workspace_id INT NOT NULL, service_id INT DEFAULT NULL, PRIMARY KEY (id));
CREATE INDEX api_studio_idx_run_workspace ON api_studio_run (workspace_id, started_at);
CREATE INDEX api_studio_idx_run_started_at ON api_studio_run (started_at);
CREATE INDEX api_studio_idx_run_actor ON api_studio_run (started_by, id);
CREATE INDEX IDX_798930F82D40A1F ON api_studio_run (workspace_id);
CREATE INDEX IDX_798930FED5CA9E6 ON api_studio_run (service_id);
CREATE TABLE api_studio_assertion (id INT GENERATED BY DEFAULT AS IDENTITY NOT NULL, type VARCHAR(32) NOT NULL, target VARCHAR(512) DEFAULT NULL, comparator VARCHAR(32) NOT NULL, expected TEXT DEFAULT NULL, enabled BOOLEAN DEFAULT true NOT NULL, sort_order INT DEFAULT 0 NOT NULL, row_version INT DEFAULT 1 NOT NULL, endpoint_id INT NOT NULL, PRIMARY KEY (id));
CREATE INDEX api_studio_idx_assertion_endpoint ON api_studio_assertion (endpoint_id, sort_order);
CREATE INDEX IDX_CEBDCA5021AF7E36 ON api_studio_assertion (endpoint_id);
ALTER TABLE api_studio_run_result ADD CONSTRAINT FK_FB4266FC84E3FEC4 FOREIGN KEY (run_id) REFERENCES api_studio_run (id) ON DELETE CASCADE NOT DEFERRABLE;
ALTER TABLE api_studio_run ADD CONSTRAINT FK_798930F82D40A1F FOREIGN KEY (workspace_id) REFERENCES api_studio_workspace (id) ON DELETE CASCADE NOT DEFERRABLE;
ALTER TABLE api_studio_run ADD CONSTRAINT FK_798930FED5CA9E6 FOREIGN KEY (service_id) REFERENCES api_studio_service (id) ON DELETE SET NULL NOT DEFERRABLE;
ALTER TABLE api_studio_assertion ADD CONSTRAINT FK_CEBDCA5021AF7E36 FOREIGN KEY (endpoint_id) REFERENCES api_studio_endpoint (id) ON DELETE CASCADE NOT DEFERRABLE;
```

`started_by` (the actor id) compares exactly on MySQL / MariaDB (binary NO PAD collation, as the history's
`executed_by`); the collation is emitted when the connection's `serverVersion` is set. `run_result.endpoint_id` and
`history_id`, `run.folder_id` and `environment_id` are plain ids (no foreign key: a run report outlives the endpoint,
the history row or the environment it names). Deleting a workspace deletes its runs; deleting a service keeps its runs
with `service_id` NULL; deleting an endpoint deletes its assertions.

Then schedule the retention (`runner.retention_days`, default 30):

```bash
php bin/console nowo:api-studio:runs:purge   # e.g. daily; --dry-run counts, --max-batches=N bounds one call
```

Runs started from the pages execute inside the HTTP request: keep `runner.max_requests_per_run` (default 200) within your
request time limit and use `nowo:api-studio:run` for long runs. Template overrides: `endpoint/show`, `service/show` and
`workspace/show` header actions gain *Assertions*, *Run* and *Runs* (UiKit actions from `ApiStudioPageFactory`, only with
the runner on); new templates `assertion/index`, `assertion/form`, `run/form`, `run/index`, `run/show`. Rebuild
`api-tester.js` if you build your own copy (the console log lists the assertion results).

## To 1.26.0

From **1.25.x**: a minor release, no breaking change, no schema change.

```bash
composer update nowo-tech/api-studio-bundle
```

**Limit checks (AS-LIMITS-1).** A host that enforced plan limits by intercepting routes (a `kernel.controller` listener on
`service_new`, `io_import_openapi`, `io_import_postman`, `execute`, `script_send_request`) can listen to
`ApiServiceCreateCheckEvent` and `ApiRequestRunCheckEvent` instead and drop its route list: every entry point that adds a
service or sends a request asks them, the seed API and the demo command included (see [USAGE](USAGE.md#limit-checks-126)).
Without a listener nothing changes. A host calling `WorkspaceSeeder::seed()` may now get
`ApiStudioLimitDeniedException` when its own listener refuses. A host running the server script runner **must** pass
`ScriptRunRequest::$target` for its limits to apply to `pm.sendRequest` (a refused call hands the script
`{error: ...}`; a run without a target is not checked and logs a `notice` once per run). Compare
`$event->serviceCount() + $event->count` with your limit instead of counting yourself: it is locked per tenant inside
the write unit. Moving a workspace to another tenant or scope is not a create: refuse it on the new
`ApiWorkspaceMoveCheckEvent` (`serviceCount()` of the target tenant + `movedServices`). `WorkspaceScopeMover::move()`
may now throw `ApiStudioLimitDeniedException`, and `nowo:api-studio:tenant:move` may fail with the reason, when your
listener refuses. Rebuild `api-tester.js` if you build your own copy.

**MySQL / MariaDB: READ COMMITTED for the counting writes, only when a check dispatcher is wired.** *New service*,
the imports, `WorkspaceSeeder`, the demo seed, `tenant:move` and `WorkspaceScopeMover` now open their own transaction with
`SET TRANSACTION ISOLATION LEVEL READ COMMITTED` (that transaction only; your session's level is untouched), so the
locked `serviceCount()` never makes another tenant wait. A host with no limit listener (no event dispatcher wired to the
bundle's limit guard) keeps its default isolation and gets no extra round trip. Nothing changes when they run inside a transaction you opened
(its isolation level stays yours) or when the server logs statements (`binlog_format=STATEMENT`). A host listener that
runs inside these units (the check events, Doctrine listeners of their flush) sees rows committed by others since its
previous statement, as on PostgreSQL. Keep check listeners fast: the count's locks last until the write commits.

## To 1.25.0

**Service dialogs.** `_service_action_modals.html.twig` is removed: the service pages include `_service_dialog_shell.html.twig` (one empty
remote dialog `as-service-dialog`) and `_service_kebab_menu.html.twig` carries the openers (`data-nowo-ui-dialog-open`). A host
that overrides `_service_action_modals.html.twig`, the kebab menu, `workspace/show` or `service/show`, or that styles the old ids
(`as-service-export-modal`, `as-service-import-modal`, `as-service-delete-modal`), moves to the new ones; the fragments are
`service/_delete_dialog.html.twig` and `import_export/_service_import_dialog.html.twig`. Rebuild `api-studio-shell.js` if you
build your own copy.

## To 1.24.0

From **1.23.1**:

```bash
composer update nowo-tech/api-studio-bundle
```

### To 1.24.0

From **1.23.x**: a minor release, no breaking change.

```bash
composer update nowo-tech/api-studio-bundle
```

1. **Schema.** Generate and run a migration (`doctrine:migrations:diff`, or the MigrationsKit flow):
   - every host: the index `<prefix>idx_history_executed_at` on the history table (retention purge);
   - `history.scope: user`: the index `<prefix>idx_history_actor` (`executed_by`, `id`), and on MySQL / MariaDB the
     binary NO PAD collation of `executed_by` (`utf8mb4_0900_bin` / `utf8mb4_nopad_bin`; set `serverVersion` in the
     DBAL URL). On a large history table the collation change rebuilds the table: run it in a quiet window, or purge
     first (step 3).
2. **GDPR.** With UserKit installed, the `api_studio` eraser and export section are registered automatically (they
   run when UserKit erases or exports a user). If the application already erases / exports the Api Studio tables,
   set `nowo_api_studio.personal_data.enabled: false`. Without UserKit, call the ports
   `Privacy\ApiStudioPersonalDataEraserInterface` / `ApiStudioPersonalDataExporterInterface` with the actor id
   (`ApiStudioHistoryScope::actorIdsOf($user)` gives them). The export never contains request / response bodies,
   headers or error messages.
3. **Retention.** `history.retention_days` defaults to **90**. Nothing is deleted until you schedule the purge:
   - cron: `bin/console nowo:api-studio:history:purge` (add `--max-batches=N` to bound one run; `--dry-run` counts);
   - Messenger: dispatch `Nowo\ApiStudioBundle\Privacy\PurgeApiStudioHistory` (for example from a Symfony Scheduler
     schedule); the handler is idempotent and a lock conflict reaches your retry strategy. Dispatch it on a bus
     **without** the `doctrine_transaction` middleware: inside a transaction it fails unrecoverably (logged error).
   To keep the history forever, set `history.retention_days: 0`. Check how many rows the first run deletes with
   `--dry-run`.
4. Actor ids: the ports accept every id the bundle stores, including spaces and non-ASCII characters (the default id
   is `u:` + the raw user identifier): valid UTF-8, 1 to 128 characters (64 for `executed_by`), no NUL (control characters an imported identifier carries,
   such as a trailing newline, are accepted). An id the ports refuse is logged by class and skipped by the UserKit
   bridges, never thrown into UserKit.
   With a host `history.actor_resolver`, derive the id from an immutable key (the user id): a host identity eraser with
   a UserKit priority above 150 that anonymises the field the resolver reads makes Api Studio miss the rows.
5. With a dedicated `entity_manager` on its own connection, the Api Studio erasure commits before UserKit's
   transaction (not atomic with it; a retry completes it). On the same connection it joins UserKit's transaction.

## To 1.23.1

From **1.23.0**:

```bash
composer update nowo-tech/api-studio-bundle
```

## To 1.23.0

From **1.22.0**:

```bash
composer update nowo-tech/api-studio-bundle
```

From **1.22.0**:

```bash
composer update nowo-tech/api-studio-bundle nowo-tech/transaction-doctrine nowo-tech/transaction-contract nowo-tech/ui-kit-bundle
```

**Schema (hosts with `folders.enabled: true`):** the folder table gets one additive column, `row_version INTEGER NOT NULL
DEFAULT 1` (existing rows start at 1; nothing is rebuilt; hosts without folders have no folder table and need nothing).
Generate the migration with `doctrine:migrations:diff` (or run `nowo:api-studio:sync-schema`); for reference, with the
default `api_studio_` table prefix (adapt the name to your `table_prefix`):

```sql
-- MySQL / MariaDB / PostgreSQL / SQLite
ALTER TABLE api_studio_folder ADD row_version INT DEFAULT 1 NOT NULL;
-- SQL Server
ALTER TABLE api_studio_folder ADD row_version INT NOT NULL CONSTRAINT DF_api_studio_folder_row_version DEFAULT 1;
-- Oracle
ALTER TABLE api_studio_folder ADD (row_version NUMBER(10) DEFAULT 1 NOT NULL);
```

Deploy the migration with the code: the folder mapping reads and writes the column, so without it the folder pages fail.
Behaviour: a folder edit form saved after another save of the folder (two tabs, or a drag & drop of the tree in between)
is no longer last-writer-wins: it answers 409 with `X-Error-Code: API_STUDIO_STALE_EDIT`, shows the stored data and the
message `conflict.stale_edit`, and writes nothing (same as the workspace, service, endpoint and environment edits since
1.20). Overridden `folder/form.html.twig` templates keep rendering the hidden `rowVersion` field (the UiKit scaffold's
child loop does). Host SQL writes to the folder table that should refuse older forms add `row_version = row_version + 1`.

Nothing else breaks: `nowo_api_studio.ui.header_actions` defaults to `header` (the 1.22 behaviour). Set `page_actions` to
move the create actions to the UiKit page-actions menu. The Composer floors rise to `nowo-tech/transaction-doctrine:
^1.10`, `nowo-tech/transaction-contract: ^1.1` and `nowo-tech/ui-kit-bundle: ^2.21` (the page headers pass
`actionsLayout`, a UiKit 2.21 argument); a host on older versions updates them with the command above.

## To 1.22.0

From **1.21.1**:

```bash
composer update nowo-tech/api-studio-bundle
```

## To 1.21.1

From **1.21.0**:

```bash
composer update nowo-tech/api-studio-bundle
```

From **1.21.0** (patch, **no schema change**, no configuration change):

- Creating an environment and every import (OpenAPI, Postman, environment variables) now lock the workspace row for
  the length of their transaction, like the edit pages and the seed API; imports also lock the workspace's
  environment rows (in id order) after the workspace and the service. Two of them on the same workspace run one
  after the other; keep the database lock wait timeout short for HTTP (a few seconds), as for the edit pages.
- An import that meets a lock conflict answers **409 + `Retry-After: 1`** with the flash `import.error.busy` (new
  translation key; override it in your `NowoApiStudioBundle` catalogue if you translate the bundle). Retrying the same
  import is safe: it merges into the stored rows. Other import failures, unique violations included, keep the 422 +
  `import.error` answer.
- Workspaces that already have **more than one default environment** (left by the races fixed here) keep them until an
  environment of the workspace is saved as the default again. To find them:

  ```sql
  SELECT workspace_id, COUNT(*) FROM api_studio_environment WHERE is_default = true GROUP BY workspace_id HAVING COUNT(*) > 1;
  ```

  (use your table prefix; `is_default = 1` on MySQL / MariaDB). Fix one by editing the environment that should be the
  default and saving it with *Default* checked: the others are cleared.

## To 1.21.0

From **1.20.0** (minor, no schema change; **behaviour change of the stale-edit answer**):

```bash
composer update nowo-tech/api-studio-bundle
```

- **A stale edit is no longer a retryable lock conflict.** An edit form of a workspace, service, endpoint or
  environment saved on a row version that is no longer current answered, in 1.20, **409** with
  `X-Conflict-Code: CONFLICT_001` and `Retry-After`. That is the transaction contract's code for a deadlock or a
  serialization failure, which invites the client to repeat the request. From 1.21 it answers the house domain
  conflict instead: **409** (always, also with `concurrency.conflict_status: 503`) with
  **`X-Error-Code: API_STUDIO_STALE_EDIT`**, **no `X-Conflict-Code`** and **no `Retry-After`**. JSON console routes
  get `{"error":"stale_edit","code":"API_STUDIO_STALE_EDIT"}`. The page answer is unchanged otherwise: the form again
  with the stored data and the message `conflict.stale_edit`, nothing written.
- **Action — any client that retried on `CONFLICT_001`:** a stale edit must now be handled as `409` +
  `X-Error-Code: API_STUDIO_STALE_EDIT` and **must not be retried**. The refusal is permanent: the row version only
  ever grows, so the submitted version can never match again and every repeat of that request is refused in the same
  way (the stored row is never touched by it). A client obeying the old `Retry-After` therefore retried for ever
  instead of stopping. Read the stored row again and let the user decide. Clients keying only on the 409 status, and
  browsers using the pages, need no change.
- **Hosts with `concurrency.conflict_status: 503`:** a stale edit is no longer answered with that status. A permanent
  domain refusal used to leave the bundle as **503 + `Retry-After`**, which proxies, load balancers and monitoring
  read as an outage of the application (and which an intermediary may replay); it is now always a plain 409. The 503
  setting still applies to real lock conflicts.
- **Cross-origin browser clients** must be allowed to read the new header: add `X-Error-Code` to
  `Access-Control-Expose-Headers` on the host's CORS configuration, otherwise the browser hides it and only the 409
  status is visible.
- **Hosts shaping the answer through transaction-doctrine** — a `ConflictExceptionMapperInterface` or a
  `ConflictResponseFormatterInterface` that matched the stale edit — **no longer shape it**: it is not a lock conflict
  any more, so those services never see it. Shape it on `StaleEditException` (or on the 409 + `X-Error-Code` answer)
  instead.
- **`Concurrency\StaleEditException` no longer implements** transaction-doctrine's
  `WriteUnit\LockConflictExceptionInterface`: host code that catches that interface (or registers
  `NowoTransactionDoctrineBundle`, whose responder answered it with `CONFLICT_001` before the bundle's own subscriber
  could) no longer sees a stale edit as a lock conflict. Catch `Nowo\ApiStudioBundle\Concurrency\StaleEditException`
  instead; nothing about retries of real deadlocks, lock wait timeouts or serialization failures changed.

## To 1.20.0

From **1.19.1**:

```bash
composer update nowo-tech/api-studio-bundle
```

### To 1.20.0

From **1.19.1** (minor, no BC break; **one additive column per table**):

```bash
composer update nowo-tech/api-studio-bundle
```

- **Schema** (every host): `row_version INTEGER NOT NULL DEFAULT 1` on the workspace, service, endpoint and environment
  tables. Existing rows start at 1; nothing is rebuilt. Generate the migration with `doctrine:migrations:diff` (or run
  `nowo:api-studio:sync-schema`); for reference, with the default `api_studio_` table prefix (adapt the names to your
  `table_prefix`):

```sql
-- MySQL / MariaDB / PostgreSQL / SQLite
ALTER TABLE api_studio_workspace ADD row_version INT DEFAULT 1 NOT NULL;
ALTER TABLE api_studio_service ADD row_version INT DEFAULT 1 NOT NULL;
ALTER TABLE api_studio_endpoint ADD row_version INT DEFAULT 1 NOT NULL;
ALTER TABLE api_studio_environment ADD row_version INT DEFAULT 1 NOT NULL;
```

  Deploy the migration with the code: the mapping reads and writes the column, so without it those pages fail.
- **Behaviour**: an edit form saved after another save of the same row (two tabs, two editors, or the seed API, a
  documentation save, a folder move or a variable change in between) is no longer last-writer-wins: it answers **409**
  (`concurrency.conflict_status`) with `X-Conflict-Code: CONFLICT_001` + `Retry-After`, shows the stored data and the
  message `conflict.stale_edit`, and writes nothing. See [CONCURRENCY](CONCURRENCY.md#row-versions-of-the-edit-forms-120).
  **Since 1.21 that answer is different** — always 409 with `X-Error-Code: API_STUDIO_STALE_EDIT`, no
  `X-Conflict-Code` and no `Retry-After`: read [To 1.21.0](#to-1210) too when you come from 1.19 or earlier.
- **Overridden templates** of the four edit forms: keep rendering the hidden `rowVersion` field (the UiKit scaffold's
  child loop does). A form posted without it falls back to the version the request loaded (last writer wins between two
  page loads only).
- **Host SQL writes** to those rows (DBAL, raw SQL) that should refuse older forms: add `row_version = row_version + 1`
  to the `UPDATE`. ORM writes do it on their own (`RowVersionListener`).
- **Host code** that builds the four form types itself: nothing to do (option `row_version` defaults to null: no field).

## To 1.19.1

From **1.19.0**:

```bash
composer update nowo-tech/api-studio-bundle
```

## To 1.19.0

From **1.18.0**:

```bash
composer update nowo-tech/api-studio-bundle
```

From **1.18.0** (minor, no BC break; no schema change):

```bash
composer update nowo-tech/api-studio-bundle
```

- Nothing to do for a standard host. New, optional:
  - `Query\ApiWorkspaceQueryInterface` to list or count workspaces (instead of DQL over `api_studio_workspace` or the
    concrete repositories), and `workspaceIdOfService()` / `workspaceIdOfEndpoint()` (instead of loading
    `ApiEndpoint` / `ApiService` in a route guard).
  - `Security\ApiWorkspaceAccessInterface` to check a workspace action by ids (e.g. a host route guard or an API).
    It requires `security.permission_checker`: without one it refuses every call (and logs a warning), since the
    default checker grants everything.
- **DDD hosts** moving off DQL over the bundle's tables, an entity listener on `ApiWorkspace` or an SQL filter on its
  tables: turn the bundle's tenancy on (`tenancy.enabled`, your tenant as `ApiStudioTenantProviderInterface`), record
  ownership from `ApiWorkspaceCreatedCommittedEvent` (ids, after the commit) in your own table keyed by workspace id,
  decide in your permission checker on `$subject->workspaceId` and `$subject->actorId`, then set
  `nowo_api_studio.entity_manager` to a manager of its own.
- **Permission checkers**: `$subject->workspace` is deprecated and is null when the check comes from
  `ApiWorkspaceAccessInterface`; decide on `$subject->workspaceId` (set since 1.12). A checker that dereferences
  `$subject->workspace` without a null check fails there, and that failure is answered as a refusal.
- **`history.actor_resolver`**: now also called on permission checks (for `$subject->actorId`). It must stay cheap and
  must not call `ApiStudioAuthorization`.
- **Event listeners**: prefer the ids to `ApiWorkspaceCreatedEvent::$workspace` / `$user` (deprecated). Every event has
  `occurredAt`. If you construct the bundle's events yourself (tests), nothing changes: the argument is optional and
  last.

## To 1.18.0

From **1.17.1**:

```bash
composer update nowo-tech/api-studio-bundle
```

- **SearchKit groups** (`nowo_api_studio.search_kit.enabled`, opt-in; `composer require nowo-tech/search-kit-bundle:^1.9`):
  nothing changes until you turn it on. Before you do, if a host guard of the studio routes decides more than the
  bundle's checks (organisation membership, a plan), mirror it in a listener of `ApiStudioSearchContextEvent` (deny,
  tenant, link parameters): that guard does not run on a search request. Give the `ui.path` / `scope.path`
  placeholders there too (`setRouteParameters()`), or the group is dropped.

## To 1.17.1

From **1.17.0**:

```bash
composer update nowo-tech/api-studio-bundle
```

```bash
composer update nowo-tech/api-studio-bundle nowo-tech/transaction-doctrine
```

- **Dependency floor**: `nowo-tech/transaction-doctrine` is now `^1.7.1` (was `^1.6`), for the bounded walk over Messenger
  wrapped exceptions (audit UA2-5). A host pinned below 1.7.1 must update it with the bundle.
- `ConcurrencyConflictSubscriber` no longer takes a `$classifier` constructor argument (it was optional and not wired
  by the bundle's services); a host that constructed the subscriber itself with `classifier:` drops that argument.
- Behaviour: a deadlock / lock wait timeout / serialization failure inside a synchronous Messenger
  `HandlerFailedException` on an Api Studio route now answers 409 (`CONFLICT_002` when a handler already succeeded)
  instead of 500.

## To 1.17.0

From **1.16.0**:

```bash
composer update nowo-tech/api-studio-bundle
```

### To 1.17.0

From **1.16.0**: no breaking changes. Workspace scopes are off by default (`scope.enabled: false`: no column, no
route, no query change); the only change every host gets is the lock-conflict answer on Api Studio routes (below).

```bash
composer update nowo-tech/api-studio-bundle
```

- **New dependencies**: `nowo-tech/transaction-doctrine ^1.6` and `nowo-tech/transaction-contract ^1.0` (plain
  libraries; registering `NowoTransactionDoctrineBundle` stays optional).
- **Lock conflicts** (deadlock, lock wait timeout, serialization failure) on an Api Studio route now answer **409** +
  `Retry-After` + `X-Conflict-Code: CONFLICT_001` (or `CONFLICT_002` without `Retry-After` when part was committed)
  instead of a 500. `concurrency.conflict_status: 503` keeps a 503. Unique violations and other database errors are
  unchanged. See [CONCURRENCY](CONCURRENCY.md).
- **Events**: `ApiWorkspaceCreatedEvent`, `ApiWorkspaceCreatedCommittedEvent` and `ApiWorkspaceDeletedEvent` gain an
  appended `?string $scope` (null at tenant level); `ApiStudioSubject` gains `?WorkspaceScope $scope`; `ApiStudioScope`
  gains appended constructor arguments. Code that builds them with positional arguments keeps working.
- **Overridden templates**: the bundle templates now link with `api_studio_path()` instead of `path()` (same output
  without scopes). Overrides may keep `path()`; with a scoped mount switch them to `api_studio_path()` so links stay in
  the mount.

- **Identifier columns** (audit UA-L1 / UA-I3, every MySQL / MariaDB host): `api_studio_environment_variable.variable_key`
  and, with tenancy, `api_studio_workspace.tenant_type` / `tenant_id` get a binary NO PAD collation. Generate the
  migration with `doctrine:migrations:diff` (with `serverVersion` set), or for reference on MySQL 8 (MariaDB:
  `utf8mb4_nopad_bin`; the SQL assumes the default `api_studio_` table prefix: adapt the table names to your
  `table_prefix`). `MODIFY` rebuilds the table on MySQL / MariaDB (a copy of every row, writes blocked meanwhile):
  plan a maintenance window for a large `environment_variable` table.

```sql
ALTER TABLE api_studio_environment_variable MODIFY variable_key VARCHAR(128) CHARACTER SET utf8mb4 COLLATE utf8mb4_0900_bin NOT NULL;
-- with tenancy:
ALTER TABLE api_studio_workspace
    MODIFY tenant_type VARCHAR(32) CHARACTER SET utf8mb4 COLLATE utf8mb4_0900_bin DEFAULT '' NOT NULL,
    MODIFY tenant_id VARCHAR(64) CHARACTER SET utf8mb4 COLLATE utf8mb4_0900_bin DEFAULT '' NOT NULL;
```

  Before migrating, check for keys or tenant ids that differ only in case or trailing spaces (they become distinct;
  the unique keys then admit both). PostgreSQL and SQLite need nothing.
- **Host secret sources** (with scopes): `ApiStudioSecretRef::$scope` is the workspace's scope; authorise references
  against the tenant **and** the scope.

**Turning scopes on** (see [USAGE — Workspace scopes](USAGE.md#workspace-scopes-117)): configure `scope.enabled`,
`scope.resolver`, `scope.access_checker` (both mandatory) and optionally `scope.path`, then migrate. The column is
`host_scope VARCHAR(128) NOT NULL DEFAULT ''` (existing workspaces stay at tenant level), the slug key becomes
per (tenant,) scope. Generate the migration with `doctrine:migrations:diff` (or run `nowo:api-studio:sync-schema`);
for reference, with tenancy on and the default `api_studio_` table prefix (adapt the names to your `table_prefix`):

```sql
-- MySQL 8 (MariaDB: COLLATE utf8mb4_nopad_bin)
ALTER TABLE api_studio_workspace ADD host_scope VARCHAR(128) CHARACTER SET utf8mb4 COLLATE utf8mb4_0900_bin DEFAULT '' NOT NULL;
DROP INDEX api_studio_uniq_workspace_tenant_slug ON api_studio_workspace;
CREATE UNIQUE INDEX api_studio_uniq_workspace_tenant_scope_slug ON api_studio_workspace (tenant_type, tenant_id, host_scope, slug);
CREATE INDEX api_studio_idx_workspace_tenant_scope ON api_studio_workspace (tenant_type, tenant_id, host_scope);

-- PostgreSQL
ALTER TABLE api_studio_workspace ADD host_scope VARCHAR(128) DEFAULT '' NOT NULL;
DROP INDEX api_studio_uniq_workspace_tenant_slug;
CREATE UNIQUE INDEX api_studio_uniq_workspace_tenant_scope_slug ON api_studio_workspace (tenant_type, tenant_id, host_scope, slug);
CREATE INDEX api_studio_idx_workspace_tenant_scope ON api_studio_workspace (tenant_type, tenant_id, host_scope);
```

Without tenancy the old key is `api_studio_uniq_workspace_slug` and the new ones are
`api_studio_uniq_workspace_scope_slug (host_scope, slug)` and `api_studio_idx_workspace_scope (host_scope)`.

## To 1.16.0

From **1.15.0**:

```bash
composer update nowo-tech/api-studio-bundle
```

From **1.15.0**: no breaking changes, nothing to do. Every new option is opt-in and the defaults keep the 1.15
behaviour (`security.access_denied_response: 403`, no feature gate, no host routes).

```bash
composer update nowo-tech/api-studio-bundle
```

- **Hosts on `scripts.mode: sandbox`**: `pm.sendRequest` and persisted script variables now apply your permission
  checker and tenant scope (see CHANGELOG, Security). A user without `workspace.run` / `workspace.edit` on the
  endpoint's workspace now gets 403 there (404 under the `404` policy), as on `/execute`.
- **Optional: replace a host-side route guard.** A host that wrapped the studio in its own listener (plan check, 404 for
  hidden pages, its own route table, its own SQL filter) can move to the bundle:

```yaml
nowo_api_studio:
    tenancy:
        enabled: true                       # tenant columns: see "Tenants and permissions" in USAGE.md
        resolver: App\ApiStudio\OrganizationTenantResolver
    security:
        permission_checker: App\ApiStudio\MyPermissionChecker
        feature_gate: App\ApiStudio\PlanFeatureGate     # ApiStudioFeatureGateInterface
        access_denied_response: 404                      # or keep 403
        host_routes:
            app_api_studio_share: studio.open            # your own studio pages
```

  Then remove the host listener, its route table and SQL filter; keep a test that every host studio route is listed
  in `host_routes` (a host route that is not listed is not guarded by the bundle). Full walkthrough:
  [USAGE.md — Plan gate, 404 policy and host routes](USAGE.md#plan-gate-404-policy-and-host-routes-116).
- **Custom error templates**: under `access_denied_response: 404`, a refused request renders your 404 template. Do not
  print the exception message in it if it differs between layers; the bundle normalises its own message to
  `Not Found`.

## To 1.15.0

From **1.14.0**:

```bash
composer update nowo-tech/api-studio-bundle
```

Target 1.15.0 (sandboxed scripts, opt-in): nothing changes with the default `scripts.mode: inline`, which is
deprecated (`sandbox` becomes the default in 2.0). To switch:

```yaml
nowo_api_studio:
    scripts:
        mode: sandbox
        # limits: { time_ms: 2000 }
```

- The console page then loads an `<iframe sandbox="allow-scripts">` from `<ui.path>/scripts/sandbox`: a host CSP must
  allow `frame-src 'self'` on the Api Studio pages (and can drop `'unsafe-eval'` there). The frame response carries its
  own CSP (header, and the same policy as a `<meta>` tag first in its `<head>`, so a listener that strips or rewrites
  CSP headers does not lift it); a listener that rewrites HTML bodies must leave that route alone. The frame runs
  the scripts in a Worker created from a `blob:` URL (its own policy has `worker-src blob:`); nothing is needed on
  the studio pages for that.
- Server runner with Node: Node 25+ with `--permission` only. The runner refuses every run under older Node or without
  `--permission` (the run fails with the reason); the default Deno command is unaffected.
- Scripts no longer see the page: code that touched `document`, `window.parent`, cookies or storage fails (it ran
  with the user's session before). `pm` works as before; tests registered in a pre-request script are not kept for
  the post phase.
- `api-script-runtime.js` stays loaded (variable storage helpers); it never runs script code in this mode.
- Sandbox mode maps two nullable columns on the workspace and folder tables (workspace / folder scripts). Generate a
  migration (`doctrine:migrations:diff`) after switching, or apply (default `table_prefix`, MySQL):

```sql
ALTER TABLE api_studio_workspace ADD pre_request_script LONGTEXT DEFAULT NULL, ADD post_request_script LONGTEXT DEFAULT NULL;
-- only with folders.enabled: true
ALTER TABLE api_studio_folder ADD pre_request_script LONGTEXT DEFAULT NULL, ADD post_request_script LONGTEXT DEFAULT NULL;
```

  Switching back to `inline` unmaps them (the data stays in the table, unused).
- Sandbox mode also maps the `script_variable` table (`pm.globals` / `pm.collectionVariables`): `id`, `workspace_id`
  (FK, cascade), `service_id` (nullable FK, cascade), `scope_id` (0 or the service id), `variable_key` VARCHAR(128)
  (binary NO PAD collation on MySQL / MariaDB), `value` TEXT, `updated_at`, unique (`workspace_id`, `scope_id`,
  `variable_key`). Generate it with `doctrine:migrations:diff` together with the columns above.
- `ScriptRunRequest` (server runner port) gains two optional trailing arguments, `responseHeaders` and
  `responseTimeMs`; custom `ApiStudioScriptRunnerInterface` implementations should hand them to `pm.response`.
- Workspace and folder scripts exist only in sandbox mode, also when `scripts.server_runner` is enabled
  (`ScriptChainBuilder` leaves those levels out otherwise).
- Globals and collection variables take part in template resolution after the environment: a runner without
  `workspace.edit` whose global or collection variable feeds the URL or the auth of a request gets the usual
  `override_not_allowed` refusal (ER-M1), as for an environment override.

## To 1.14.0

From **1.13.2**:

```bash
composer update nowo-tech/api-studio-bundle
```

Target 1.14.0. From **1.13.x**: nothing to do with the defaults (`folders.enabled: false` maps nothing new).

To enable folders:

```yaml
nowo_api_studio:
    folders:
        enabled: true
        max_depth: 8            # optional
    # security:
    #     folder_permission_checker: App\ApiStudio\FolderSharing   # optional
```

then migrate the Api Studio entity manager (`php bin/console doctrine:migrations:diff --em=<api studio manager>` or
`php bin/console nowo:api-studio:sync-schema`). Reference DDL with the default `api_studio_` prefix (MySQL 8; use
`utf8mb4_nopad_bin` on MariaDB, drop the `COLLATE` clause on PostgreSQL / SQLite):

```sql
CREATE TABLE api_studio_folder (
    id INT AUTO_INCREMENT NOT NULL,
    service_id INT NOT NULL,
    parent_id INT DEFAULT NULL,
    name VARCHAR(128) NOT NULL,
    description LONGTEXT DEFAULT NULL,
    sort_order INT DEFAULT 0 NOT NULL,
    auth_type VARCHAR(32) DEFAULT NULL,
    auth_config JSON NOT NULL,
    headers JSON NOT NULL,
    created_by VARCHAR(128) DEFAULT NULL COLLATE `utf8mb4_0900_bin`,
    created_at DATETIME NOT NULL COMMENT '(DC2Type:datetime_immutable)',
    updated_at DATETIME NOT NULL COMMENT '(DC2Type:datetime_immutable)',
    INDEX api_studio_idx_folder_service_parent (service_id, parent_id, sort_order),
    PRIMARY KEY (id)
);
ALTER TABLE api_studio_folder ADD CONSTRAINT FK_folder_service FOREIGN KEY (service_id) REFERENCES api_studio_service (id) ON DELETE CASCADE;
ALTER TABLE api_studio_folder ADD CONSTRAINT FK_folder_parent FOREIGN KEY (parent_id) REFERENCES api_studio_folder (id);
ALTER TABLE api_studio_endpoint ADD folder_id INT DEFAULT NULL;
ALTER TABLE api_studio_endpoint ADD CONSTRAINT FK_endpoint_folder FOREIGN KEY (folder_id) REFERENCES api_studio_folder (id) ON DELETE SET NULL;
CREATE INDEX api_studio_idx_endpoint_folder ON api_studio_endpoint (folder_id);
```

Prefer the generated migration (constraint names differ); the collation of `created_by` is emitted by the mapping when
the connection's `serverVersion` is set (without it no collation is emitted, since MySQL and MariaDB cannot be told
apart without connecting; set `serverVersion` or add the collation in your migration).

Notes:
- `folder.parent_id` has no ON DELETE action: the database never deletes a folder subtree. Service and workspace
  deletes through Doctrine delete the service's folders in the same flush, subfolders first
  (`FolderParentDetachListener`); a host that deletes services or workspaces with plain SQL must delete their folders
  first (or run `UPDATE <prefix>folder SET parent_id = NULL WHERE service_id IN (…)` in the same transaction).
- Template overrides of `_endpoint_expandable_list.html.twig` / `_service_collection_list.html.twig` (and any host
  list of `service.endpoints`) must filter with `nowo_api_studio_visible_endpoints(endpoints)` when a host folder
  checker hides folders; otherwise those overrides list hidden endpoints (their pages still answer 404).
- Tree moves answer 409 with `Retry-After: 1` when the database reports a lock timeout or deadlock.
- With folders on, header names merge case-insensitively for endpoints inside a folder (the deepest level wins);
  endpoints at the service root keep the 1.13 merge.
- Template overrides: `_sidebar_tree.html.twig` and `_sidebar_endpoints.html.twig` render folders and the drag & drop
  attributes (`data-tree-*`), `_sidebar_folders.html.twig` is new, `service/show.html.twig` has a Folders section,
  `endpoint/show.html.twig` takes `effectiveAuthType` / `effectiveAuthFolder`. Overrides keep working without folders.
- `ApiStudioResourceChangedEvent` gains `TYPE_FOLDER` and `ACTION_MOVED`: listeners should ignore unknown values.
- A host folder checker can only deny; without one nothing changes.

## To 1.13.2

From **1.13.1**:

```bash
composer update nowo-tech/api-studio-bundle
```

From **1.13.1**: no migration. `nowo_api_studio.scripts.confirm_stored` is new and defaults to `true`: with
`scripts.mode: inline`, the request console asks before it runs stored service / endpoint scripts that the browser
session has not approved (dialog `#tester-scripts-confirm-modal` in `endpoint/show.html.twig`, filled by
`api-tester.js`). A host that overrides `endpoint/show.html.twig` should keep that dialog (`nowo_ui_modals` block) and
the `data-scripts-confirm` attribute of `#api-studio-tester` (only `"0"` turns the confirmation off; a missing
attribute asks). Without the dialog, stored scripts are not run and the request is sent without scripts. Set `scripts.confirm_stored: false` to keep the 1.13.1 behaviour; with an overriding `endpoint/show.html.twig` that does
not render `data-scripts-confirm`, that option has no effect and the console keeps asking (fail-safe) until the
override renders the attribute. Browser end-to-end
tests that send requests from endpoints with stored scripts must answer the dialog. The dialog shows each script whole
(wrapped, with its line and character count) and shows invisible or direction-changing characters as `⟨U+XXXX⟩`; an
override of its markup should keep `#tester-scripts-confirm-list`.

## To 1.13.1

From **1.13.0**:

```bash
composer update nowo-tech/api-studio-bundle
```

## To 1.13.0

From **1.12.4**:

```bash
composer update nowo-tech/api-studio-bundle
```

Target 1.13.0. From **1.12.x**: no migration, no configuration change required. The host secret source is opt-in
(`nowo_api_studio.secrets.source`, see USAGE "Host secrets (1.13)"); without it a `{{secret:…}}` value stays an
ordinary secret value, as before. `RequestExecutor::execute()` (internal) gained three optional trailing arguments and
`ApiExecutionResult` an optional `unresolvedVariables` argument; the execute answer gains `unresolved_variables` only
with `error_code: secret_unresolved`.

## To 1.12.4

From **1.12.3**:

```bash
composer update nowo-tech/api-studio-bundle
```

Target 1.12.4. From **1.12.3**: patch release, no migration, no configuration change.

```bash
composer update nowo-tech/api-studio-bundle
```

**Overridden `_sidebar_tree.html.twig` (AS-A11Y-1).** The template has no Twig blocks; its contract is the markup that
`api-studio-shell.js` reads, and it keeps the same hooks (`data-tree-group`, `data-tree-toggle`, `.as-tree-label`,
`.as-tree-chevron`, `.as-tree-children`, `#as-nav-tree`). What changed is where `data-tree-toggle` sits:

- 1.12.4 markup: the `.as-tree-label` row is a plain `<div>`; `data-tree-toggle` is on a `<button type="button"
  class="as-tree-chevron" aria-expanded="…" aria-controls="as-tree-ws-<id>" aria-label="…">` before the workspace
  link, and the children `<div class="as-tree-children">` carry `id="as-tree-ws-<id>"`. Label key:
  `sidebar.toggle_workspace` (`%name%` = workspace name).
- An override still on the old markup (`<div class="as-tree-label" data-tree-toggle role="button" tabindex="0">`
  wrapping the link) does not break: a click on the link navigates, a click elsewhere on the row and Enter / Space on
  the row toggle it, and the script now also sets `aria-expanded` on it. It still fails axe `nested-interactive`, so
  copy the new row markup into the override to get the fix.
- The theme CSS styles `button.as-tree-chevron`; an override that keeps a `<span class="as-tree-chevron">` inside the
  button should drop that class from the span (or use the 1.12.4 markup) to avoid a double rotation.

**`scripts.mode: disabled` (AS-SCRIPTS-1, QE-A-L1).** The console now sends requests without the script runtime. An
override of `endpoint/show.html.twig` that still renders the pre/post script tabs in disabled mode gets them hidden by
`api-tester.js`. Copy the new `data-scripts-mode="{{ nowo_api_studio_scripts_enabled() ? 'inline' : 'disabled' }}"`
attribute onto `#api-studio-tester` in such an override: with it, scripts never run in disabled mode even if the
runtime script is still loaded.

**Error messages (QE-A-M1).** `error_message` in the `/execute` answer and in the history is masked with the secret
values of the request, and the `execute_failure` log record carries the exception class instead of its message. Log
alerts that matched on transport messages should match on `error` (class) and `host`.

## To 1.12.3

From **1.12.2**:

```bash
composer update nowo-tech/api-studio-bundle
```

## To 1.12.2

From **1.12.1**: patch release, no migration, no configuration change.

```bash
composer update nowo-tech/api-studio-bundle
```

`EntityManagerBoundarySubscriber` (internal) now tracks each console run as a frame (Command + input) at
`console.command` / `console.error` / `console.terminate` priority `PHP_INT_MAX` and also listens to `console.error`
and Messenger `WorkerMessageSkipEvent`, so a host listener that throws or stops the propagation can no longer stop the
clears of the bundle-owned entity manager in a long-lived process (audits NM and NL2-v). `onKernelTerminate()`,
`onConsoleCommand()` and the new console methods take the event object; they are not a public API.

## To 1.12.1

From **1.12.0**:

```bash
composer update nowo-tech/api-studio-bundle
```

## To 1.12.1

```bash
composer update nowo-tech/api-studio-bundle
```

Patch release. No schema change, no configuration change and no asset rebuild. Nothing to change.

- **`entity_manager` set (DDD host).** The bundle now clears its dedicated manager at every request, Messenger and
  console boundary, and recreates it when a failed write closed it (`EntityManagerBoundarySubscriber`). Do not keep Api
  Studio entities loaded through that manager across requests or messages in your own services.
- **Standard host (`entity_manager` unset or naming your default manager).** Nothing changes: the bundle still never
  clears your manager. A host that removes or bypasses `services_resetter` must clear its own entity managers at every
  boundary (see [FRANKENPHP-WORKER-AUDIT](FRANKENPHP-WORKER-AUDIT.md#usage-recommendations-in-worker-mode)).

## To 1.12.0

From **1.11.x**: no configuration change for standard hosts (entities on the default entity manager).

- **Dedicated entity manager (optional):** set `nowo_api_studio.entity_manager: <name>` with that manager declared
  under `doctrine.orm.entity_managers`. The bundle then stops prepending its mapping to the ORM configuration and maps
  the entities on that manager only; move the Api Studio tables to its connection (or point it at the same database).
  Migrations for the Api Studio tables belong to that manager (`doctrine:migrations:diff --em=<name>` or
  `nowo:api-studio:sync-schema`, which now uses it).
- **Events:** new `ApiWorkspaceCreatedCommittedEvent`, `ApiStudioResourceChangedEvent`, `ApiRequestExecutedEvent`.
  `ApiWorkspaceCreatedEvent` gained `workspaceId`, `slug` and an optional fourth constructor argument `actorId`;
  `ApiStudioSubject` gained `workspaceId`. Nothing removed.
- **Tenancy:** `tenancy.provider` (request-free) is an alternative to `tenancy.resolver`; setting both fails the build.
- Hosts that decorated or replaced Api Studio controllers and relied on the autowired default `EntityManagerInterface`
  now receive the service `nowo_api_studio.entity_manager` (same object in a standard host).

## To 1.11.0

From **1.10.1**:

```bash
composer update nowo-tech/api-studio-bundle
```

- **Locale**: `ui.locale_scope` now defaults to `routes`. The Api Studio locale (session) is applied to Api Studio
  routes only, not to the host's own pages. Set `global` to keep the 1.10 behaviour.
- **Tenancy / per-user history** are opt-in and need a migration when enabled (see
  [USAGE.md — Tenants and permissions](USAGE.md#tenants-and-permissions)); with the defaults the schema is unchanged.
- **Permissions**: with `security.permission_checker` unset everything stays granted. Hosts that wrapped the bundle
  with their own route guard and Doctrine filter can move the decisions into a checker and a tenant resolver.
- **Slugs**: the new-workspace form starts with an empty slug (derived from the name on save). A new or edited slug
  must be lowercase letters / digits with single `-` or `_` between them; unchanged legacy slugs are accepted.
- **Doctrine**: the bundle registers a disabled ORM filter `nowo_api_studio_tenant` (prepended under
  `doctrine.orm.filters`); it is only enabled during Api Studio requests with tenancy on.
- **Runners**: a user with `workspace.run` but not `workspace.edit` can no longer change the URL, auth or
  secret-header variables from the console (`/execute` → 422 `override_not_allowed`).
- **Dependencies**: `symfony/yaml` `^7.4.23 || ^8.1.11` (security advisory); run `composer update symfony/yaml`.
- **History actor ids** (`history.scope: user`) are `u:<identifier>` or `h:<hash>`; a custom resolver must return
  1–64 printable characters.
- **Secrets**: every secret value is encrypted afresh on save (no pass-through of payload-shaped input); values stored by
  earlier releases read as before. `secrets:status` accepts `--tenant=type:id`.
- **Placeholders**: `attr.placeholder` of the service base URL and the variable key fields are translation keys
  (`api_service_form.base_url.placeholder`, `api_environment_variable_form.variable_key.placeholder`) with an
  `%example%` parameter; overridden themes see strings.
- **Routing**: `routes.yaml` now imports a route loader; host imports keep working and the route names and paths are
  the same. Placeholders in `ui.path` get `[^/]+` unless `ui.path_requirements` says otherwise.
- New optional constructor arguments (appended): `ApiStudioPageFactory`, `StudioNavigationProvider`,
  `ApiStudioExtension` (Twig), `DemoSeedService`, `SeedDemoCommand`, `TablePrefixSubscriber`, `ApiStudioAccessSubscriber`,
  `LocaleSubscriber`. `ApiWorkspaceRepository::navigationRows()` takes an optional scope.

## To 1.10.1

From **1.10.0**:

```bash
composer update nowo-tech/api-studio-bundle
```

No configuration or schema change.

- **Duplicate slugs** now answer 422 with a form error instead of a 500 (workspace, service, environment, endpoint).
  A host that de-duplicated slugs itself (for example by suffixing `-2` in a Doctrine listener before validation) keeps
  working unchanged.
- **Secrets that cannot be decrypted fail closed.** Run `bin/console nowo:api-studio:secrets:status` after deploying:
  it lists the ids of secret variables the configured key cannot open (exit code 1). Those variables show *Needs
  re-entry*; requests that use them are not sent, and exports carry `null`. Enter the values again, or restore the key
  they were written with (`nowo_api_studio.secrets.encryption_key`, default `kernel.secret`). Before this release such
  values were sent upstream as ciphertext and wrapped in a second encryption on save. Such a doubly wrapped row is now
  recognised: it is unwrapped when the key opens the inner payload, and flagged *Needs re-entry* otherwise.
- `ApiEnvironmentVariable::getValue()` returns `''` for an unreadable secret; `ApiEnvironment::getVariableMap()` leaves
  it out (`getUnreadableVariableKeys()` lists them). `ApiExecutionResult` has two appended constructor arguments
  (`errorCode`, `unreadableVariables`); `toArray()` adds `error_code` and `unreadable_variables` only when set.
- `SecretVariableEncryptionListener` takes an optional logger (appended argument).

## To 1.10.0

From **1.9.2**:

```bash
composer update nowo-tech/api-studio-bundle
```

From **1.9.2**:

```bash
composer update nowo-tech/api-studio-bundle
php bin/console assets:install
```

### Security changes (BW audit)

- **Re-generate `.env` exports** made with an earlier version and review them before loading: they may contain
  `$(…)` / `${…}` that Symfony Dotenv executes / expands, or extra lines injected through descriptions.
- `nowo_api_studio.enabled`, `security.allow_unauthenticated` and `execution_url_allowlist_required` must be literal
  booleans (`%env(bool:…)%` is refused). `allow_unauthenticated: true` now needs `kernel.debug` and is refused in `prod`.
- New `execution_max_response_bytes` (default 10 MiB): raise it if you test APIs that return bigger bodies.
- Secret variables: the console sends `{{name}}` for secrets and the server resolves them, so a browser script that
  read a secret with `pm.environment.get()` now gets the placeholder. The edit form shows secrets as an empty password
  field: leave it empty to keep the value. SOAP credentials are no longer sent to a `soap:address` on another origin
  than the WSDL.
- Deleting a workspace asks for its name (checked on the server).
- Requires UiKit `^2.17.2` and FormKit `^2.14`.

### Template contract (UiKit page contract, REQ-UI-003)

- The pages now render inside **`nowo_ui_kit.layouts.admin`** (default `@NowoUiKit/layout/admin.html.twig`). Point it at
  your layout or a one-file bridge once for every UiKit bundle; see
  [CONFIGURATION.md](CONFIGURATION.md#embedding-in-the-host-layout-req-ui-001--req-ui-003). Leave
  `nowo_api_studio.ui.layout_template` unset (`null`). The 1.x default `@NowoApiStudioBundle/layout.html.twig` is read
  as `null`.
- A custom `ui.layout_template` that renders `{% block body %}` (pre-1.10) still works through a **deprecated** bridge
  (deprecation notice; removed in 2.0): render the UiKit canonical blocks or switch to `nowo_ui_kit.layouts.admin`.
- **Removed templates:** `layout.html.twig` (Tabler CDN shell: rail, top bar, theme toggle), `base.html.twig`,
  `_delete_confirm.html.twig`, `_locale_switcher.html.twig`. Overrides of these files under
  `templates/bundles/NowoApiStudioBundle/` are ignored now: delete them. The theme toggle and the locale switcher of the
  host layout (UiKit `_theme_toggle` / `_locale_switcher`, linking to the `nowo_api_studio_locale_switch` route) replace them.
- **Page templates** extend UiKit scaffolds and read `page` (view model) instead of the old blocks `title`,
  `topbar_title`, `topbar_badge`, `topbar_actions`, `body`, `stylesheets`, `javascripts`. Overrides of page templates
  must be redone on the new blocks (`nowo_ui_list_row`, `nowo_ui_show_sections`, `nowo_ui_form_body`,
  `nowo_ui_dashboard_cards`, `nowo_ui_modals`, `nowo_ui_styles`, `nowo_ui_scripts`) — or deleted, which is the
  recommended path (theme UiKit instead). Variables removed: `title` (form pages), `pagination` (workspace list: now
  `page.pagination`), `workspaces` / `services` / `endpoints` / `environments` on list pages (now `page.rows`), the
  `as_active_*` variables (now `nav_active` of `_workbench.html.twig`).
- **Partials:** `_service_kebab_menu.html.twig` renders the UiKit kebab; `_service_action_modals.html.twig` renders UiKit
  `<dialog>`s (ids unchanged); `_sidebar_tree.html.twig` takes `nav_active` and `bundle`.
- Assets: `api-studio-theme.css` no longer styles `html`, `body` or links globally and no longer defines a palette on
  `:root`; it maps its colours to the `--nowo-ui-*` tokens. Remove overrides that targeted `.as-shell`, `.as-rail`,
  `.as-topbar`, `.as-flash`, `.as-modal`, `.as-kebab-*` or `--as-bg-app`.

### Configuration

- `nowo_api_studio.ui.css_framework` is **deprecated** (default `null`): move the value to `nowo_ui_kit.css_framework`.
- The FormKit `api_studio` profile only sets the semantic `nowo-ui-input` class: Bootstrap / Tailwind field classes come
  from your form theme.

### Behaviour

- Flash messages are translated when added; invalid form submissions return HTTP 422.
- With Symfony ≥ 7.3 the bundle routes no longer appear through `routing.controllers`: import
  `@ApiStudioBundle/Resources/config/routes.yaml` explicitly (as documented) if you relied on that side effect.

## To 1.9.2

From **1.9.1**:

```bash
composer update nowo-tech/api-studio-bundle
```

- **Upgrade before running the API Studio schema sync again.** Earlier versions could emit `DROP TABLE` for every non-bundle table (no Doctrine `schema_filter`). From this release only the API Studio tables are created or altered. If you ran it on a shared database, check your tables and restore from backup if needed.

## To 1.9.1

From **1.9.0**:

```bash
composer update nowo-tech/api-studio-bundle
```

## To 1.9.0

From **1.8.1**:

```bash
composer update nowo-tech/api-studio-bundle
```

## To 1.8.1

From **1.8.0**:

```bash
composer update nowo-tech/api-studio-bundle
```

## To 1.8.0

From **1.7.0**:

```bash
composer update nowo-tech/api-studio-bundle
```

**Behaviour changes (security):**

- An empty effective role list (`security.access_roles: []` **and** legacy `ui.required_roles: []`) used to disable the
  bundle's role check (everyone reaching `ui.path` got in). It now fails container compilation. Configure a role, set
  `security.access_checker`, or — dev/demo only — `security.allow_unauthenticated: true`.
- With `enabled: true` the container no longer compiles when form CSRF protection is unavailable. Keep
  `framework.csrf_protection: true` and `framework.form.csrf_protection: true` (the Symfony defaults when
  `symfony/security-csrf` is installed; it is already a dependency of this bundle).
- Default configuration (`ROLE_ADMIN`, CSRF on) is unaffected.

## To 1.7.0

From **1.6.1**:

```bash
composer update nowo-tech/api-studio-bundle
```

- **Template overrides (REQ-TWIG-005):** the views no longer contain raw form controls.
  - `_delete_confirm.html.twig` takes `csrf_token_id` (e.g. `'delete' ~ entity.id`) instead of `token`; overrides or includes that still pass `token` must switch to `csrf_token_id`.
  - `endpoint/show.html.twig` renders the tester controls from the new `testerForm` variable (always passed by `ApiEndpointController::show()`); ids, names and classes read by the scripts are unchanged.
  - `_sidebar_tree.html.twig` and `_service_action_modals.html.twig` build their forms with the new Twig functions `api_studio_tree_filter_form()` / `api_studio_service_modal_forms()`; `service/form` and `workspace/form` delete buttons use `api_studio_csrf_form()`.
  - Delete actions (workspace, service, endpoint, environment) validate the posted `_token` through `CsrfOnlyType` (same token ids, extra fields such as `redirect` / `confirmation` still accepted).

## To 1.6.1

From **1.6.0**:

```bash
composer update nowo-tech/api-studio-bundle
```

## To 1.6.0

From **1.5.2**:

```bash
composer update nowo-tech/api-studio-bundle
```

- The workspace list is now paginated with `nowo_api_studio.ui.list_page_size` (default 50 rows) and the dashboard shows at most that many workspace cards. Raise the value if you relied on seeing every workspace on one page. If you override `workspace/index.html.twig` or `dashboard/index.html.twig`, note the new variables `pagination` (workspace list) and `workspaceCount` (dashboard).

## To 1.5.2

From **1.5.1**:

```bash
composer update nowo-tech/api-studio-bundle
```

## To 1.5.1

From **1.5.0**:

```bash
composer update nowo-tech/api-studio-bundle
```

## To 1.5.0

From **1.4.1**:

```bash
composer update nowo-tech/api-studio-bundle
```

From **1.4.1**:

```bash
composer update nowo-tech/api-studio-bundle nowo-tech/form-kit-bundle nowo-tech/ui-kit-bundle -W
```

Requires **FormKit ^2.13** and **UiKit ^2.5.1** (UiKit 1.x dropped).

What hosts may notice:

- **Removed JavaScript:** `api-form-locale-tabs.js`. Remove it from any template override or asset list that loads it
  (`asset('api-form-locale-tabs.js', 'nowo_api_studio')`); the tabs are driven by UiKit's `nowo-ui-tabs.js`, which
  `base.html.twig` now loads with the other UiKit runtimes (UiKit `scripts` partial). Layout overrides that replace
  `nowo_ui_scripts` must include `{{ include(nowo_ui_partial('scripts')) }}`.
- **Changed DOM ids / classes:**
  - endpoint form: `#endpoint-form-locale-tabs` (tab list) → `#endpoint-form-locale` (root,
    `[data-nowo-ui-locale-tabs]`), buttons `#tab-endpoint-form-locale-<locale>`, panels
    `#tab-endpoint-form-locale-<locale>-panel`; `[data-form-locale]` / `[data-form-locale-panel]` are gone;
  - show page: `#endpoint-doc-locale-tabs` → `#endpoint-doc-locale`, `[data-doc-locale]` buttons →
    `#tab-endpoint-doc-locale-<locale>`; the single `#endpoint-doc-title-view` / `#endpoint-doc-desc-view` become one
    `[data-doc-title]` / `[data-doc-description]` per locale panel;
  - `.as-locale-tab`, `.as-locale-tab-panel`, `.is-active` and `.as-doc-locale` are gone: style
    `.nowo-ui-locale-tabs*` or the UiKit theme slots `tabs`, `tab`, `tab_active`, `tab_panel`.
- **Delete confirmation:** the endpoint / environment delete buttons open `dialog#endpoint-delete-confirm` /
  `#environment-delete-confirm` (UiKit confirm) instead of the browser `confirm()`; E2E tests that accepted the native
  dialog must click the dialog's delete button instead.
- Overrides of `endpoint/form.html.twig`, `endpoint/show.html.twig` or `environment/form.html.twig` should be
  re-copied (see [TEMPLATES](TEMPLATES.md)).

## To 1.4.1

From **1.4.0**:

```bash
composer update nowo-tech/api-studio-bundle
```

## To 1.4.0

From **1.3.1** — SOAP auth headers, raw envelope mode, working Catastro demo

```bash
composer update nowo-tech/api-studio-bundle
```

- SOAP endpoints whose body is a complete SOAP envelope (XML containing an `Envelope` element) are now sent as-is (raw-envelope mode) instead of being parsed as JSON parameters, which used to call the operation with **no** parameters. Such endpoints now reach the SOAP endpoint URL (service URL without `?wsdl`) directly: set the endpoint **SOAP action** to the exact SOAPAction the server expects (often the full URI from the WSDL binding), and allow that host in `execution_url_allowlist` if you use one. JSON bodies are unaffected.
- Demo data: run `php bin/console nowo:api-studio:seed-demo --fresh` to replace the old Catastro SOAP examples with the working ones (plain re-seeding only adds the new endpoint, service and variables).
- SOAP executions whose endpoint answers with an unfollowed redirect (3xx) now fail with `HTTP 3xx … not followed` instead of reporting success with an empty result. Raise `execution_max_redirects` if the SOAP endpoint legitimately redirects.

## To 1.3.1

From **1.3.0** — new/edit forms render (workspace, service, environment, endpoint)

```bash
composer update nowo-tech/api-studio-bundle
```

- No breaking changes. No application upgrade steps.

## To 1.3.0

From **1.2.0** — security - SOAP WSDL and calls routed through the guarded HTTP client; secrets masked in stored history headers and bodies.

```bash
composer update nowo-tech/api-studio-bundle
```

- **SOAP outbound policy:** the SOAP endpoint (`<soap:address location>` in the WSDL) is now validated like any other execution URL. If you use `execution_url_allowlist`, it must also allow the SOAP endpoint host (and the hosts of any imported WSDL/XSD documents), not only the WSDL URL. WSDL redirects follow `execution_max_redirects` (default `0`), WSDLs that declare a DTD are rejected, and the SOAP read timeout is now `ui.request_timeout_seconds` (no longer `default_socket_timeout`).
- **History redaction:** values of secret environment variables are now masked in stored request headers and bodies as well. Existing history rows are not rewritten; purge them if they may contain secrets.

## To 1.2.0

From **1.1.0** — secrets redacted from stored history URLs/headers; environments option wired; Symfony >=7.4.

```bash
composer update nowo-tech/api-studio-bundle
```

- **Requirements:** Symfony **^7.4 || ^8.0** (was `^7.0 || ^8.0`). Upgrade Symfony 7.0–7.3 apps to 7.4 LTS first.
- **New workspaces get environments:** creating a workspace from the UI now creates the environments listed in `nowo_api_studio.environments` (default `dev`, `test`, `prod`). Set `environments: []` to keep the previous behaviour (no environments).
- **History redaction:** request URLs and the service's custom API-key header are redacted before history is stored. Existing history rows are not rewritten; purge them if they may contain secrets.

## To 1.1.0

From **1.0.23** — security: fail closed when disabled, SSRF guard on every hop, host-exact allowlist, custom access checker enforced.

```bash
composer update nowo-tech/api-studio-bundle
```

- **Allowlist semantics:** plain `execution_url_allowlist` entries are now host matches, not substrings. Use `.example.com` (or `*.example.com`) for subdomains and `https://host[:port]/path` to pin scheme/port/path; path-only or partial-host entries must become `#regex` patterns.
- **Redirects** are no longer followed when executing requests; 3xx responses are shown as-is. Set `execution_max_redirects: N` to follow them (hops are still blocked from private networks, not re-checked against the allowlist).
- Hosts that do not resolve, or resolve to reserved ranges (CGNAT, ULA, documentation, multicast…), are now rejected.
- `enabled: false` now returns 404 for all Api Studio routes; a custom `security.access_checker` is now actually called (make sure it returns `true` for intended users).
- `POST …/execute/{id}` returns 400 when `environment_id` belongs to another workspace.

## To 1.0.23

From **1.0.22** — dependency refresh and repository maintenance.

```bash
composer update nowo-tech/api-studio-bundle
```

- No breaking changes. No application upgrade steps.

## To 1.0.22

From **1.0.21** — dependency updates and Doctrine ORM `SortDirection` mapping.

```bash
composer update nowo-tech/api-studio-bundle
```

- No breaking changes. **No application upgrade steps.**
- The bundle now requires `doctrine/orm` `^3.7` (Doctrine ORM 2.x is no longer supported); `#[ORM\OrderBy]` mappings use
  the `SortDirection` enum (native on PHP 8.6, polyfilled by `symfony/polyfill-php86` on older PHP).

## To 1.0.21

From **1.0.20** — REQ-CS-008 Igor FrankenPHP worker audit (igor-php require-dev, igor.json, make igor).

```bash
composer update nowo-tech/api-studio-bundle
php bin/console cache:clear
```

- **Twig:** the sidebar tree is no longer exposed as the `nowo_api_studio_nav_tree` global. Template overrides that
  used it must call the new `api_studio_nav_tree()` function instead (`{% for ws in api_studio_nav_tree() %}`).
  The tree is now built only when a template asks for it, so host pages no longer query the Api Studio catalog.
- No configuration changes.
- No application upgrade steps for require-dev Igor tooling (REQ-CS-008). Consumers do not pull `igor-php/igor-php` transitively.

## To 1.0.19

From **1.0.18** — No application upgrade steps (SECURITY re-audit docs only).

```bash
composer update nowo-tech/api-studio-bundle
```

## To 1.0.18

From **1.0.17** — Flex recipe adds `config/packages/security_nowo_api_studio.yaml` (`access_control` for `/api-studio`). Review and merge with your host security config if you already cover those paths.

```bash
composer update nowo-tech/api-studio-bundle
```

## To 1.0.17

From **1.0.16** — No application upgrade steps.

```bash
composer update nowo-tech/api-studio-bundle
```

## To 1.0.16

From **1.0.15** — No application upgrade steps. **Demos only:** Hot Reload Bundle `^1.4` (FrankenPHP Mercure/`hot_reload`, `dev`/`test`).

```bash
composer update nowo-tech/api-studio-bundle
```

## General

Follow [CHANGELOG.md](CHANGELOG.md) for breaking changes between versions.

## Before upgrading

1. Read the release notes on GitHub.
2. Run your test suite and `composer audit`.
3. Back up the database if you store Api Studio entities in production.

## To 1.0.15

From **1.0.14** — adds required **FormKitBundle** and **Twig Extra** (REQ-TWIG-004).

```bash
composer update nowo-tech/api-studio-bundle
php bin/console assets:install
php bin/console cache:clear
```

Composer pulls `nowo-tech/form-kit-bundle` `^2.0`, `twig/extra-bundle` `^3.12`, and `twig/string-extra` `^3.12`. Register if Flex did not:

```php
Nowo\FormKitBundle\NowoFormKitBundle::class => ['all' => true],
Twig\Extra\TwigExtraBundle\TwigExtraBundle::class => ['all' => true],
```

Admin form types use profile `api_studio` via `#[FormKitConfig]`. The bundle prepends that profile (and aligns FormKit `css_framework` from `nowo_api_studio.ui.css_framework`) when the host has not defined those keys under `nowo_form_kit`. Host values are not overwritten.

**Maintainers:** `composer twig:lint` / `composer twig:fix` use `.twig-cs-fixer.php`.

No schema changes.

## To 1.0.14

From **1.0.13** — adds required **UiKitBundle** dependency (REQ-UI-001-kit).

```bash
composer update nowo-tech/api-studio-bundle
php bin/console assets:install
php bin/console cache:clear
```

Composer pulls `nowo-tech/ui-kit-bundle` `^1.4`. Register `Nowo\UiKitBundle\NowoUiKitBundle` if Flex did not (see [INSTALLATION.md](INSTALLATION.md)).

**Optional:** configure `nowo_ui_kit` in the host. If omitted, Api Studio seeds `css_framework` / `icon_set` from `nowo_api_studio.ui.css_framework`. Host values under `nowo_ui_kit` are not overwritten.

No schema changes.

## To 1.0.13

From **1.0.12** — backward compatible Twig layout chain.

```bash
composer update nowo-tech/api-studio-bundle
php bin/console cache:clear
```

No configuration or schema changes.

**Twig:** pages now extend `@NowoApiStudioBundle/base.html.twig` (which extends `ui.layout_template` / `nowo_api_studio_layout_template` and stacks theme assets with `{{ parent() }}`). If you overrode page templates and still `{% extends nowo_api_studio_layout_template %}`, switch to `@NowoApiStudioBundle/base.html.twig` (or keep calling `{{ parent() }}` in `stylesheets` / `javascripts`). See [USAGE.md](USAGE.md) and [CONFIGURATION.md](CONFIGURATION.md).

## To 1.0.12

From **1.0.11** — maintainer Makefile only.

```bash
composer update nowo-tech/api-studio-bundle
```

No application changes. Makefiles probe Compose V2 with an absolute `docker` path, then fall back to `docker-compose`.

## To 1.0.11

From **1.0.10** — maintainer Makefile only.

```bash
composer update nowo-tech/api-studio-bundle
```

No application changes. Root/demo Makefiles detect Compose V2 first (`docker compose`), then fall back to `docker-compose`. The demo Makefile uses an absolute `docker` binary path so a local `docker/` config directory is not executed when `.` is on `PATH`.

## To 1.0.10

From **1.0.9** — CI/demo tooling only.

```bash
composer update nowo-tech/api-studio-bundle
```

No application changes. Demo Makefile prefers `docker compose` when the legacy `docker-compose` binary is missing.

## To 1.0.9

From **1.0.8** — backward compatible maintainer/CI fix only.

```bash
composer update nowo-tech/api-studio-bundle
```

No application changes. Root/demo Makefiles skip monorepo `update-deps` includes when those shared scripts are absent (standalone GitHub checkout).

## To 1.0.8

From **1.0.7** — backward compatible; observability and history hygiene.

```bash
composer update nowo-tech/api-studio-bundle
php bin/console cache:clear
```

No configuration or schema changes.

**History:** new executions persist redacted headers/bodies via `HistorySanitizer` (Authorization, API-key headers, common password/token patterns). Existing history rows are unchanged. See [SECURITY.md](SECURITY.md) and [USAGE.md](USAGE.md).

**Logging:** `RequestExecutor` logs start/finish/failure with method + host only (no bodies or Authorization). Wire a monolog channel if you want these messages in the app log.

**CI / tests:** PHPUnit and CI set `SYMFONY_DEPRECATIONS_HELPER=max[direct]=0` (REQ-SF-005). Maintainer smoke: `make demo-smoke`.

## To 1.0.7

From **1.0.6** — backward compatible bugfix release.

```bash
composer update nowo-tech/api-studio-bundle
php bin/console cache:clear
```

No configuration or schema changes.

**Twig / i18n:** remaining UI partials now use translation domain `NowoApiStudioBundle` (same as forms). If you overrode those partials and still pass `nowo_api_studio`, update them.

**Layout:** shell theme CSS/JS live inside the `stylesheets` / `javascripts` blocks so host layouts that call `{{ parent() }}` keep Api Studio assets. Child templates that override those blocks must keep `{{ parent() }}`.

## To 1.0.6

From **1.0.5** — backward compatible; new security defaults encrypt secret env vars at rest.

```bash
composer update nowo-tech/api-studio-bundle
php bin/console cache:clear
```

No database schema changes (ciphertext replaces plaintext in the existing `value` column on next save).

**Secrets:** `secrets.encrypt` defaults to `true`. Values marked `secret` are encrypted with sodium (`nowo_as_enc_v1:` prefix). Legacy plaintext rows still load and are re-encrypted on the next persist/update. Set `secrets.encryption_key` (or `NOWO_API_STUDIO_SECRETS_KEY`) if you rotate `kernel.secret` often.

**Allowlist:** `execution_url_allowlist_required` (default `false`) fails container compilation when the allowlist is empty. Set `true` in production with a non-empty `execution_url_allowlist`. See [SECURITY.md](SECURITY.md) and [CONFIGURATION.md](CONFIGURATION.md).

## To 1.0.5

From **1.0.4** — mostly backward compatible; check the notes below if you customized assets or form translations.

```bash
composer update nowo-tech/api-studio-bundle
php bin/console assets:install
php bin/console cache:clear
```

No database schema changes.

**Assets:** the named package `nowo_api_studio` now uses `base_path: /bundles/apistudio` (Symfony `assets:install` output). If you overrode `framework.assets.packages.nowo_api_studio.base_path` to `/bundles/nowoapistudio`, remove or update that override.

**Forms / i18n:** form types use translation domain **`NowoApiStudioBundle`** (not `nowo_api_studio`). Move any app overrides from `translations/nowo_api_studio.*.yaml` to `translations/NowoApiStudioBundle.*.yaml`.

**Security:** new key `security.allow_unauthenticated` (default `false`). Enabling the UI without SecurityBundle now fails container compilation unless this flag is `true` (dev/demo only). Prefer `security.access_roles` + host `access_control` on `ui.path` in production. See [CONFIGURATION.md](CONFIGURATION.md) and [SECURITY.md](SECURITY.md).

**Optional UI:** `ui.layout_template` and `ui.css_framework` (`custom` default). Pages extend Twig global `nowo_api_studio_layout_template`. See [USAGE.md](USAGE.md).

## To 1.0.4

From **1.0.3** — backward compatible for integrators.

```bash
composer update nowo-tech/api-studio-bundle
```

No configuration or schema changes required for applications using the bundle.

Optional docs: Twig overrides and i18n domain are documented in [USAGE.md](USAGE.md). Request-console timeout hierarchy and FrankenPHP demos: [DEMO-FRANKENPHP.md](DEMO-FRANKENPHP.md) and [CONFIGURATION.md](CONFIGURATION.md) (`ui.request_timeout_seconds`).

**Demo only:** default host port is **8023** (was mismatched as `8022` in `.env.example`). Copy or align `PORT` from `.env.example` if you still use an old local `.env`.

**Maintainer-only:** frontend assets use **pnpm** (`make assets` / `pnpm-lock.yaml`). Contributors should use `make assets` (Docker) instead of npm/`package-lock.json`.

## To 1.0.3

From **1.0.2** — backward compatible for integrators.

```bash
composer update nowo-tech/api-studio-bundle
```

No configuration or schema changes required.

Maintainer-only: the package repo now requires `nowo-tech/phpstan-frankenphp` as a **dev** dependency when developing this bundle; consumers installing the Symfony bundle do not pull it transitively.

## To 1.0.2

From **1.0.1** — backward compatible for integrators.

```bash
composer update nowo-tech/api-studio-bundle
```

No configuration or schema changes required for applications using the bundle.

**Demo only:** the Symfony 8 FrankenPHP demo accepts `FRANKENPHP_MODE=worker|classic` (default `worker`). Copy from `.env.example` if needed and recreate containers after changing the mode. See [demo/README.md](../demo/README.md) and [DEMO-FRANKENPHP.md](DEMO-FRANKENPHP.md).

## To 1.0.1

From **1.0.0** — backward compatible.

```bash
composer update nowo-tech/api-studio-bundle
php bin/console cache:clear
```

No configuration or schema changes required.

Composer constraints now accept **Symfony 7.0+** (`^7.0 || ^8.0`) in addition to Symfony 8. PHP remains `>=8.2 <8.6`.

On Symfony 8, ensure Doctrine Bundle can resolve to `^3` (PHP 8.4+) if your application previously locked `doctrine/doctrine-bundle` 2.x.

## To 1.0.0

First stable release. Fresh install:

```bash
composer require nowo-tech/api-studio-bundle
php bin/console nowo:api-studio:sync-schema
php bin/console assets:install
```

Configure access (preferred):

```yaml
# config/packages/nowo_api_studio.yaml
nowo_api_studio:
    security:
        access_roles: [ROLE_ADMIN]
```

`ui.required_roles` remains supported as a legacy fallback when `security.access_roles` is empty.

Review [CONFIGURATION.md](CONFIGURATION.md) for `execution_url_allowlist`, `table_prefix`, and UI options.

## Database schema

After upgrading the package, sync schema when migrations or entity mappings change:

```bash
php bin/console nowo:api-studio:sync-schema
```

Review `docs/CONFIGURATION.md` for new configuration keys.
