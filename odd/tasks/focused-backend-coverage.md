# Focused backend coverage
Branch: fix/tests (base main 1b6fced). Delivery: local work-unit commits only. Runner: Compose api / PHPUnit 12 against gam_testing.

## Specs
- S1: â€œInvestigar y corregir las tres pruebas fallidas.â€ â€œNo debilites aserciones, no elimines pruebas y no ocultes regresiones.â€
- S2: â€œAgregar las pruebas necesarias para cubrir todas las lÃ­neas ejecutables alcanzables de los 15 archivos indicados mÃ¡s adelante.â€ Groups in order: identity, vehicles, reports, suppliers, geography.
- S3: â€œNo ejecutes la cobertura global final.â€ â€œEvita sobrescribir los informes globales existentes con informes parciales.â€
- S4: â€œRealiza commits independientes, descriptivos y coherentes utilizando Conventional Commits.â€ â€œNO ejecutar git push bajo ninguna circunstancia.â€

## Tasks
- T1 S1/S3/S4 â€” read-only delegated map; inline correction; GREEN 73 tests / 560 assertions, including all 3 original failures; 43f91c7.
- T2 S2/S3/S4 â€” identity; public cookie, pairing, logout and PIN cases; ee199d2, 821cdbd.
- T3 S2/S3/S4 â€” vehicles; API tests for fleet filters, fuel replay and private receipts, maintenance and active usage; 1542b0f, 7322727.
- T4 S2/S3/S4 â€” reporting and inventory; real export files, failure/expiration paths and normalizer input cases; b85daee, ca23ee2.
- T5 S2/S3/S4 â€” suppliers and medicines; GREEN in 47-test partial run; cd43c96.
- T6 S2/S3/S4 â€” geography; GREEN in 47-test partial run; 026df36.

## Log
- L1: User request â€œGAM â€” CorrecciÃ³n de pruebas fallidas y mejora focalizada de coberturaâ€; scoped inputs and exact reported failures are in the initiating message and junit.xml. Baseline/clover reports preserved.
- L2: Created fix/tests from main; pre-existing Dockerfile, phpunit.xml, .gitignore, scripts and coverage.zip preserved unstaged.

- L3: Docker publishes the frontend on 4400, while the three tests sent localhost:4200. A diagnostic override reproduced green without changing source. Tests now define their own trusted origin; personal login and revocation replay the actual response cookie with the in-memory guard cleared.
- L4: The original Clover file includes both per-file metrics and individual stmt nodes. The focused union credits only newly executed baseline statement lines, so it is a conservative projection, not a new global measurement.
- L5: Focused verification passed: auth regressions 73 (560 assertions); ABC 67 (360), DE 47 (319), supplements 6 (49), 4 (73), 27 (32) and 4 (34). Counts are executions, not deduplicated. All used gam_testing.
- L6: Clover union, successful runs only: 556 newly observed stmt lines across the 15 targets; 9 remain. Projection 92.55% at unchanged global denominator, not an observed global result. Global reports were not regenerated.
- L7: Remaining guards and races (not claimed impossible in general):
  - VehicleController:251 requires storage to succeed and the uploaded temporary file to become unreadable during hashing. The ordinary write failure and rollback cleanup are covered.
  - RecordVehicleFuelAction:63 is behind the HTTP request's required usage validation for limited fuel operators.
  - AuthController:135 is a web guard user without a GAM auth session; normal login creates both. AuthController:190 requires credential/role/account state to diverge between credential verification and its locked recheck.
  - GenerateReportExport:140,142,180 protect concurrent state transitions after writing or between two locked reads. Expiration, idempotent replay and conflict cleanup are verified without forced interleavings.
  - InventoryMovementsReportSource:250 skips a grouped sort the normalizer rejects, requiring an inconsistent DTO. ReportQueryNormalizer:184 is the default for a filter type not emitted by the current registered definitions.
- L8: Runtime GET /status succeeded; PostgreSQL gam remains available with 76 migrations. Coverage setup and pre-existing archive remain unstaged.
