# Backend coverage — phase 2
Branch: `fix/tests`, phase-1 head `4143505`. Local commits only; no publishing.
Runner: Compose `api`, PostgreSQL `gam_testing`, preflight, PHPUnit 12.5; isolated targeted Clover.

## Specs
- S1: “Conseguir una cobertura de líneas proyectada de al menos el 90 % en cada archivo PHP ejecutable del directorio `app/`.” Global secondary 95%; aspirational 97%.
- S2: “Combina las coberturas parciales utilizando las líneas individuales ejecutadas, no promediando los porcentajes de los archivos.” Produce a local per-file inventory with exact pending lines.
- S3: “NO ejecutes la cobertura global completa con Xdebug.” Preserve global reports, existing changes, dependencies, and production configuration.
- S4: “Realiza commits locales independientes y coherentes por módulo funcional.” Only `fix/tests`, no push.

## Tasks
- T1 S2/S3 — inline: complete; reconcile original, phase-1 and phase-2 Clover, including the 73 initially absent Inventory files.
- T2 S1/S3/S4 — delegated and inline: access methods, unit isolation, devices, session rotation verified; residual below target.
- T3 S1/S3/S4 — delegated and inline: farm, lot, inventory and plan endpoint passes; weighing date-range bug fixed; residual below target.
- T4 S1/S3/S4 — delegated and inline: supplier, delivery, customer and vehicle tranches verified; residual below target.
- T5 S1/S3/S4 — inline: reports, exports, schedules, notifications and audit tranches verified; residual below target.
- T6 S1/S3/S4 — inline: geography verified; shared and catalog gaps inventoried, not closed.
## Log
- L1: “GAM — Fase 2: Cobertura integral del backend Laravel”. The initiating request defines the full priority order and acceptance conditions.
- L2: Existing local Xdebug/PHPUnit changes, `coverage.zip`, and scripts remain outside task commits. The original Clover is retained and `app/` matches its baseline revision. Phase-1 evidence is in `focused-backend-coverage.md`.
- L3: Original Clover: 842 files, 15,605/17,461 covered. All 73 current PHP paths missing from Clover are under Inventory. Until individually measured, they are unmeasured, not treated as zero. Original reports and phase-1 successful partials are unchanged.
- L4: Overlap is deduplicated by relative path and statement line. For a scoped 100% file with the same denominator, its exact file metric also resolves orphaned statement counts; other metric mismatches stay explicit in CSV. New measured files outside the original scope have a separately identified denominator.
- L5: The generated inventory lives at coverage/backend-coverage-phase-2.csv (ignored). Test tranches are parallel edits with exclusively serial database verification. Never ingest Clover produced by failing test runs.
- L6: Passed report/geography 33 tests / 188 assertions; security 44 / 308; inventory 81 / 547; commerce 20 / 169. Initial farm coverage report excluded from merge because one weighing test fixture failed; replaced duplicated factory relationship and queued a focused recheck with operations.
- L7: Verified commits: 37f20f5 inventory tooling, 602ec4d identity, 87ce666 geography, 5297992 inventory, 7a325be suppliers, f5bcf7f deliveries/accounts. The report/geography run also verifies the listing tests; a newly added queue recovery case waits for operations verification.
- L8: Remaining identity gaps include legacy RegisterRequest, LoginResponder, AuthResponseResource (no inbound runtime path), and AuthSessionService::payload (no active caller). The web credential rotation case covers a real remaining cookie flow and is queued. A retired medicine stock command always throws before constructing MedicineStockMovementResource, so that resource is not forced into execution.
- L9: Next: accept only green farm/operations Clover, explicitly measure 73 absent Inventory Actions/Requests with targeted coverage, then regenerate the inventory and summarize unresolved files. No global run.

- L10: Passed operations 26/225, farm-final 46/394, inventory-discovery 211/1761, supplement 9/62, stock-health 25/232, ledger 9/75. Ratios here are tests/assertions. Rejected the two red farm attempts and incomplete setup attempts from consolidation.
- L11: Verified a real weighing defect: PostgreSQL session timezone caused Laravel's offset-free bound timestamps to be interpreted on the wrong day. The fixed list and evolution queries bind ISO 8601 values with explicit offsets. The regression failed before the fix and passed with the full related class. Both edited app paths were remeasured; no old line hits reused on them.
- L12: Covered functionally meaningful cases in 23 test files: 38 new methods (42 cases, six dataset entries across two methods), one extended existing method. Full suite and global Xdebug not run; discovered suite size is not a new test-run metric.
- L13: Technical exceptions verified by tracing references: RegisterRequest and LoginResponder have no active callers; AuthResponseResource is reachable only from that responder; AuthSessionService::payload has no active caller. SaveLotsCatalog, GetActiveProductQuery and GetStockAvailabilityQuery have no identified runtime callers. MedicineStockMovementResource is behind an action that always throws a retirement conflict; the existing test checks the rejection. Retain these files and re-evaluate if their routes or callers change.
- L14: Uncovered files not explicitly justified above are not classified unreachable. Start the next tranche with live Inventory write endpoints and ManagementPlans, then Vehicles, Lots and shared handlers. Use the CSV's needed_for_90 and pending_lines columns. The unlocated_pending column counts unresolved Clover method/statement discrepancies; it is not a fabricated source location. Historical and phase-specific denominators must stay separate.
- L15: Local commit history for the iteration: git log --reverse --oneline 4143505..HEAD. The local CSV and all reports remain excluded from commits.
- L16: Feed minimum/ingredient follow-up: 45/357. Focused coverage passed in PostgreSQL gam_testing; final PHP inventory covers all 915 discovered app files and distinguishes 31 non-executable files.
- L17: Original global measurement 15,605/17,461 (89.37%). Phase 1 originally projected 92.55%; reconciled 560 added statements (92.58%). Phase 2 adds 456 verified statements within the original denominator, for 16,621/17,461 (95.19% projected). The 73 files missing from the original baseline contribute 1,970/2,103 independently measured statements. Combined projection: 18,591/19,564 (95.03%). No global run validates that estimate. Individual result: 582 complete, 183 adequate, 65 improvable, 27 low, 2 very low, 25 zero, 31 non-applicable. 119 files remain below 90%. Four files have unlocated statement counts; one mismatched partial is excluded.
- L18: The three original failures passed without Xdebug (3 cases / 21 assertions). Across accepted runs: 552 executions / 4,339 assertions, with overlaps. PHPUnit listed 1,163 cases without running the suite. No full-suite pass is claimed.
- L19: The module table compares original Clover (narrower Inventory denominator) with combined coverage.

| Module | Original | Combined | Pending lines | Files below 90% |
| --- | ---: | ---: | ---: | ---: |
| AuditAndTraceability | 93.90% | 95.02% | 40 | 0 |
| CustomersAndAccounts | 93.73% | 95.02% | 27 | 3 |
| Deliveries | 95.64% | 96.18% | 57 | 3 |
| FarmStructure | 95.70% | 96.35% | 39 | 3 |
| Geography | 57.81% | 98.83% | 3 | 2 |
| IdentityAndAccess | 80.78% | 96.04% | 53 | 5 |
| Inventory | 91.06% | 94.57% | 235 | 24 |
| Lots | 93.31% | 94.75% | 168 | 14 |
| ManagementPlans | 94.36% | 94.97% | 98 | 19 |
| Notifications | 98.96% | 99.48% | 3 | 0 |
| ReferenceData | 99.52% | 99.52% | 1 | 0 |
| ReportingAndAnalytics | 82.93% | 94.85% | 64 | 13 |
| Shared | 83.68% | 87.81% | 59 | 12 |
| SuppliersAndCatalogs | 82.54% | 93.77% | 71 | 7 |
| Vehicles | 70.34% | 94.11% | 55 | 14 |

Rebuild the local CSV from the accepted reports (PowerShell, GAM root):

```powershell
$dirs='abc','abc-final','de','last','residual','guards','combined'
$p=@($dirs|ForEach-Object{Join-Path $env:TEMP "gam-focus-$_/clover.xml"})
$ok='reportgeo','security','inventory','commerce','operations','farm-final','inventory-discovery','supplement','stock-health','ledger','feed'
$p+=@($ok | ForEach-Object {Join-Path $env:TEMP "gam-focus-phase2-$_/clover.xml"})
python GAM-Backend/odd/tasks/coverage-inventory.py GAM-Backend GAM-Backend/coverage/clover.xml GAM-Backend/coverage/backend-coverage-phase-2.csv @p --changed app/Queries/Lots/GetWeighingEvolutionQuery.php --changed app/Queries/Lots/ListWeighingsQuery.php --before GAM-Backend/coverage/backend-coverage-phase-2-before.csv
```
