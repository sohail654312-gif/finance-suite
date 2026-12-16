<?php

declare(strict_types=1);

/** Independent fail-closed check of the unchanged 100% app/ line-coverage gate. */
function coverageCount(SimpleXMLElement $metrics, string $key): ?int
{
    $value = filter_var((string) $metrics[$key], FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);

    return $value === false ? null : $value;
}

function failCoverage(string $reason): never
{
    fwrite(STDERR, 'FAIL: '.$reason.PHP_EOL);

    exit(1);
}

$path = $argv[1] ?? 'coverage.xml';
libxml_use_internal_errors(true);
$report = is_file($path) ? simplexml_load_file($path, SimpleXMLElement::class, LIBXML_NONET) : false;
$metrics = $report === false ? [] : $report->xpath('/coverage/project/metrics');

if (count($metrics) !== 1) {
    failCoverage('missing or invalid host coverage report.');
}

$total = coverageCount($metrics[0], 'statements');
$executed = coverageCount($metrics[0], 'coveredstatements');
if ($total === null || $executed === null || $total < 1 || $executed > $total) {
    failCoverage('invalid host coverage counts.');
}

$files = $report->xpath('/coverage/project//file') ?: [];
$fileStatements = $fileCovered = 0;
$seen = [];
$uncoveredLine = false;
foreach ($files as $file) {
    $name = str_replace('\\', '/', (string) $file['name']);
    if (! preg_match('~(?:^|/)app/[^/].*\.php$~D', $name) || isset($seen[$name]) || count($file->metrics) !== 1) {
        failCoverage('duplicate, out-of-scope or incomplete host file evidence.');
    }
    $seen[$name] = true;
    $statements = coverageCount($file->metrics[0], 'statements');
    $covered = coverageCount($file->metrics[0], 'coveredstatements');
    if ($statements === null || $covered === null || $covered > $statements
        || $statements > $total - $fileStatements || $covered > $executed - $fileCovered) {
        failCoverage('host file counts do not agree with the project summary.');
    }
    $fileStatements += $statements;
    $fileCovered += $covered;

    $missing = [];
    foreach ($file->line as $line) {
        if ((string) $line['type'] !== 'stmt') {
            continue;
        }
        $count = coverageCount($line, 'count');
        if ($count === null) {
            failCoverage('invalid statement execution count.');
        }
        if ($count === 0) {
            $missing[] = (string) $line['num'];
        }
    }
    if ($missing !== []) {
        $uncoveredLine = true;
        printf("UNCOVERED %s: %s\n", $name, implode(',', $missing));
    }
}

if ($fileStatements !== $total || $fileCovered !== $executed) {
    failCoverage('the project summary does not reconcile to covered host files.');
}

printf("Host coverage: %d / %d executable lines (%.4f%%); required: 100%%.\n", $executed, $total, 100 * $executed / $total);
exit($executed === $total && ! $uncoveredLine ? 0 : 1);
