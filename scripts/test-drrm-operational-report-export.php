<?php

declare(strict_types=1);

use App\Services\DrrmOperationalReportCriteria as Criteria;
use App\Services\DrrmOperationalReportExport as Export;
use App\Services\DrrmOperationalReportInputException;
use App\Services\DrrmOperationalReportPdf;
use App\Services\DrrmOperationalReportPresentation as Presentation;
use App\Services\DrrmOperationalReportService;
use Composer\InstalledVersions;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Reader\Xlsx;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require __DIR__ . '/../vendor/runtime/autoload.php';
require __DIR__ . '/../src/Services/DrrmOperationalReportExport.php';
require __DIR__ . '/fixtures/drrm-operational-report.php';

function exportAssert(string $label, bool $success): void
{
    echo $label . '=' . ($success ? 'PASS' : 'FAIL') . PHP_EOL;
    if (!$success) {
        exit(1);
    }
}

/** Cpdf writes the visible text of these generated files as UTF-16BE in Flate streams. */
function fixturePdfText(string $pdf): array
{
    $text = [];
    preg_match_all('/\/Filter \/FlateDecode[^>]*>>\s*stream\r?\n(.*?)\r?\nendstream/s', $pdf, $streams);
    foreach ($streams[1] as $compressed) {
        preg_match_all('/\[\((.*?)\)\] TJ/s', gzuncompress($compressed), $strings);
        foreach ($strings[1] as $string) {
            $text[] = mb_convert_encoding(strtr($string, ['\\(' => '(', '\\)' => ')', '\\\\' => '\\']), 'UTF-8', 'UTF-16BE');
        }
    }
    return $text;
}

function fixtureExportEndpoint(string $sessionPath, array $session, array $query, string $method = 'GET'): array
{
    $setup = <<<'PHP'
        require 'src/Services/AdminSessionManager.php';
        \App\Services\AdminSessionManager::start();
        $_SESSION = %s;
        $_GET = %s;
        $_SERVER['REQUEST_METHOD'] = %s;
        putenv('SUPABASE_URL=p5-invalid-local-test-value');
        putenv('SUPABASE_SECRET_KEY=sb_secret_p5-fixture-only');
        register_shutdown_function(static function (): void {
            echo "\n__P5_STATUS__=" . (string) http_response_code();
        });
        require %s;
        PHP;
    $code = sprintf($setup, var_export($session, true), var_export($query, true), var_export($method, true),
        var_export(dirname(__DIR__) . '/api/drrm/operational-report-export.php', true));
    $process = proc_open([PHP_BINARY, '-d', 'session.save_path=' . $sessionPath, '-r', $code],
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, dirname(__DIR__));
    if (!is_resource($process)) {
        throw new RuntimeException('Could not start isolated export endpoint test.');
    }
    fclose($pipes[0]);
    $result = (string) stream_get_contents($pipes[1]);
    $error = (string) stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    if (proc_close($process) !== 0 || $error !== '') {
        throw new RuntimeException('Isolated export endpoint did not complete cleanly.');
    }
    [$body, $status] = array_pad(explode("\n__P5_STATUS__=", $result, 2), 2, '');
    return [(int) $status, $body === '' ? [] : json_decode($body, true, 512, JSON_THROW_ON_ERROR)];
}

$extensions = ['ctype', 'dom', 'fileinfo', 'filter', 'gd', 'iconv', 'libxml', 'mbstring', 'simplexml', 'xml', 'xmlreader', 'xmlwriter', 'zip', 'zlib'];
exportAssert('RequiredPhpExtensionsLoaded', array_filter($extensions, static fn (string $extension): bool => !extension_loaded($extension)) === []);
exportAssert('ApprovedComposerBranches', str_starts_with((string) InstalledVersions::getVersion('dompdf/dompdf'), '3.1.')
    && str_starts_with((string) InstalledVersions::getVersion('phpoffice/phpspreadsheet'), '5.'));
$docker = (string) file_get_contents(__DIR__ . '/../Dockerfile');
exportAssert('DockerInstallsAndChecksExportExtensions', preg_match('/docker-php-ext-install.*?\bgd\b.*?\bzip\b/s', $docker) === 1
    && str_contains($docker, 'FROM php-runtime AS composer-dependencies')
    && str_contains($docker, 'composer check-platform-reqs --no-dev'));

$options = DrrmOperationalReportPdf::options();
exportAssert('DompdfRemotePhpAndJavascriptDisabled', !$options->getIsRemoteEnabled()
    && !$options->getIsPhpEnabled() && !$options->getIsJavascriptEnabled());
exportAssert('DompdfCannotLoadArbitraryLocalOrRemoteResources', $options->getAllowedProtocols() === []
    && $options->getChroot() === [realpath(__DIR__ . '/../src/Reports/operational')]
    && $options->validateLocalUri('file://' . str_replace('\\', '/', dirname(__DIR__)) . '/composer.json')[0] === false);

$sentinels = ['=1+1 street entry', '+4 Location note', '-3 description', '@SUM(A1) road report', '<strong>Street note</strong>'];
foreach ($sentinels as $index => $title) {
    $tables['drrm_incidents'][7 + $index]['title'] = $title;
}
$tables['ai_predictions'] = [['id' => reportId(995), 'title' => 'Research only']];
$store = new OperationalReportTestStore($tables);
$service = new DrrmOperationalReportService($store);
$now = new DateTimeImmutable('2026-08-30T17:00:00Z');
$custom = ['period' => 'custom', 'start_date' => '2026-08-24', 'end_date' => '2026-08-24'];
$filteredCustom = $custom + ['barangay_id' => $one, 'relief_item_id' => $rice, 'incident_type' => 'FLOOD',
    'incident_status' => 'RESOLVED', 'incident_severity' => 'HIGH', 'warning_type' => 'FLOOD',
    'warning_status' => 'EXPIRED', 'coordination_status' => 'IN_PROGRESS'];
$cases = [
    'Weekly' => [['period' => 'weekly', 'start_date' => '2026-08-26'], '2026-08-24', '2026-08-30'],
    'Monthly' => [['period' => 'monthly', 'start_date' => '2026-08-26'], '2026-08-01', '2026-08-31'],
    'Custom' => [$filteredCustom, '2026-08-24', '2026-08-24'],
];
$writer = new Export();
foreach ($cases as $label => [$query, $startDate, $endDate]) {
    $criteria = Criteria::fromQuery($query + ['page' => '2'], $now);
    $screen = $service->generate($criteria);
    $export = $service->generateForExport($criteria);
    $metricsAndBreakdowns = $export['sections'];
    foreach ($metricsAndBreakdowns as &$section) {
        unset($section['rows']);
    }
    unset($section);
    $register = $screen['records'];
    exportAssert($label . 'CriteriaMetricsAndRegistersMatchP3', $export['period'] === $screen['period']
        && $export['period']['start_date'] === $startDate && $export['period']['end_date'] === $endDate
        && $export['filters'] === $screen['filters'] && $metricsAndBreakdowns === $screen['sections']
        && $register['rows'] === array_slice($export['sections']['incidents']['rows'], ($register['page'] - 1) * $register['page_size'], $register['page_size']));

    $periodFile = tmpfile();
    try {
        $writer->write('xlsx', $export, 'Test Employee', $periodFile);
        $periodBook = (new Xlsx())->load(stream_get_meta_data($periodFile)['uri']);
        $summary = $periodBook->getSheet(0);
        exportAssert($label . 'WorkbookPeriodMatchesScreen', $summary->getCell('B2')->getValue() === Presentation::PERIODS[$query['period']]
            && $summary->getCell('B3')->getFormattedValue() === $startDate
            && $summary->getCell('B4')->getFormattedValue() === $endDate
            && $summary->getCell('B5')->getValue() === 'Asia/Manila');
        $periodBook->disconnectWorksheets();
        ftruncate($periodFile, 0);
        rewind($periodFile);
        $writer->write('pdf', $export, 'Test Employee', $periodFile);
        rewind($periodFile);
        $periodText = implode(' ', fixturePdfText(stream_get_contents($periodFile)));
        $periodName = Presentation::PERIODS[$query['period']];
        exportAssert($label . 'PdfPeriodMatchesScreen', str_contains($periodText,
            "Report Period {$periodName} Start Date (inclusive) {$startDate} End Date (inclusive) {$endDate} Timezone Asia/Manila"));
    } finally {
        fclose($periodFile);
    }
}
exportAssert('AllExistingFilterDimensionsAreApplied', array_column(array_column($export['sections'], 'metrics'), 'total') === [1, 1, 1, 1]);
exportAssert('FilenameUsesCanonicalCriteria', Export::filename(Criteria::fromQuery($cases['Weekly'][0], $now), 'pdf') === 'drrm-operational-report-2026-08-24-to-2026-08-30.pdf'
    && Export::filename(Criteria::fromQuery($cases['Monthly'][0], $now), 'xlsx') === 'drrm-operational-report-2026-08.xlsx'
    && Export::filename(Criteria::fromQuery($custom, $now), 'xlsx') === 'drrm-operational-report-2026-08-24-to-2026-08-24.xlsx');

$criteria = Criteria::fromQuery($custom + ['section' => 'coordination', 'page' => '4'], $now);
$screen = $service->generate($criteria);
$report = $service->generateForExport($criteria);
exportAssert('WarningsUseOnlyOfficialRecords', count($report['sections']['warnings']['rows']) === 3
    && !in_array('ai_predictions', array_column($store->calls, 0), true));

$pdfStream = tmpfile();
$xlsxStream = tmpfile();
try {
    $writer->write('pdf', $report, '<em>Test Employee</em>', $pdfStream);
    rewind($pdfStream);
    $pdf = stream_get_contents($pdfStream);
    exportAssert('RealPdfAndMultiplePages', str_starts_with($pdf, '%PDF-')
        && str_ends_with(rtrim($pdf), '%%EOF') && preg_match('/\/Type \/Pages\b.*?\/Count ([0-9]+)/s', $pdf, $pages) === 1
        && (int) $pages[1] > 5);
    $text = fixturePdfText($pdf);
    $pdfText = implode(' ', $text);
    foreach (Export::SECTIONS as $key => $layout) {
        $expectedValues = [$layout['summary']];
        foreach ($screen['sections'][$key]['metrics'] as $metric => $value) {
            $expectedValues[] = Export::metricLabel($key, $metric);
            $expectedValues[] = $value === null ? 'Not recorded' : Presentation::number($value);
        }
        exportAssert('PdfMetricsMatchP3_' . $key, str_contains($pdfText, implode(' ', $expectedValues)));
    }
    exportAssert('PdfRegisterSpansPagesWithoutTruncating', count(array_keys($text, 'INC-2026-000001', true)) === $screen['sections']['incidents']['metrics']['total']
        && in_array('Page ' . $pages[1] . ' of ' . $pages[1], $text, true));
    exportAssert('PdfTreatsTextAsTextAndMarksMissingTimes', in_array('<em>Test Employee</em>', $text, true)
        && in_array('<strong>Street note</strong>', $text, true) && in_array('Not recorded', $text, true));

    // Exercise an actually filtered file as well as the full-cohort pagination fixture.
    ftruncate($pdfStream, 0);
    rewind($pdfStream);
    $writer->write('pdf', $export, 'Test Employee', $pdfStream);
    rewind($pdfStream);
    $filteredText = fixturePdfText(stream_get_contents($pdfStream));
    exportAssert('PdfShowsServerResolvedFilterLabels', in_array('Barangay 1', $filteredText, true)
        && in_array('Rice', $filteredText, true) && in_array('Expired', $filteredText, true));

    $writer->write('xlsx', $report, 'Test Employee', $xlsxStream);
    $xlsxPath = stream_get_meta_data($xlsxStream)['uri'];
    $archive = new ZipArchive();
    exportAssert('RealXlsxOpenXmlArchive', $archive->open($xlsxPath, ZipArchive::RDONLY) === true
        && $archive->locateName('[Content_Types].xml') !== false && $archive->locateName('xl/workbook.xml') !== false);
    for ($sheet = 1; $sheet <= 5; $sheet++) {
        $xml = $archive->getFromName('xl/worksheets/sheet' . $sheet . '.xml');
        exportAssert('WorkbookHasNoFormulaElements_Sheet' . $sheet, is_string($xml) && preg_match('/<f(?:\s|>)/', $xml) === 0);
    }
    $archive->close();
    $book = (new Xlsx())->load($xlsxPath);
    exportAssert('WorkbookTitlesAndOrder', $book->getSheetNames() === ['Summary', 'Incidents', 'Relief Distributions', 'Warnings', 'Coordination']);
    $summary = $book->getSheet(0)->toArray();
    foreach (Export::SECTIONS as $key => $layout) {
        $shadow = [];
        foreach ($summary as [$section, $metric, $group, $value]) {
            if ($section === $layout['summary'] && $group === null) {
                $shadow[$metric] = $value;
            }
        }
        $expected = [];
        foreach ($screen['sections'][$key]['metrics'] as $metric => $value) {
            $expected[Export::metricLabel($key, $metric)] = $value;
        }
        exportAssert('WorkbookMetricsMatchP3_' . $key, $shadow == $expected
            && $book->getSheetByName($layout['sheet'])->getHighestDataRow() === $screen['sections'][$key]['metrics']['total'] + 1);
    }
    $incidentSheet = $book->getSheetByName('Incidents');
    $seen = [];
    $recorded = [];
    for ($row = 2; $row <= $incidentSheet->getHighestDataRow(); $row++) {
        $cell = $incidentSheet->getCell('B' . $row);
        if (in_array($cell->getValue(), $sentinels, true) && $cell->getDataType() === DataType::TYPE_STRING) {
            $seen[] = $cell->getValue();
        }
        $time = $incidentSheet->getCell('I' . $row);
        if ($time->getValue() !== null) {
            $recorded[] = $time->getValue();
        }
    }
    exportAssert('WorkbookTreatsFormulaPrefixesAsExplicitStrings', count(array_intersect($sentinels, $seen)) === 5);
    exportAssert('WorkbookMissingDurationIsBlankAndValidP2DurationsPreserved', $recorded === [120, 480]
        && $incidentSheet->getCell('K2')->getValue() === null
        && $incidentSheet->getCell('F2')->getDataType() === DataType::TYPE_NUMERIC
        && $incidentSheet->getStyle('F2')->getNumberFormat()->getFormatCode() === 'yyyy-mm-dd hh:mm:ss');
    $book->disconnectWorksheets();
} finally {
    fclose($pdfStream);
    fclose($xlsxStream);
}

$largeTables = $tables;
$largeTables['drrm_incidents'] = [];
for ($record = 1; $record <= 10001; $record++) {
    $largeTables['drrm_incidents'][] = ['id' => reportId($record)] + $incident;
}
try {
    (new DrrmOperationalReportService(new OperationalReportTestStore($largeTables, 500)))->generateForExport($criteria);
    exportAssert('SourceAbove10000RowsFailsClosed', false);
} catch (DrrmOperationalReportInputException $error) {
    exportAssert('SourceAbove10000RowsFailsClosed', $error->getMessage() === 'This report is too large. Use a shorter period or narrower filters.');
}

$sessionPath = sys_get_temp_dir() . '/civentral-p5-' . bin2hex(random_bytes(8));
if (!mkdir($sessionPath)) {
    throw new RuntimeException('Could not create isolated export test sessions.');
}
try {
    $employee = ['admin_auth_context' => 'employee', 'user_id' => 'p5-test-user', 'employee_id' => 'p5-test-employee',
        'LAST_ACTIVITY' => time(), 'current_user_details' => ['is_global_access' => true], 'user_permissions_map' => [
            'incident reporting & response log' => ['VIEW'], 'relief goods distribution tracker' => ['VIEW'],
            'disaster early warning system' => ['VIEW'], 'barangay drrm coordination tool' => ['VIEW'],
        ]];
    $missingModule = $employee;
    unset($missingModule['user_permissions_map']['relief goods distribution tracker']);
    $scoped = $employee;
    $scoped['current_user_details']['is_global_access'] = false;
    foreach (array_keys(Export::FORMATS) as $format) {
        $args = ['format' => $format] + $custom;
        [$status, $error] = fixtureExportEndpoint($sessionPath, [], $args);
        exportAssert('DirectExportRequiresEmployeeSession_' . $format, $status === 401 && ($error['code'] ?? null) === 'AUTHENTICATION_REQUIRED');
        [$status, $error] = fixtureExportEndpoint($sessionPath, $missingModule, $args);
        exportAssert('DirectExportRequiresAllModuleViews_' . $format, $status === 403 && ($error['message'] ?? null) === 'Access denied.');
        [$status, $error] = fixtureExportEndpoint($sessionPath, $scoped, $args);
        exportAssert('DirectExportRequiresCitywideScope_' . $format, $status === 403 && ($error['message'] ?? null) === 'Access denied.');
        [$status, $error] = fixtureExportEndpoint($sessionPath, $employee, $args);
        exportAssert('BackendErrorIsSanitized_' . $format, $status === 502
            && $error === ['success' => false, 'message' => 'The operational report could not be exported. Try again.']);
        [$status, $error] = fixtureExportEndpoint($sessionPath, $employee, $args + ['file_label' => 'Client label']);
        exportAssert('DirectExportRejectsClientLabels_' . $format, $status === 422 && !isset($error['data']));
    }
    [$status] = fixtureExportEndpoint($sessionPath, $employee, ['format' => ['pdf']]);
    exportAssert('DirectExportRejectsMalformedFormat', $status === 422);
    [$status] = fixtureExportEndpoint($sessionPath, $employee, ['format' => 'pdf'], 'POST');
    exportAssert('DirectExportOnlyAcceptsGet', $status === 405);
} finally {
    foreach (glob($sessionPath . '/sess_*') as $sessionFile) {
        unlink($sessionFile);
    }
    rmdir($sessionPath);
}

echo "DrrmOperationalReportExport=PASS\n";
