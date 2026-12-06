<?php

declare(strict_types=1);

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use PHPUnit\Runner\Version;
use PHPUnit\TextUI\Configuration\PhpHandler;
use PHPUnit\TextUI\XmlConfiguration\Loader;

require __DIR__.'/../vendor/autoload.php';

/** @return list<string> */
function phpFiles(string $directory): array
{
    $entries = scandir($directory);
    if ($entries === false) {
        throw new RuntimeException("No se pudo inventariar $directory.");
    }

    $files = [];
    foreach ($entries as $entry) {
        if ($entry === '.' || $entry === '..') {
            continue;
        }

        $path = "$directory/$entry";
        if (is_dir($path) && ! is_link($path)) {
            array_push($files, ...phpFiles($path));
        } elseif (str_ends_with($entry, '.php') && is_file($path)) {
            $files[] = $path;
        }
    }

    return $files;
}

/** @param list<string> $files */
function coverageConfiguration(string $root, string $target, array $files): void
{
    $xml = new DOMDocument;
    if (! $xml->load("$root/phpunit.xml", LIBXML_NONET)) {
        throw new RuntimeException('No se pudo leer phpunit.xml.');
    }

    $xpath = new DOMXPath($xml);
    $include = $xml->createElement('include');
    // ponytail: scandir evita la omision del iterador recursivo en el montaje de Windows.
    $xpath->query('/phpunit/source/include')->item(0)->replaceWith($include);
    foreach ($xpath->query('/phpunit/source/exclude') as $exclude) {
        $exclude->remove();
    }
    foreach ($files as $file) {
        $node = $xml->createElement('file');
        $node->appendChild($xml->createTextNode($file));
        $include->appendChild($node);
    }

    // PHPUnit resuelve estas rutas relativas al XML, que se guarda fuera del repositorio.
    foreach ($xpath->query('/phpunit/@bootstrap | /phpunit/@xsi:noNamespaceSchemaLocation | /phpunit/testsuites/testsuite/*') as $path) {
        $value = trim($path->nodeValue);
        if ($value !== '' && ! str_starts_with($value, '/')) {
            $path->nodeValue = "$root/$value";
        }
    }

    if ($xml->save($target) === false) {
        throw new RuntimeException('No se pudo guardar la configuracion de cobertura.');
    }
}

function gitOutput(string $root, string ...$arguments): string
{
    $process = proc_open(
        ['git', '-c', "safe.directory=$root", '-c', 'core.fsmonitor=false', ...$arguments],
        [0 => STDIN, 1 => ['pipe', 'w'], 2 => STDERR],
        $pipes,
        $root,
    );
    if (! is_resource($process)) {
        throw new RuntimeException('No se pudo iniciar Git para registrar la revision.');
    }

    $output = stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    if (proc_close($process) !== 0 || $output === false) {
        throw new RuntimeException('No se pudo leer la revision del backend. Reconstruya la imagen de desarrollo de api.');
    }

    return rtrim($output, "\r\n");
}

/** @return array{sha: string, branch: string, state: string, status: string} */
function backendRevision(string $root): array
{
    if (gitOutput($root, 'rev-parse', '--show-toplevel') !== $root) {
        throw new RuntimeException('El codigo montado no es la raiz Git del backend.');
    }

    $status = gitOutput($root, 'status', '--porcelain=v1', '--untracked-files=all');

    return [
        'sha' => gitOutput($root, 'rev-parse', '--verify', 'HEAD'),
        'branch' => gitOutput($root, 'rev-parse', '--abbrev-ref', 'HEAD'),
        'state' => $status === '' ? 'clean' : 'modified',
        'status' => $status,
    ];
}

function reportXml(string $path): SimpleXMLElement|false
{
    return is_file($path) ? simplexml_load_file($path, options: LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING) : false;
}

/**
 * @param  list<string>  $files
 * @return array{reported: int, missing: list<string>, unexpected: list<string>, complete: bool, diagnostic: ?string}
 */
function cloverScope(SimpleXMLElement|false $clover, array $files): array
{
    $reported = array_unique(array_map(
        static fn (SimpleXMLElement $file): string => (string) $file['name'],
        $clover ? $clover->xpath('/coverage/project//file') : [],
    ));
    $missing = array_values(array_diff($files, $reported));
    $unexpected = array_values(array_diff($reported, $files));
    $diagnostic = match (true) {
        $reported === [] => 'No se genero un Clover valido con archivos para esta ejecucion.',
        $missing !== [] || $unexpected !== [] => 'Clover no coincide con app/. Revise cambios en el montaje o en los archivos durante la ejecucion y el filtro/procesamiento de PHPUnit.',
        default => null,
    };

    return ['reported' => count($reported), 'missing' => $missing, 'unexpected' => $unexpected, 'complete' => $diagnostic === null, 'diagnostic' => $diagnostic];
}

/** @return array{tests: int, assertions: int, failures: int, errors: int, skipped: int}|null */
function junitCounts(SimpleXMLElement|false $junit): ?array
{
    $suite = $junit ? ($junit->xpath('/testsuites/testsuite')[0] ?? null) : null;
    $counts = [];
    foreach (['tests', 'assertions', 'failures', 'errors', 'skipped'] as $name) {
        if ($suite === null || ! ctype_digit((string) $suite[$name])) {
            return null;
        }
        $counts[$name] = (int) $suite[$name];
    }

    return $counts;
}

try {
    if (! extension_loaded('xdebug')) {
        throw new RuntimeException('Xdebug no esta instalado en la imagen de desarrollo del servicio api.');
    }

    $arguments = array_slice($argv, 1);
    $preflight = $arguments === ['--preflight'];
    if (! $preflight) {
        for ($index = 0; $index < count($arguments); $index += 2) {
            $value = $arguments[$index + 1] ?? '';
            if (! match ($arguments[$index]) {
                '--testsuite' => in_array($value, ['Unit', 'Feature'], true),
                '--filter' => $value !== '' && ! str_starts_with($value, '-'),
                default => false,
            }) {
                throw new RuntimeException('Solo se admiten las opciones --testsuite y --filter.');
            }
        }
    }

    $developmentDatabase = getenv('DB_DATABASE');
    if (! $developmentDatabase || str_ends_with(strtolower($developmentDatabase), '_testing')) {
        throw new RuntimeException('DB_DATABASE debe identificar la base normal del stack local.');
    }
    $expectedDatabase = 'gam_testing';
    $scratch = '/tmp/gam-coverage';

    foreach (['app/private', 'app/public', 'framework/cache/data', 'framework/sessions', 'framework/testing', 'framework/views', 'logs'] as $directory) {
        $path = "$scratch/$directory";
        if (! is_dir($path) && ! mkdir($path, 0700, true)) {
            throw new RuntimeException('No se pudo preparar el almacenamiento aislado.');
        }
    }

    $environment = [
        'APP_ENV' => 'testing',
        'DB_DATABASE' => $expectedDatabase,
        'REDIS_HOST' => '127.0.0.1',
        'REDIS_URL' => '',
        'REVERB_APP_KEY' => '',
        'IDENTITY_PIN_PEPPER' => 'test-only-temporary-value',
        'LARAVEL_STORAGE_PATH' => $scratch,
        'APP_CONFIG_CACHE' => "$scratch/config.php",
        'APP_PACKAGES_CACHE' => "$scratch/packages.php",
        'APP_SERVICES_CACHE' => "$scratch/services.php",
        'APP_ROUTES_CACHE' => "$scratch/routes.php",
        'APP_EVENTS_CACHE' => "$scratch/events.php",
    ];
    foreach ($environment as $key => $value) {
        putenv("$key=$value");
        $_ENV[$key] = $_SERVER[$key] = $value;
    }

    $configuration = (new Loader)->load(__DIR__.'/../phpunit.xml');
    if ($configuration->hasValidationErrors()) {
        throw new RuntimeException('phpunit.xml no es valido.');
    }
    (new PhpHandler)->handle($configuration->php());
    require $configuration->phpunit()->bootstrap();
    $app = require __DIR__.'/../bootstrap/app.php';
    $app->make(Kernel::class)->bootstrap();

    $pgsql = config('database.connections.pgsql');
    if (! $app->environment('testing') || config('database.default') !== 'pgsql'
        || ($pgsql['host'] ?? null) !== 'postgres' || (string) ($pgsql['port'] ?? '') !== '5432'
        || ! empty($pgsql['url']) || ($pgsql['database'] ?? null) !== $expectedDatabase
        || storage_path() !== $scratch || config('database.redis.default.host') !== '127.0.0.1'
        || config('cache.default') !== 'array' || config('session.driver') !== 'array'
        || config('queue.default') !== 'sync' || config('mail.default') !== 'array'
        || config('broadcasting.default') !== 'null') {
        throw new RuntimeException('El entorno efectivo no esta aislado para testing. PHPUnit no se ejecutara.');
    }
    if (DB::selectOne('select current_database() as name')->name !== $expectedDatabase) {
        throw new RuntimeException('El servidor PostgreSQL no devolvio la base exclusiva de testing.');
    }
    if (! is_writable('coverage')) {
        throw new RuntimeException('El directorio de informes no es escribible.');
    }
    echo "PostgreSQL de testing verificado: $expectedDatabase\n";

    if ($preflight) {
        exit(0);
    }

    $root = dirname(__DIR__);
    putenv('GIT_OPTIONAL_LOCKS=0');
    // El montaje de Compose oculta archivos versionados bajo storage/ y otros volúmenes.
    $sourceRoot = '/coverage-source';
    $revision = backendRevision($sourceRoot);
    $files = phpFiles("$root/app");
    if ($files === []) {
        throw new RuntimeException('No se encontraron archivos PHP en app/.');
    }

    // HTML y la caché de PHPUnit no caben de forma fiable en el tmpfs de /tmp.
    $runDirectory = '/coverage-work';
    if (! is_writable($runDirectory)) {
        throw new RuntimeException('No se pudo escribir en el directorio temporal de informes. Use scripts/coverage.ps1.');
    }
    coverageConfiguration($root, "$runDirectory/phpunit.xml", $files);

    $startedAt = gmdate(DATE_ATOM);
    putenv('XDEBUG_MODE=coverage');
    $runner = proc_open([
        PHP_BINARY, '-d', 'memory_limit=1G', 'vendor/bin/phpunit',
        '--configuration', "$runDirectory/phpunit.xml", '--do-not-cache-result', '--cache-directory', "$runDirectory/cache",
        '--coverage-html', "$runDirectory/html",
        '--coverage-clover', "$runDirectory/clover.xml",
        "--coverage-text=$runDirectory/summary.txt", '--only-summary-for-coverage-text',
        '--log-junit', "$runDirectory/junit.xml",
        ...$arguments,
    ], [STDIN, STDOUT, STDERR], $pipes);
    $exitCode = is_resource($runner) ? proc_close($runner) : null;

    $currentFiles = phpFiles("$root/app");
    $clover = reportXml("$runDirectory/clover.xml");
    $scope = cloverScope($clover, $currentFiles);
    $relative = static fn (string $path): string => str_starts_with($path, "$root/") ? substr($path, strlen($root) + 1) : $path;

    $junit = reportXml("$runDirectory/junit.xml");
    $counts = junitCounts($junit);
    $phpunitPassed = $exitCode === 0 && $counts !== null && $counts['tests'] > 0
        && $counts['failures'] === 0 && $counts['errors'] === 0;
    $inventoryMatches = $files === $currentFiles;
    $finalRevision = backendRevision($sourceRoot);
    $revisionMatches = $finalRevision === $revision;
    $hashes = [];
    foreach ([
        'clover.xml' => (bool) $clover,
        'junit.xml' => $counts !== null,
        'summary.txt' => is_file("$runDirectory/summary.txt") && filesize("$runDirectory/summary.txt") > 0,
        'html/index.html' => is_file("$runDirectory/html/index.html"),
    ] as $report => $ready) {
        $hashes[$report] = null;
        if (! $ready) {
            fwrite(STDERR, "Esta ejecucion no produjo un informe valido: $report.\n");

            continue;
        }

        if ($report === 'html/index.html') {
            $copy = proc_open(['cp', '-R', "$runDirectory/html", 'coverage'], [STDIN, STDOUT, STDERR], $pipes);
            $published = is_resource($copy) && proc_close($copy) === 0;
        } else {
            $published = copy("$runDirectory/$report", "coverage/$report");
        }
        if ($published) {
            $hashes[$report] = hash_file('sha256', "$runDirectory/$report");
        } else {
            fwrite(STDERR, "No se pudo guardar coverage/$report.\n");
        }
    }
    $reportsComplete = ! in_array(null, $hashes, true) && ! in_array(false, $hashes, true);

    $metadata = [
        'started_at' => $startedAt,
        'finished_at' => gmdate(DATE_ATOM),
        'backend' => $revision + [
            'revision_matches_at_end' => $revisionMatches,
            'status_at_end' => $finalRevision['status'],
        ],
        'runtime' => [
            'php' => PHP_VERSION,
            'phpunit' => Version::id(),
            'xdebug' => phpversion('xdebug'),
            'xdebug_mode' => 'coverage',
            'environment' => 'Docker Compose / api / testing',
            'database' => $expectedDatabase,
        ],
        'scope' => $arguments === [] ? 'full' : 'focused',
        'app_php_files' => count($currentFiles),
        'clover_php_files' => $scope['reported'],
        'missing_files' => array_map($relative, $scope['missing']),
        'unexpected_files' => array_map($relative, $scope['unexpected']),
        'inventory_matches_at_end' => $inventoryMatches,
        'scope_complete' => $scope['complete'],
        'scope_diagnostic' => $scope['diagnostic'],
        'reports_sha256' => $hashes,
        'phpunit_result' => ['exit_code' => $exitCode, 'passed' => $phpunitPassed, 'counts' => $counts],
        'measurement_complete' => $arguments === [] && $scope['complete'] && $phpunitPassed
            && $reportsComplete && $inventoryMatches && $revisionMatches && $revision['state'] === 'clean',
    ];
    if (file_put_contents('coverage/metadata.json', json_encode($metadata, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR).PHP_EOL) === false) {
        throw new RuntimeException('No se pudo guardar coverage/metadata.json.');
    }

    if ($scope['diagnostic'] !== null) {
        fwrite(STDERR, $scope['diagnostic'].PHP_EOL);
        foreach (['Ausente' => $scope['missing'], 'Inesperado' => $scope['unexpected']] as $label => $paths) {
            foreach ($paths as $path) {
                fwrite(STDERR, "$label: ".$relative($path).PHP_EOL);
            }
        }
    }
    if (! $inventoryMatches || ! $revisionMatches) {
        fwrite(STDERR, "El estado Git o el inventario cambio durante la ejecucion.\n");
    } elseif ($revision['state'] !== 'clean') {
        fwrite(STDERR, "El arbol Git estaba modificado; el SHA no identifica todo el codigo medido.\n");
    }
    if ($exitCode === 0 && ! $phpunitPassed) {
        fwrite(STDERR, "PHPUnit no registro un resultado valido con pruebas en JUnit.\n");
    }

    echo 'Archivos de app/ en Clover: '.(count($currentFiles) - count($scope['missing'])).'/'.count($currentFiles).PHP_EOL;
    exit($exitCode > 0 ? $exitCode : (int) (! $scope['complete'] || ! $phpunitPassed || ! $reportsComplete || ! $inventoryMatches || ! $revisionMatches));
} catch (Throwable $error) {
    fwrite(STDERR, $error->getMessage().PHP_EOL);
    exit(1);
}
