# Focused backend coverage
Branch: fix/tests (base main 1b6fced). Delivery: local work-unit commits only. Runner: Compose api / PHPUnit 12 against gam_testing.

## Specs
- S1: “Investigar y corregir las tres pruebas fallidas.” “No debilites aserciones, no elimines pruebas y no ocultes regresiones.”
- S2: “Agregar las pruebas necesarias para cubrir todas las líneas ejecutables alcanzables de los 15 archivos indicados más adelante.” Groups in order: identity, vehicles, reports, suppliers, geography.
- S3: “No ejecutes la cobertura global final.” “Evita sobrescribir los informes globales existentes con informes parciales.”
- S4: “Realiza commits independientes, descriptivos y coherentes utilizando Conventional Commits.” “NO ejecutar git push bajo ninguna circunstancia.”

## Tasks
- T1 S1/S3/S4 — read-only delegated map; inline correction; GREEN 73 tests / 560 assertions, including all 3 original failures.
- T2 S2/S3/S4 — identity; pending T1.
- T3 S2/S3/S4 — vehicles; pending T2.
- T4 S2/S3/S4 — reporting and inventory; pending T3.
- T5 S2/S3/S4 — suppliers and medicines; pending T4.
- T6 S2/S3/S4 — geography; pending T5.

## Log
- L1: User request “GAM — Corrección de pruebas fallidas y mejora focalizada de cobertura”; scoped inputs and exact reported failures are in the initiating message and junit.xml. Baseline/clover reports preserved.
- L2: Created fix/tests from main; pre-existing Dockerfile, phpunit.xml, .gitignore, scripts and coverage.zip preserved unstaged.

- L3: Docker publishes the frontend on 4400, while the three tests sent localhost:4200. A diagnostic override reproduced green without changing source. Tests now define their own trusted origin; personal login and revocation replay the actual response cookie with the in-memory guard cleared.
