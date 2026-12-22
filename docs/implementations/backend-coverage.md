# Medición reproducible de cobertura del backend

Desde la raíz de GAM, con el stack local levantado y `gam_testing` creada:

```powershell
docker compose -f .\compose.dev.yaml build api
if ($LASTEXITCODE -ne 0) { throw 'No se pudo construir api.' }
.\GAM-Backend\scripts\coverage.ps1 -OpenReport
```

Solo hay que reconstruir la imagen de desarrollo cuando cambia su configuración. Xdebug queda apagado salvo en el proceso de PHPUnit. El script no crea bases ni ejecuta PHPUnit si la conexión efectiva no apunta a `gam_testing`. Ejecuta una sola medición a la vez: comparte la base de pruebas y el directorio de salida. `-Suite` y `-Filter` sirven para diagnósticos focalizados, no para una medición global.

## Qué valida el informe

El histórico de Clover registraba **842 de 915** archivos. En Docker Desktop con el backend montado desde Windows, el recorrido de directorios del filtro de PHPUnit reproduce exactamente esos 842 caminos. El recorrido mediante `scandir()` ve los 915, incluidos los 73 omitidos (36 Actions y 37 Form Requests de Inventory). El script genera la lista explícita para PHPUnit y mantiene `includeUncoveredFiles="true"`.

La ejecución deja HTML, `summary.txt`, `clover.xml`, `junit.xml` y `metadata.json` en `GAM-Backend/coverage/`. El wrapper monta el checkout sin superponer los volúmenes de Laravel (solo lectura para Git) y usa un directorio temporal del host para la caché y los informes: el `/tmp` del servicio solo tiene 64 MiB. No ejecuta la medición desde la vista de Git que oculta los archivos versionados de `storage/`. Para usar el resultado como evidencia, comprueba:

- Salida `0` y `measurement_complete: true` en el `metadata.json` de esa ejecución. La validación de alcance exige que Clover y `app/` coincidan, sin entradas faltantes ni inesperadas.
- `backend.state: "clean"` y el SHA completo de la revisión que se quiere documentar. `backend.status` conserva la salida de Git; si hay cambios, el SHA identifica su base, no los cambios locales.
- Los SHA-256 coinciden con `reports_sha256` para Clover, JUnit, el resumen de texto no vacío y el índice HTML. No uses un artefacto anterior al intento ni uno cuyo hash no coincida. Un resumen derivado después puede documentar las métricas de Clover/JUnit; no cambia los metadatos históricos ni certifica el estado del código utilizado.

Si falta un archivo, consulta `missing_files` y `scope_diagnostic`. No se excluye ningún módulo ni se corrige manualmente el Clover. Los informes y sus metadatos se conservan fuera de Git.
