<?php

/**
 * @file report-sql.php
 *
 * @brief Read-only: the full SQL one report builds, with its bindings written in.
 *
 * @details The data source for /report-sql. It boots Laravel, points the `tenant`
 * connection at one tenant and runs the report through the real pipeline: the
 * definition from ReportRegistry, the request body through ReportRequestParser
 * (saved layout and defaults included, exactly as a root caller with no saved
 * layout would get them), then ReportSqlCompiler::compileSingleStatement(). The
 * `?` placeholders are replaced with quoted literals so the file can be run as
 * it stands in the mysql client.
 *
 * It also prints the catalogue of filterable columns, so the caller can choose
 * the filters to put in the next body.
 *
 * It writes no database row. The only statements it runs are the schema probes
 * the registry always runs, the profile-field read and one COUNT, and the
 * COUNT is skipped with --no-count.
 *
 * Usage (from inside a layup-reports checkout, or with --root):
 *
 *   "C:/wamp64/bin/php/php8.4.15/php.exe" <skill dir>/scripts/report-sql.php
 *       <report-key> [--tenant=playground] [--body=<file.json>] [--out=<file.sql>]
 *       [--all-rows] [--no-count] [--default-columns] [--root=<path to layup-reports>]
 *
 * --body        a JSON request body (the same shape POST /{tenant}/v1/report/<key>/data takes):
 *               {"filters": [{"column": "...", "operator": "...", "value": ...}],
 *                "columns": [...], "sort_order": [{"column": "...", "direction": "asc"}],
 *                "date_range": {"preset": "last_30_days"}}
 *               Omit it for the report's default SQL.
 * --out         where to write the SQL; default: print it to stdout.
 * --all-rows    drop the trailing LIMIT / OFFSET, so the SQL returns every matching row.
 *               Default keeps the first page (page_size, normally 50), as the screen does.
 * --no-count    skip the COUNT of matching rows.
 * --default-columns  select the screen's default columns instead of every selectable
 *               column. By default the SQL selects every column the report offers, unless
 *               the body names its own columns.
 */

use App\Providers\AppServiceProvider;
use App\Services\Reports\ReportRegistry;
use App\Services\Reports\ReportRequestParser;
use App\Services\Reports\ReportRunner;
use App\Services\Reports\ReportSqlCompiler;
use App\Services\Tenancy\TenantConnection;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;

$isProjectRoot = fn (string $dir): bool => is_file($dir.'/artisan')
    && is_file($dir.'/app/Reports/ReportDefinitionInterface.php');

$root = null;

foreach (array_slice($argv, 1) as $argument) {
    if (str_starts_with($argument, '--root=')) {
        $root = rtrim(substr($argument, 7), '/\\');

        if (! $isProjectRoot($root)) {
            fwrite(STDERR, "--root=$root is not a layup-reports checkout (no artisan or app/Reports).\n");
            exit(2);
        }
    }
}

foreach ($root === null ? [getcwd(), __DIR__] : [] as $start) {
    for ($dir = $start; is_string($dir) && $dir !== dirname($dir); $dir = dirname($dir)) {
        if ($isProjectRoot($dir)) {
            $root = $dir;

            break 2;
        }
    }
}

if ($root === null) {
    fwrite(STDERR, "Run this from inside a layup-reports checkout, or pass --root=<path to layup-reports>.\n");
    exit(2);
}

require $root.'/vendor/autoload.php';

$app = require $root.'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

// ---------------------------------------------------------------- arguments

$reportKey = null;
$tenant = 'playground';
$bodyPath = null;
$outPath = null;
$allRows = false;
$withCount = true;
$defaultColumns = false;

foreach (array_slice($argv, 1) as $argument) {
    if (str_starts_with($argument, '--tenant=')) {
        $tenant = substr($argument, 9);
    } elseif (str_starts_with($argument, '--body=')) {
        $bodyPath = substr($argument, 7);
    } elseif (str_starts_with($argument, '--out=')) {
        $outPath = substr($argument, 6);
    } elseif ($argument === '--all-rows') {
        $allRows = true;
    } elseif ($argument === '--no-count') {
        $withCount = false;
    } elseif ($argument === '--default-columns') {
        $defaultColumns = true;
    } elseif (! str_starts_with($argument, '--')) {
        $reportKey = $argument;
    }
}

if ($reportKey === null) {
    fwrite(STDERR, "Usage: php report-sql.php <report-key> [--tenant=playground] [--body=<file.json>] [--out=<file.sql>] [--all-rows] [--no-count]\n");
    exit(2);
}

$registered = (new ReflectionClass(AppServiceProvider::class))->getConstant('REPORT_DEFINITIONS');

if (! isset($registered[$reportKey])) {
    $close = array_values(array_filter(
        array_keys($registered),
        fn (string $key) => levenshtein($key, $reportKey) <= 4 || str_contains($key, $reportKey)
    ));

    fwrite(STDERR, "Unknown report key '$reportKey'.\n");
    fwrite(STDERR, $close === []
        ? 'Registered keys: '.implode(', ', array_keys($registered))."\n"
        : 'Did you mean: '.implode(', ', $close)."\n");
    exit(1);
}

if (! TenantConnection::isAllowed($tenant)) {
    fwrite(STDERR, "Tenant '$tenant' is not in TENANT_DATABASES. Pass --tenant=<one that is>.\n");
    exit(1);
}

$body = [];

if ($bodyPath !== null) {
    $decoded = json_decode((string) file_get_contents($bodyPath), true);

    if (! is_array($decoded)) {
        fwrite(STDERR, "--body=$bodyPath is not a JSON object.\n");
        exit(2);
    }

    $body = $decoded;
}

TenantConnection::activate($tenant);

$registry = app(ReportRegistry::class);
$definition = $registry->get($reportKey);
$requestBody = $body;

// Every selectable column of the report, unless the body names its own columns
// or --default-columns asks for the screen's default set.
$columnsNote = 'the default screen columns and the request filters';

if (! $defaultColumns && ! array_key_exists('columns', $body)) {
    $body['columns'] = array_keys($definition->selectableColumns());
    $columnsNote = 'every selectable column of the report';
}

$parser = app(ReportRequestParser::class);
$compiler = app(ReportSqlCompiler::class);
$runner = app(ReportRunner::class);

try {
    $query = $parser->parse($definition, $body);
} catch (Throwable $e) {
    fwrite(STDERR, 'The body was refused: '.get_class($e).': '.$e->getMessage()."\n");
    exit(1);
}

$compiled = $compiler->compileSingleStatement($definition, $query);
$sql = $compiled['sql'];
$bindings = $compiled['bindings'];

if ($allRows) {
    $sql = preg_replace('/ LIMIT \d+ OFFSET \d+$/', '', $sql) ?? $sql;
}

/**
 * @brief One binding as a SQL literal the mysql client accepts.
 */
$literal = function (mixed $value): string {
    if ($value === null) {
        return 'NULL';
    }

    if (is_bool($value)) {
        return $value ? '1' : '0';
    }

    if (is_int($value) || is_float($value)) {
        return (string) $value;
    }

    return DB::connection('tenant')->getPdo()->quote((string) $value);
};

/**
 * @brief Replace each `?` outside a quoted string or identifier with the next binding.
 *
 * @details Quoted text is copied through untouched, so a `?` inside a literal
 * in the report's own SQL is not mistaken for a placeholder.
 */
$inline = function (string $sql, array $bindings) use ($literal): string {
    $out = '';
    $quote = null;
    $length = strlen($sql);

    for ($position = 0; $position < $length; $position++) {
        $character = $sql[$position];

        if ($quote !== null) {
            $out .= $character;

            if ($character === '\\' && $quote === "'") {
                $out .= $sql[++$position] ?? '';
            } elseif ($character === $quote) {
                $quote = null;
            }

            continue;
        }

        if ($character === "'" || $character === '"' || $character === '`') {
            $quote = $character;
            $out .= $character;

            continue;
        }

        if ($character === '?') {
            if ($bindings === []) {
                throw new LogicException('More placeholders than bindings in the compiled SQL.');
            }

            $out .= $literal(array_shift($bindings));

            continue;
        }

        $out .= $character;
    }

    if ($bindings !== []) {
        throw new LogicException('More bindings than placeholders in the compiled SQL.');
    }

    return $out;
};

$inlined = $inline($sql, $bindings);

$header = implode("\n", [
    '-- /report-sql output, generated '.date('Y-m-d H:i:s'),
    '-- report: '.$reportKey.'   tenant: '.$tenant,
    '-- request: '.json_encode($requestBody, JSON_UNESCAPED_SLASHES),
    '-- columns: '.$columnsNote,
    '-- root caller, no saved layout, no row scope: a scoped caller sees a subset',
    '-- '.($allRows ? 'every matching row (LIMIT removed)' : 'first page only (LIMIT/OFFSET as the screen sends it)'),
    '',
]);

$fileSql = $header.$inlined.";\n";

if ($outPath !== null) {
    file_put_contents($outPath, $fileSql);
}

// ---------------------------------------------------------------- report summary

echo "# $reportKey (tenant $tenant)\n\n";
echo 'One row is: '.$definition->rowLabel()."\n\n";

echo "## Columns in this query\n";
foreach ($query->columnKeys as $columnKey) {
    $column = $definition->columns()[$columnKey] ?? null;
    echo '- '.($column?->label ?? $columnKey).' (`'.$columnKey.'`)'."\n";
}

echo "\n## Filters applied\n";
if ($query->filters === []) {
    echo "- none\n";
}
foreach ($query->filters as $filter) {
    echo '- '.json_encode($filter->toArray(), JSON_UNESCAPED_SLASHES)."\n";
}

if ($query->dateRange !== null) {
    echo "\n## Date range\n- ".json_encode($query->dateRange->toArray(), JSON_UNESCAPED_SLASHES)."\n";
}

if ($query->warnings !== []) {
    echo "\n## Warnings\n";
    foreach ($query->warnings as $warning) {
        echo "- $warning\n";
    }
}

if ($withCount) {
    echo "\n## Matching rows (all pages)\n- ".$runner->count($definition, $query)."\n";
}

echo "\n## Filterable columns (use these keys in filters)\n";
echo "| Key | Label | Type | Operators | Values |\n|---|---|---|---|---|\n";

foreach ($definition->columns() as $column) {
    if (! $column->filterable) {
        continue;
    }

    $operators = implode(', ', array_map(fn ($operator) => $operator->value ?? (string) $operator, $column->availableOperators()));

    $values = match (true) {
        $column->enumOptions !== null => implode(', ', array_map(
            fn ($value, $label) => "$value=$label",
            array_keys($column->enumOptions),
            array_values($column->enumOptions)
        )),
        $column->lookupFrom !== null => 'dropdown from the catalogue',
        $column->lookupSource === 'distinct' => 'dropdown of distinct values',
        $column->type->value === 'boolean' => 'true / false',
        default => 'typed value',
    };

    echo '| `'.$column->key.'` | '.str_replace('|', '\\|', $column->label).' | '.$column->type->value
        .' | '.$operators.' | '.str_replace('|', '\\|', $values)." |\n";
}

echo "\n## SQL\n";

if ($outPath !== null) {
    echo "Written to: $outPath\n";
} else {
    echo "\n```sql\n$fileSql```\n";
}
