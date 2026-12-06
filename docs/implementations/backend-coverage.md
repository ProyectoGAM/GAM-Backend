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

La ejecución deja HTML, `summary.txt`, `clover.xml`, `junit.xml` y `metadata.json` en `GAM-Backend/coverage/`. Para usar el resultado como evidencia, comprueba:

- Salida `0` y `measurement_complete: true` en el `metadata.json` de esa ejecución. La validación de alcance exige que Clover y `app/` coincidan, sin entradas faltantes ni inesperadas.
- `backend.state: "clean"` y el SHA completo de la revisión que se quiere documentar. Si el árbol estaba modificado, el SHA identifica su base, no los cambios locales.
- Los SHA-256 coinciden con `reports_sha256` para Clover, JUnit, el resumen de texto y el índice HTML. No uses un artefacto anterior al intento ni uno cuyo hash no coincida.

Si falta un archivo, consulta `missing_files` y `scope_diagnostic`. No se excluye ningún módulo ni se corrige manualmente el Clover. Los informes y sus metadatos se conservan fuera de Git.
