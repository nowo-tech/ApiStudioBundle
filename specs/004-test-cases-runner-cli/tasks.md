---
description: "Tasks for 004 test cases, collection runner and CLI (delivered in 1.27.0)"
---

# Tasks: Test cases, collection runner and CLI

## Phase 1: Setup

- [x] T001 `runner.*` configuration + parameters (own JSON Schema evaluator: no `opis/json-schema` suggest)
- [x] T002 Entities `ApiAssertion`, `ApiRun`, `ApiRunResult` + conditional mapping (NO PAD `started_by`)

## Phase 2: US1 Assertions (P1)

- [x] T003 Evaluators: status, header, JSONPath, XPath (XXE-safe), JSON Schema, response time
- [x] T004 Assertion editor on the endpoint page (FormKit collection), validation of expressions
- [x] T005 Console shows assertion results after Send (execute JSON gains `assertions`)
- [x] T006 [P] Unit tests per evaluator incl. XXE and masked excerpts

## Phase 3: US2 Runner (P1)

- [x] T007 `CollectionRunner`, `RunPlan`, `RunReport`; tree order from `FolderTree`
- [x] T008 Reporters JSON / JUnit / HTML / CLI
- [x] T009 (start, report, downloads; no progress / cancel / Messenger: runs are synchronous) `RunController` pages (start, progress, cancel, report, downloads); optional Messenger handler
- [x] T010 [P] Functional tests with mocked HTTP client (iterations, data file, bail, scripts not run)

## Phase 4: US3 CLI (P1)

- [x] T011 `RunCommand` (+ alias), exit codes, tenant options, allow-list guard
- [x] T012 [P] Command tests (exit codes, JUnit output)

## Phase 5: Polish

- [x] T013 Purge command + retention; events after commit
- [x] T014 Worker test (120 runs in one kernel); docs (USAGE CI example), UPGRADING DDL, CHANGELOG, translations,
  inventory
- [ ] T015 (not in 1.27.0: functional tests cover the pages) Playwright: run a folder from the UI and open the report
