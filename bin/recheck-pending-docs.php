#!/usr/bin/env php
<?php
declare(strict_types=1);

/**
 * Daily bounded recheck of matched dockets whose PACER docs are not yet on RECAP (CL-I5).
 *
 *   php bin/recheck-pending-docs.php [--limit=5] [--wait=15] [--max-checks=90]
 *       [--min-age-hours=20] [--docket=ID] [--no-backfill] [--no-download]
 *       [--dry-run] [--verbose] [--help]
 *
 * Shares the CourtListener free-auth daily quota (~125/day) with match.php / ingest-docs.php.
 */

use CourtListener\Exceptions\RateLimitException;
use Project1960\ActivityLog;
use Project1960\Config;
use Project1960\CourtListener\ApiUsageGate;
use Project1960\CourtListener\ClientFactory;
use Project1960\CourtListener\CurlHttpFetcher;
use Project1960\CourtListener\DocumentDownloader;
use Project1960\CourtListener\DocumentIngestor;
use Project1960\CourtListener\PacerCredentials;
use Project1960\CourtListener\PendingDocumentRechecker;
use Project1960\CourtListener\RecapFetchJob;
use Project1960\CourtListener\SdkIngestGateway;
use Project1960\CourtListener\SdkRecapFetchGateway;
use Project1960\CourtListenerDocumentStore;
use Project1960\CourtListenerMatchFailureStore;
use Project1960\Database;
use Project1960\PendingDocumentStore;
use Project1960\RecapFetchStore;
use Project1960\Schema;

require dirname(__DIR__) . '/vendor/autoload.php';

$opts = getopt('', [
    'limit::',
    'wait::',
    'max-checks::',
    'min-age-hours::',
    'docket::',
    'no-backfill',
    'no-download',
    'purchase',
    'purchase-limit::',
    'quarter-cap-cents::',
    'no-pray',
    'dry-run',
    'verbose',
    'help',
]) ?: [];

if (array_key_exists('help', $opts)) {
    fwrite(STDOUT, <<<TXT
Usage: php bin/recheck-pending-docs.php [options]

Recheck pending CourtListener dockets for newly-harvested RECAP PDFs (CL-I5).
Flips available rows, runs DocumentDownloader, and expires rows after --max-checks.

Options:
  --limit=N          Max pending dockets to check per run (default 5)
  --wait=N           Seconds between docket API calls (default 15; stays under 5/min)
  --max-checks=N     Max checks before marking unavailable_permanent (default 90)
  --min-age-hours=N  Min hours since last_checked_at (default 20)
  --docket=ID        Check a single specific CL docket ID (skips backfill)
  --no-backfill      Skip auto-populating cl_pending_documents from existing linked dockets
  --no-download           Flip status to available without downloading PDF bytes
  --purchase              Run active PACER recap-fetch purchase pass + prayers (CL-I6)
  --purchase-limit=N      Max recap-fetch submissions per run (default 10, bug armor)
  --quarter-cap-cents=N   Quarterly PACER spend cap in cents (default 2800 = \$28.00)
  --no-pray               Skip free CourtListener prayers when cap holds docs back
  --dry-run               Query CL and report without modifying DB or downloading
  --verbose          Print per-docket transition details
  --help

Env: COURTLISTENER_API_TOKEN, DATABASE_PATH, CL_DOCS_PATH

TXT);
    exit(0);
}

$limit = isset($opts['limit']) && is_numeric($opts['limit']) ? max(1, (int) $opts['limit']) : 5;
$wait = isset($opts['wait']) && is_numeric($opts['wait']) ? max(0, (int) $opts['wait']) : 15;
$maxChecks = isset($opts['max-checks']) && is_numeric($opts['max-checks'])
    ? max(1, (int) $opts['max-checks'])
    : PendingDocumentStore::DEFAULT_MAX_CHECKS;
$minAgeHours = isset($opts['min-age-hours']) && is_numeric($opts['min-age-hours'])
    ? max(0, (int) $opts['min-age-hours'])
    : 20;
$singleDocket = isset($opts['docket']) && is_numeric($opts['docket']) ? (int) $opts['docket'] : null;
$noBackfill = array_key_exists('no-backfill', $opts);
$noDownload = array_key_exists('no-download', $opts);
$purchase = array_key_exists('purchase', $opts);
$purchaseLimit = isset($opts['purchase-limit']) && is_numeric($opts['purchase-limit'])
    ? max(0, (int) $opts['purchase-limit'])
    : RecapFetchJob::DEFAULT_DAILY_BUDGET;
$quarterCapCents = isset($opts['quarter-cap-cents']) && is_numeric($opts['quarter-cap-cents'])
    ? max(0, (int) $opts['quarter-cap-cents'])
    : RecapFetchStore::DEFAULT_QUARTER_CAP_CENTS;
$pray = !array_key_exists('no-pray', $opts);
$dryRun = array_key_exists('dry-run', $opts);
$verbose = array_key_exists('verbose', $opts);

$lockPath = sys_get_temp_dir() . '/p1960-cl-recheck.lock';
$lockFh = fopen($lockPath, 'c');
if ($lockFh === false || !flock($lockFh, LOCK_EX | LOCK_NB)) {
    fwrite(STDERR, "Another recheck-pending-docs.php is running; exiting.\n");
    exit(0);
}

try {
    $dbPath = Config::databasePath();
    if (!is_file($dbPath)) {
        fwrite(STDERR, "Database missing: {$dbPath}\n");
        exit(1);
    }
    $pdo = Database::connect($dbPath);
    Schema::migrate($pdo);
} catch (Throwable $e) {
    fwrite(STDERR, 'Database error: ' . $e->getMessage() . "\n");
    exit(1);
}

$activity = new ActivityLog($pdo);
$pendingStore = new PendingDocumentStore($pdo);

if ($singleDocket === null && !$noBackfill && !$dryRun) {
    $added = $pendingStore->backfillFromExisting();
    if ($added > 0 || $verbose) {
        fwrite(STDOUT, "Backfilled {$added} docket(s) into cl_pending_documents\n");
    }
}

$token = (string) (getenv('COURTLISTENER_API_TOKEN') ?: getenv('COURTLISTENER_TOKEN') ?: '');
if ($token !== '' && !$dryRun) {
    $gate = ApiUsageGate::fetch($token);
    fwrite(STDOUT, $gate->summary() . "\n");
    if ($gate->shouldSkip(2)) {
        $msg = 'skip recheck: ' . $gate->summary();
        fwrite(STDERR, $msg . "\n");
        $activity->record(ActivityLog::STAGE_CL_RECHECK, ActivityLog::STATUS_SKIPPED, $msg);
        exit(0);
    }
}

try {
    $client = ClientFactory::make();
} catch (Throwable $e) {
    fwrite(STDERR, 'CourtListener client: ' . $e->getMessage() . "\n");
    exit(1);
}

$docStore = new CourtListenerDocumentStore($pdo);
$ingestor = new DocumentIngestor(new SdkIngestGateway($client), $docStore, $pdo);
$downloader = new DocumentDownloader(new CurlHttpFetcher(), $docStore, $pdo, DocumentDownloader::defaultStorageDir());
$rechecker = new PendingDocumentRechecker($ingestor, $downloader, $pendingStore, $pdo);

if ($singleDocket !== null && $singleDocket > 0) {
    $docketIds = [$singleDocket];
} else {
    $rows = $pendingStore->dueForRecheck($limit, $minAgeHours);
    $docketIds = array_map(static fn (array $r): int => (int) $r['cl_docket_id'], $rows);
}

fwrite(STDOUT, sprintf(
    "Rechecking %d pending docket(s)%s wait=%ds max_checks=%d\n",
    count($docketIds),
    $dryRun ? ' [dry-run]' : '',
    $wait,
    $maxChecks
));

$checked = 0;
$flipped = 0;
$downloaded = 0;
$expired = 0;
$errors = 0;

foreach ($docketIds as $i => $docketId) {
    if ($i > 0 && $wait > 0) {
        sleep($wait);
    }
    try {
        $res = $rechecker->recheckOne(
            $docketId,
            dryRun: $dryRun,
            download: !$noDownload,
            maxChecks: $maxChecks
        );
        $checked++;
        if ($res['flipped']) {
            $flipped++;
        }
        $downloaded += $res['downloaded'];
        if ($res['status'] === PendingDocumentStore::STATUS_UNAVAILABLE_PERMANENT
            && $res['previous_status'] !== PendingDocumentStore::STATUS_UNAVAILABLE_PERMANENT) {
            $expired++;
            fwrite(STDERR, "EXPIRED docket #{$docketId} after {$maxChecks} checks -> unavailable_permanent\n");
        }
        if ($verbose) {
            fwrite(STDOUT, sprintf(
                "  docket #%d: %s -> %s entries=%d free=%d pacer_only=%d downloaded=%d\n",
                $docketId,
                $res['previous_status'],
                $res['status'],
                $res['entries_seen'],
                $res['free_docs'],
                $res['pacer_only_docs'],
                $res['downloaded']
            ));
        }
    } catch (RateLimitException $e) {
        $errors++;
        fwrite(STDERR, "Rate limited on docket #{$docketId}; aborting recheck batch\n");
        if (!$dryRun) {
            $activity->record(
                ActivityLog::STAGE_CL_RECHECK,
                ActivityLog::STATUS_ERROR,
                'rate_limited abort batch docket #' . $docketId . ': ' . $e->getMessage(),
                $activity->caseIdForDocket($docketId)
            );
        }
        break;
    } catch (Throwable $e) {
        $errors++;
        fwrite(STDERR, "Error on docket #{$docketId}: " . $e->getMessage() . "\n");
        if (!$dryRun) {
            $code = CourtListenerMatchFailureStore::extractHttpStatus($e->getMessage(), (int) $e->getCode());
            $perm = in_array($code, [400, 404, 410], true);
            $newSt = $pendingStore->markError($docketId, $e->getMessage(), permanentClass: $perm);
            if ($newSt === PendingDocumentStore::STATUS_UNAVAILABLE_PERMANENT) {
                $expired++;
                fwrite(STDERR, "QUARANTINED pending docket #{$docketId} -> unavailable_permanent: {$e->getMessage()}\n");
            }
            $activity->record(
                ActivityLog::STAGE_CL_RECHECK,
                ActivityLog::STATUS_ERROR,
                'error docket #' . $docketId . ': ' . $e->getMessage(),
                $activity->caseIdForDocket($docketId)
            );
        }
    }
}

$summary = sprintf(
    'Done: checked=%d flipped=%d downloaded=%d expired=%d errors=%d',
    $checked,
    $flipped,
    $downloaded,
    $expired,
    $errors
);
fwrite(STDOUT, $summary . "\n");
if (!$dryRun) {
    $activity->record(
        ActivityLog::STAGE_CL_RECHECK,
        $errors > 0 ? ActivityLog::STATUS_ERROR : ActivityLog::STATUS_SUCCESS,
        $summary
    );
}

if ($purchase) {
    $creds = PacerCredentials::fromEnv();
    if ($creds === null && !$dryRun) {
        $msg = 'skip purchase: PACER_USERNAME / PACER_PASSWORD missing (load ~/.ssh/pacer-gov.pass)';
        fwrite(STDERR, $msg . "\n");
        $activity->record(ActivityLog::STAGE_CL_RECAP_FETCH, ActivityLog::STATUS_SKIPPED, $msg);
    } else {
        $fetchStore = new RecapFetchStore($pdo);
        $fetchJob = new RecapFetchJob(
            new SdkRecapFetchGateway($client),
            $pdo,
            $fetchStore,
            $creds,
            $docStore,
            $ingestor,
            $downloader,
            $pendingStore
        );
        try {
            $pStats = $fetchJob->run(
                max(20, $purchaseLimit * 3),
                budget: $purchaseLimit,
                live: !$dryRun,
                quarterCapCents: $quarterCapCents,
                coreOnly: false,
                docketId: $singleDocket,
                prayOnCap: $pray,
                poll: true,
                download: !$noDownload
            );
            $pLine = 'Purchases: ' . RecapFetchJob::formatSummary($pStats);
            fwrite(STDOUT, $pLine . "\n");
            if (($pStats['cap_status'] ?? '') === 'CAPPED') {
                fwrite(STDOUT, 'BUDGET_CAPPED — quarter resumes ' . $pStats['quarter_resets_at'] . "\n");
            }
            if (!empty($pStats['auth_error'])) {
                fwrite(STDERR, "PACER_AUTH_ERROR — check ~/.ssh/pacer-gov.pass (180-day rotation)\n");
            }
            if ($verbose) {
                fwrite(STDOUT, sprintf(
                    "  polled=%d still_open=%d skipped_cap=%d skipped_budget=%d skipped_transcript=%d\n",
                    (int) $pStats['polled'],
                    (int) $pStats['still_open'],
                    (int) $pStats['skipped_quarter_cap'],
                    (int) $pStats['skipped_budget'],
                    (int) $pStats['skipped_transcript']
                ));
            }
            $errors += (int) ($pStats['errors'] ?? 0);
            if (!$dryRun) {
                $activity->record(
                    ActivityLog::STAGE_CL_RECAP_FETCH,
                    ($pStats['errors'] ?? 0) > 0 ? ActivityLog::STATUS_ERROR : ActivityLog::STATUS_SUCCESS,
                    $pLine
                );
            }
        } catch (Throwable $e) {
            $errors++;
            fwrite(STDERR, 'Purchase pass error: ' . $e->getMessage() . "\n");
            if (!$dryRun) {
                $activity->record(ActivityLog::STAGE_CL_RECAP_FETCH, ActivityLog::STATUS_ERROR, $e->getMessage());
            }
        }
    }
}
exit($errors > 0 ? 2 : 0);
