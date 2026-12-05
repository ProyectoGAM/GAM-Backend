# Backend coverage — phase 2
Branch: `fix/tests`, phase-1 head `4143505`. Local commits only; no publishing.
Runner: Compose `api`, PostgreSQL `gam_testing`, preflight, PHPUnit 12.5; isolated targeted Clover.

## Specs
- S1: “Conseguir una cobertura de líneas proyectada de al menos el 90 % en cada archivo PHP ejecutable del directorio `app/`.” Global secondary 95%; aspirational 97%.
- S2: “Combina las coberturas parciales utilizando las líneas individuales ejecutadas, no promediando los porcentajes de los archivos.” Produce a local per-file inventory with exact pending lines.
- S3: “NO ejecutes la cobertura global completa con Xdebug.” Preserve global reports, existing changes, dependencies, and production configuration.
- S4: “Realiza commits locales independientes y coherentes por módulo funcional.” Only `fix/tests`, no push.

## Tasks
- T1 S2/S3 — inline: reconcile original Clover and successful phase-1 partials.
- T2 S1/S3/S4 — security and access: scoped mapping; pending inventory.
- T3 S1/S3/S4 — farm operations: pending.
- T4 S1/S3/S4 — commercial/logistics: pending.
- T5 S1/S3/S4 — reporting and asynchronous processing: pending.
- T6 S1/S3/S4 — catalogs and remaining shared code: pending.

## Log
- L1: “GAM — Fase 2: Cobertura integral del backend Laravel”. The initiating request defines the full priority order and acceptance conditions.
- L2: Existing local Xdebug/PHPUnit changes, `coverage.zip`, and scripts remain outside task commits. The original Clover is retained and `app/` matches its baseline revision. Phase-1 evidence is in `focused-backend-coverage.md`.
- L3: Original Clover: 842 files, 15,605/17,461 covered. All 73 current PHP paths missing from Clover are under Inventory. Until individually measured, they are unmeasured, not treated as zero. Original reports and phase-1 successful partials are unchanged.
- L4: Overlap is deduplicated by relative path and statement line. For a scoped 100% file with the same denominator, its exact file metric also resolves orphaned statement counts; other metric mismatches stay explicit in CSV. New measured files outside the original scope have a separately identified denominator.
- L5: The generated inventory lives at coverage/backend-coverage-phase-2.csv (ignored). Test tranches are parallel edits with exclusively serial database verification. Never ingest Clover produced by failing test runs.
