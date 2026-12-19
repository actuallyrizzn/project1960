#!/usr/bin/env php
<?php
declare(strict_types=1);

/**
 * CL-I4 / CL-I6: PACER/RECAP fetch with quarterly spend ledger + prayers complement.
 * Dry-run by default (never spends).
 *
 *   php bin/recap-fetch.php [--limit=20] [--budget=10] [--quarter-cap-cents=2800]
 *       [--docket=ID] [--core-only] [--no-poll] [--no-pray] [--no-download]
 *       [--wait-poll=0] [--live] [--verbose] [--help]
 */

use Project1960\ActivityLog;
use Project1960\Config;
use Project1960\CourtListener\ClientFactory;
use Project1960\CourtListener\CurlHttpFetcher;
use Project1960\CourtListener\DocumentDownloader;
use Project1960\CourtListener\DocumentIngestor;
use Project1960\CourtListener\PacerCredentials;
use Project1960\CourtListener\RecapFetchJob;
use Project1960\CourtListener\SdkIngestGateway;
use Project1960\CourtListener\SdkRecapFetchGateway;
use Project1960\CourtListenerDocumentStore;
use Project1960\Database;
use Project1960\PendingDocumentStore;
use Project1960\RecapFetchStore;
use Project1960\Schema;

require dirname(__DIR__) . '/vendor/autoload.php';

$opts = getopt('', [
    'limit::',
    'budget::',
    'quarter-cap-cents::',
    'docket::',
    'core-only',
    'no-poll',
    'no-pray',
    'no-download',
    'wait-poll::',
    'live',
    'verbose',
    'help',
]) ?: [];

if (array_key_exists('help', $opts)) {
    fwrite(STDOUT, <<<TXT
Usage: php bin/recap-fetch.php [options]

Default is dry-run (no PACER spend). --live requires COURTLISTENER_API_TOKEN
and PACER_USERNAME / PACER_PASSWORD (~/.ssh/pacer-gov.pass).

Options:
  --limit=N               Max candidate docs to inspect (default 20)
  --budget=N              Max recap-fetch submissions this run, bug armor (default 10)
  --quarter-cap-cents=N   Quarterly spend cap in cents (default 2800 = \$28.00)
  --docket=ID             Restrict candidates to one CL docket ID
  --core-only             Only consider Doc #1313 core filings (default: all unsealed)
  --no-poll               Skip polling previously submitted open fetches
  --no-pray               Skip creating free prayers for held-back/transcript docs
  --no-download           Skip downloading PDFs after fetch succeeds
  --wait-poll=N           Seconds to wait and re-poll after submitting (default 0)
  --live                  Submit live recap-fetch / prayer requests
  --verbose               Print full JSON stats
  --help

TXT);
    exit(0);
}

$limit = isset($opts['limit']) && is_numeric($opts['limit']) ? max(1, (int) $opts['limit']) : 20;
$budget = isset($opts['budget']) && is_numeric($opts['budget']) ? max(0, (int) $opts['budget']) : RecapFetchJob::DEFAULT_DAILY_BUDGET;
$capCents = isset($opts['quarter-cap-cents']) && is_numeric($opts['quarter-cap-cents'])
    ? max(0, (int) $opts['quarter-cap-cents'])
    : RecapFetchStore::DEFAULT_QUARTER_CAP_CENTS;
$docketId = isset($opts['docket']) && is_numeric($opts['docket']) ? (int) $opts['docket'] : null;
$coreOnly = array_key_exists('core-only', $opts);
$poll = !array_key_exists('no-poll', $opts);
$pray = !array_key_exists('no-pray', $opts);
$download = !array_key_exists('no-download', $opts);
$waitPoll = isset($opts['wait-poll']) && is_numeric($opts['wait-poll']) ? max(0, (int) $opts['wait-poll']) : 0;
$live = array_key_exists('live', $opts);
$verbose = array_key_exists('verbose', $opts);

$pdo = Database::connect(Config::databasePath());
Schema::migrate($pdo);
$client = ClientFactory::make();
$docStore = new CourtListenerDocumentStore($pdo);
$ingestor = new DocumentIngestor(new SdkIngestGateway($client), $docStore, $pdo);
$downloader = new DocumentDownloader(new CurlHttpFetcher(), $docStore, $pdo, DocumentDownloader::defaultStorageDir());
$store = new RecapFetchStore($pdo);
$pending = new PendingDocumentStore($pdo);
$creds = PacerCredentials::fromEnv();

$job = new RecapFetchJob(
    new SdkRecapFetchGateway($client),
    $pdo,
    $store,
    $creds,
    $docStore,
    $ingestor,
    $downloader,
    $pending
);

$stats = $job->run(
    $limit,
    budget: $budget,
    live: $live,
    quarterCapCents: $capCents,
    coreOnly: $coreOnly,
    docketId: $docketId,
    prayOnCap: $pray,
    poll: $poll,
    download: $download
);

if ($live && $waitPoll > 0 && ($stats['submitted'] ?? 0) > 0) {
    sleep($waitPoll);
    $p2 = $job->pollPending(max(20, $limit), dryRun: false, download: $download);
    $stats['polled'] += $p2['polled'];
    $stats['completed'] += $p2['completed'];
    $stats['downloaded'] += $p2['downloaded'];
    $stats['failed'] += $p2['failed'];
    $stats['still_open'] = $p2['still_open'];
    $stats['quarter_spent_cents'] = $store->quarterSpentCents($stats['quarter']);
    $stats['cap_status'] = $store->canAfford(RecapFetchStore::DEFAULT_ESTIMATE_CENTS, $capCents, $stats['quarter'])
        ? 'OPEN'
        : 'CAPPED';
}

$line = 'Purchases: ' . RecapFetchJob::formatSummary($stats);
fwrite(STDOUT, $line . "\n");
if (($stats['cap_status'] ?? '') === 'CAPPED') {
    fwrite(STDOUT, 'BUDGET_CAPPED — quarter resumes ' . $stats['quarter_resets_at'] . "\n");
}
if (!empty($stats['auth_error'])) {
    fwrite(STDERR, "PACER_AUTH_ERROR — check ~/.ssh/pacer-gov.pass (180-day rotation)\n");
}
if ($verbose || !$live) {
    fwrite(STDOUT, json_encode($stats, JSON_PRETTY_PRINT) . "\n");
}
if ($live) {
    (new ActivityLog($pdo))->record(
        ActivityLog::STAGE_CL_RECAP_FETCH,
        ($stats['errors'] ?? 0) > 0 ? ActivityLog::STATUS_ERROR : ActivityLog::STATUS_SUCCESS,
        $line
    );
}
exit(($stats['errors'] ?? 0) > 0 ? 2 : 0);
