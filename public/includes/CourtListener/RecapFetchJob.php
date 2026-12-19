<?php
declare(strict_types=1);

namespace Project1960\CourtListener;

use CourtListener\Exceptions\AuthenticationException;
use CourtListener\Exceptions\RateLimitException;
use PDO;
use Project1960\CourtListenerDocumentStore;
use Project1960\CourtListenerMatchFailureStore;
use Project1960\PendingDocumentStore;
use Project1960\RecapFetchStore;
use RuntimeException;

/**
 * Active PACER/RECAP fetch job with quarterly spend ledger + free prayers complement (CL-I4 / CL-I6).
 *
 * - Default mode is dry-run (never calls gateway mutations).
 * - Live mode submits request_type=2 (PDF) per recap_document with PACER credentials.
 * - Order of operations within a quarter: core filings (indictment/complaint/information/plea/
 *   judgment/sentence/superseding) first, then all other unsealed PACER-only docs, ordered by
 *   oldest pending docket (added_at ASC) then cl_document_id ASC.
 * - Auto-stops before breaching $quarterCapCents (default $28.00 vs PACER's $30.00/quarter waiver cliff).
 * - Held-back / transcript docs receive a free CourtListener prayer (POST /api/rest/v4/prayers/).
 */
final class RecapFetchJob
{
    public const REQUEST_TYPE_PDF = 2;
    public const DEFAULT_DAILY_BUDGET = 10;

    private RecapFetchStore $store;
    private PendingDocumentStore $pending;

    public function __construct(
        private RecapFetchGateway $gateway,
        private PDO $pdo,
        ?RecapFetchStore $store = null,
        private ?PacerCredentials $credentials = null,
        private ?CourtListenerDocumentStore $docStore = null,
        private ?DocumentIngestor $ingestor = null,
        private ?DocumentDownloader $downloader = null,
        ?PendingDocumentStore $pending = null,
    ) {
        $this->store = $store ?? new RecapFetchStore($pdo);
        $this->pending = $pending ?? new PendingDocumentStore($pdo);
    }

    /**
     * Query all unsealed PACER-only documents eligible for recap-fetch or prayer.
     *
     * @return list<array<string, mixed>>
     */
    public function candidates(int $limit, ?int $docketId = null, bool $coreOnly = false, bool $excludePrayed = false): array
    {
        $sql = "SELECT
                    d.cl_document_id,
                    d.cl_docket_id,
                    d.filepath_or_url,
                    d.description,
                    d.download_status,
                    d.raw_json,
                    COALESCE(p.added_at, d.updated_at, '') AS sort_added_at
                FROM courtlistener_documents d
                LEFT JOIN cl_pending_documents p ON p.cl_docket_id = d.cl_docket_id
                WHERE d.cl_document_id > 0
                  AND (d.filepath_or_url IS NULL OR d.filepath_or_url = '' OR d.download_status = 'skipped_pacer')
                  AND (d.download_status IS NULL OR d.download_status NOT IN ('done', 'fetch_requested', 'failed_permanent'))";
        if ($excludePrayed) {
            $sql .= ' AND NOT EXISTS (SELECT 1 FROM cl_prayers pr WHERE pr.cl_document_id = d.cl_document_id)';
        }
        if ($docketId !== null && $docketId > 0) {
            $sql .= ' AND d.cl_docket_id = :docket';
        }
        $sql .= ' ORDER BY sort_added_at ASC, d.cl_document_id ASC LIMIT :lim';

        $fetchLim = max(20, $limit * 4);
        $stmt = $this->pdo->prepare($sql);
        if ($docketId !== null && $docketId > 0) {
            $stmt->bindValue(':docket', $docketId, PDO::PARAM_INT);
        }
        $stmt->bindValue(':lim', $fetchLim, PDO::PARAM_INT);
        $stmt->execute();
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];

        $core = [];
        $other = [];
        foreach ($rows as $row) {
            $docId = (int) ($row['cl_document_id'] ?? 0);
            if ($docId <= 0 || $this->store->shouldSkipDocument($docId)) {
                continue;
            }
            $meta = self::extractRawMeta($row['raw_json'] ?? null);
            if ($meta['is_sealed'] || self::looksSealed($row['description'] ?? null)) {
                continue;
            }
            if ($meta['has_pacer_doc_id_key'] && $meta['pacer_doc_id'] === '') {
                continue;
            }
            $row['_page_count'] = $meta['page_count'];
            $row['_is_free'] = $meta['is_free_on_pacer'];
            $row['_is_transcript'] = self::looksLikeTranscript($row['description'] ?? null);
            $isCore = $this->isAllowedDescription($row['description'] ?? null);
            $row['_is_core'] = $isCore;
            if ($coreOnly && !$isCore) {
                continue;
            }
            if ($isCore) {
                $core[] = $row;
            } else {
                $other[] = $row;
            }
        }

        return array_slice(array_merge($core, $other), 0, max(1, $limit));
    }

    /**
     * @return array{page_count: ?int, is_free_on_pacer: bool, is_sealed: bool, pacer_doc_id: string, has_pacer_doc_id_key: bool}
     */
    public static function extractRawMeta(mixed $rawJson): array
    {
        $default = [
            'page_count' => null,
            'is_free_on_pacer' => false,
            'is_sealed' => false,
            'pacer_doc_id' => '',
            'has_pacer_doc_id_key' => false,
        ];
        if (!is_string($rawJson) || trim($rawJson) === '') {
            return $default;
        }
        $decoded = json_decode($rawJson, true);
        if (!is_array($decoded)) {
            return $default;
        }
        $pages = $decoded['page_count'] ?? null;

        return [
            'page_count' => is_numeric($pages) && (int) $pages > 0 ? (int) $pages : null,
            'is_free_on_pacer' => ($decoded['is_free_on_pacer'] ?? false) === true,
            'is_sealed' => ($decoded['is_sealed'] ?? false) === true,
            'pacer_doc_id' => isset($decoded['pacer_doc_id']) ? trim((string) $decoded['pacer_doc_id']) : '',
            'has_pacer_doc_id_key' => array_key_exists('pacer_doc_id', $decoded),
        ];
    }

    public static function looksSealed(?string $description): bool
    {
        return $description !== null && $description !== '' && (bool) preg_match('/\bsealed\b/i', $description);
    }

    /** Transcripts are excluded from PACER's 30-page ($3.00) cap. */
    public static function looksLikeTranscript(?string $description): bool
    {
        return $description !== null && $description !== '' && (bool) preg_match('/\btranscript\b/i', $description);
    }

    public function isAllowedDescription(?string $description): bool
    {
        $d = strtolower((string) $description);
        foreach (['indictment', 'complaint', 'information', 'plea', 'judgment', 'sentence', 'superseding'] as $needle) {
            if ($d !== '' && str_contains($d, $needle)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Poll queued/processing recap-fetch rows, reconcile actual cost, and download completed PDFs.
     *
     * @return array{polled: int, completed: int, downloaded: int, failed: int, still_open: int, auth_error: bool, rate_limited: bool, errors: list<string>}
     */
    public function pollPending(int $limit = 20, bool $dryRun = false, bool $download = true): array
    {
        $out = [
            'polled' => 0,
            'completed' => 0,
            'downloaded' => 0,
            'failed' => 0,
            'still_open' => 0,
            'auth_error' => false,
            'rate_limited' => false,
            'errors' => [],
        ];
        if ($dryRun) {
            return $out;
        }

        foreach ($this->store->openFetches($limit) as $row) {
            $fetchId = (int) $row['cl_fetch_id'];
            $docId = (int) $row['cl_document_id'];
            $docketId = (int) $row['cl_docket_id'];
            try {
                $resp = $this->gateway->getFetch($fetchId);
            } catch (RateLimitException $e) {
                $out['rate_limited'] = true;
                $out['errors'][] = "fetch #{$fetchId}: rate_limited";
                break;
            } catch (\Throwable $e) {
                $out['errors'][] = "fetch #{$fetchId}: " . $e->getMessage();
                continue;
            }

            $out['polled']++;
            $clStatus = (int) ($resp['status'] ?? 1);
            $msg = isset($resp['message']) ? (string) $resp['message'] : '';
            $mapped = $this->store->updatePollResult($fetchId, $clStatus, $msg);

            if ($mapped === RecapFetchStore::STATUS_AUTH_ERROR) {
                $out['auth_error'] = true;
                $out['errors'][] = "fetch #{$fetchId}: PACER_AUTH_ERROR {$msg}";
                $this->setDocDownloadStatus($docId, 'none', 'pacer_auth_error');
                break;
            }
            if ($mapped === RecapFetchStore::STATUS_SUCCEEDED) {
                $out['completed']++;
                if ($this->refreshAndDownloadDoc($docId, $docketId, $download)) {
                    $out['downloaded']++;
                }
                continue;
            }
            if ($mapped === RecapFetchStore::STATUS_FAILED) {
                $out['failed']++;
                $permanent = in_array($clStatus, RecapFetchStore::PERMANENT_CL_CODES, true)
                    || $this->store->shouldSkipDocument($docId);
                $this->setDocDownloadStatus(
                    $docId,
                    $permanent ? DocumentDownloader::STATUS_FAILED_PERMANENT : 'none',
                    'recap_fetch_status_' . $clStatus
                );
                continue;
            }
            $out['still_open']++;
        }

        return $out;
    }

    /**
     * @return array<string, mixed>
     */
    public function run(
        int $limit,
        int $budget = self::DEFAULT_DAILY_BUDGET,
        bool $live = false,
        int $quarterCapCents = RecapFetchStore::DEFAULT_QUARTER_CAP_CENTS,
        bool $coreOnly = false,
        ?int $docketId = null,
        bool $prayOnCap = true,
        bool $poll = true,
        bool $download = true,
        ?string $quarter = null,
    ): array {
        $q = $quarter ?? RecapFetchStore::currentQuarter();
        $resetsAt = RecapFetchStore::nextQuarterResetDate($q);

        if ($live && $this->credentials === null) {
            throw new RuntimeException(
                'PACER credentials missing (PACER_USERNAME / PACER_PASSWORD). Load ~/.ssh/pacer-gov.pass before --live.'
            );
        }

        $pollStats = ($poll && $live)
            ? $this->pollPending(max(20, $limit), dryRun: false, download: $download)
            : ['polled' => 0, 'completed' => 0, 'downloaded' => 0, 'failed' => 0, 'still_open' => 0, 'auth_error' => false, 'rate_limited' => false, 'errors' => []];

        $stats = [
            'mode' => $live ? 'live' : 'dry-run',
            'quarter' => $q,
            'quarter_resets_at' => $resetsAt,
            'quarter_cap_cents' => $quarterCapCents,
            'quarter_spent_cents' => $this->store->quarterSpentCents($q),
            'cap_status' => 'OPEN',
            'considered' => 0,
            'would_fetch' => 0,
            'would_pray' => 0,
            'submitted' => 0,
            'fetched' => 0,
            'polled' => $pollStats['polled'],
            'completed' => $pollStats['completed'],
            'downloaded' => $pollStats['downloaded'],
            'failed' => $pollStats['failed'],
            'still_open' => $pollStats['still_open'],
            'prayed' => 0,
            'skipped_budget' => 0,
            'skipped_quarter_cap' => 0,
            'skipped_transcript' => 0,
            'auth_error' => $pollStats['auth_error'],
            'rate_limited' => $pollStats['rate_limited'],
            'errors' => count($pollStats['errors']),
            'error_messages' => $pollStats['errors'],
            'submitted_items' => [],
        ];

        if ($stats['auth_error'] || $stats['rate_limited']) {
            $stats['cap_status'] = $stats['quarter_spent_cents'] >= $quarterCapCents ? 'CAPPED' : 'OPEN';

            return $stats;
        }

        $rows = $this->candidates($limit, $docketId, $coreOnly);
        $stats['considered'] = count($rows);
        $submittedToday = 0;
        /** @var array<int, true> $prayedThisRun */
        $prayedThisRun = [];

        foreach ($rows as $row) {
            $docId = (int) $row['cl_document_id'];
            $dkId = (int) ($row['cl_docket_id'] ?? 0);
            $pages = $row['_page_count'] ?? null;
            $isFree = (bool) ($row['_is_free'] ?? false);
            $isTranscript = (bool) ($row['_is_transcript'] ?? false);

            if ($isTranscript) {
                $stats['skipped_transcript']++;
                if ($prayOnCap) {
                    $prayedThisRun[$docId] = true;
                    $this->maybePray($docId, $dkId, 'transcript_uncapped', $live, $stats);
                }
                if ($stats['rate_limited']) {
                    break;
                }
                continue;
            }

            $estCents = RecapFetchStore::estimateCostCents($pages, $isFree);
            if (!$this->store->canAfford($estCents, $quarterCapCents, $q)) {
                $stats['skipped_quarter_cap']++;
                $stats['cap_status'] = 'CAPPED';
                if ($prayOnCap) {
                    $prayedThisRun[$docId] = true;
                    $this->maybePray($docId, $dkId, 'quarter_budget_cap', $live, $stats);
                }
                if ($stats['rate_limited']) {
                    break;
                }
                continue;
            }

            if ($submittedToday >= $budget) {
                $stats['skipped_budget']++;
                continue;
            }

            $stats['would_fetch']++;
            if (!$live) {
                $submittedToday++;
                continue;
            }

            $payload = array_merge([
                'request_type' => self::REQUEST_TYPE_PDF,
                'recap_document' => $docId,
            ], $this->credentials->toPayload());

            try {
                $resp = $this->gateway->requestFetch($payload);
                $fetchId = (int) ($resp['id'] ?? 0);
                $clStatus = (int) ($resp['status'] ?? 1);
                $msg = isset($resp['message']) ? (string) $resp['message'] : '';
                if ($fetchId > 0) {
                    $this->store->recordSubmission($fetchId, $docId, $dkId, $pages, $estCents, $clStatus, $msg, $q);
                }
                $this->setDocDownloadStatus($docId, 'fetch_requested', null);
                $submittedToday++;
                $stats['submitted']++;
                $stats['fetched']++;
                $stats['submitted_items'][] = [
                    'cl_document_id' => $docId,
                    'cl_docket_id' => $dkId,
                    'cl_fetch_id' => $fetchId,
                    'estimated_cost_cents' => $estCents,
                    'cl_status' => $clStatus,
                ];
            } catch (AuthenticationException $e) {
                $stats['auth_error'] = true;
                $stats['errors']++;
                $stats['error_messages'][] = "doc #{$docId}: PACER_AUTH_ERROR " . $e->getMessage();
                break;
            } catch (RateLimitException $e) {
                $stats['rate_limited'] = true;
                $stats['errors']++;
                $stats['error_messages'][] = "doc #{$docId}: rate_limited";
                break;
            } catch (\Throwable $e) {
                $code = CourtListenerMatchFailureStore::extractHttpStatus($e->getMessage(), (int) $e->getCode());
                if (PacerCredentials::isAuthErrorMessage($e->getMessage(), $code)) {
                    $stats['auth_error'] = true;
                    $stats['errors']++;
                    $stats['error_messages'][] = "doc #{$docId}: PACER_AUTH_ERROR " . $e->getMessage();
                    break;
                }
                $stats['errors']++;
                $stats['error_messages'][] = "doc #{$docId}: " . $e->getMessage();
            }
        }

        $stats['quarter_spent_cents'] = $this->store->quarterSpentCents($q);
        if ($stats['quarter_spent_cents'] >= $quarterCapCents
            || !$this->store->canAfford(RecapFetchStore::DEFAULT_ESTIMATE_CENTS, $quarterCapCents, $q)) {
            $stats['cap_status'] = 'CAPPED';
        }

        // Back-fill free prayers for unprayed docs when capped so docs past the initial $limit window
        // (or added mid-quarter) are never starved behind already-prayed rows.
        if ($prayOnCap && $stats['cap_status'] === 'CAPPED' && !$stats['auth_error'] && !$stats['rate_limited']) {
            $backfillLimit = max(0, $limit - ($stats['prayed'] + $stats['would_pray']));
            if ($backfillLimit > 0) {
                foreach ($this->candidates($backfillLimit, $docketId, $coreOnly, excludePrayed: true) as $row) {
                    $docId = (int) $row['cl_document_id'];
                    if (isset($prayedThisRun[$docId])) {
                        continue;
                    }
                    $dkId = (int) ($row['cl_docket_id'] ?? 0);
                    $isTranscript = (bool) ($row['_is_transcript'] ?? false);
                    if ($isTranscript) {
                        $prayedThisRun[$docId] = true;
                        $this->maybePray($docId, $dkId, 'transcript_uncapped', $live, $stats);
                    } else {
                        $estCents = RecapFetchStore::estimateCostCents(
                            $row['_page_count'] ?? null,
                            (bool) ($row['_is_free'] ?? false)
                        );
                        if (!$this->store->canAfford($estCents, $quarterCapCents, $q)) {
                            $prayedThisRun[$docId] = true;
                            $this->maybePray($docId, $dkId, 'quarter_budget_cap', $live, $stats);
                        }
                    }
                    if ($stats['rate_limited']) {
                        break;
                    }
                }
            }
        }

        return $stats;
    }

    /**
     * @param array<string, mixed> $stats
     */
    public static function formatSummary(array $stats): string
    {
        return sprintf(
            'submitted=%d completed=%d downloaded=%d failed=%d prayed=%d quarter_spent=%s/%s cap=%s',
            (int) ($stats['submitted'] ?? 0),
            (int) ($stats['completed'] ?? 0),
            (int) ($stats['downloaded'] ?? 0),
            (int) ($stats['failed'] ?? 0),
            (int) ($stats['prayed'] ?? 0),
            RecapFetchStore::formatDollars((int) ($stats['quarter_spent_cents'] ?? 0)),
            RecapFetchStore::formatDollars((int) ($stats['quarter_cap_cents'] ?? RecapFetchStore::DEFAULT_QUARTER_CAP_CENTS)),
            (string) ($stats['cap_status'] ?? 'OPEN')
        );
    }

    /**
     * @param array<string, mixed> $stats
     */
    private function maybePray(int $docId, int $docketId, string $reason, bool $live, array &$stats): void
    {
        if ($this->store->hasPrayer($docId)) {
            return;
        }
        if (!$live) {
            $stats['would_pray']++;

            return;
        }
        try {
            $resp = $this->gateway->createPrayer($docId);
            $pid = isset($resp['id']) && is_numeric($resp['id']) ? (int) $resp['id'] : null;
            $this->store->recordPrayer($docId, $pid, $docketId, RecapFetchStore::PRAYER_WAITING, $reason);
            $stats['prayed']++;
        } catch (RateLimitException) {
            $stats['rate_limited'] = true;
            $stats['errors']++;
            $stats['error_messages'][] = "prayer doc #{$docId}: rate_limited";
        } catch (\Throwable $e) {
            $this->store->recordPrayer($docId, null, $docketId, RecapFetchStore::PRAYER_ERROR, $reason);
            $stats['errors']++;
            $stats['error_messages'][] = "prayer doc #{$docId}: " . $e->getMessage();
        }
    }

    private function refreshAndDownloadDoc(int $docId, int $docketId, bool $download): bool
    {
        $row = [];
        try {
            $row = $this->gateway->getRecapDocument($docId);
        } catch (\Throwable) {
            return false;
        }
        if ($row === []) {
            return false;
        }
        $pages = isset($row['page_count']) && is_numeric($row['page_count']) && (int) $row['page_count'] > 0
            ? (int) $row['page_count']
            : null;
        $isFree = ($row['is_free_on_pacer'] ?? false) === true;
        $this->store->reconcileActualCost($docId, $pages, $isFree);

        if ($this->ingestor !== null && $this->docStore !== null) {
            $mapped = $this->ingestor->mapRecapRow($row, $docketId);
            if ($mapped !== null) {
                $this->docStore->upsertDocument($mapped);
            }
        }
        $this->setDocDownloadStatus($docId, 'none', null);

        $downloaded = false;
        if ($download && $this->downloader !== null) {
            $res = $this->downloader->downloadOne($docId, dryRun: false);
            $downloaded = ($res['status'] ?? '') === DocumentDownloader::STATUS_DONE;
        }
        if ($docketId > 0) {
            $this->pending->syncAfterDownload($docketId);
        }

        return $downloaded;
    }

    private function setDocDownloadStatus(int $docId, string $status, ?string $error): void
    {
        $upd = $this->pdo->prepare(
            'UPDATE courtlistener_documents
             SET download_status = :st,
                 last_download_error = :err,
                 updated_at = :u
             WHERE cl_document_id = :id'
        );
        $upd->execute([
            ':st' => $status,
            ':err' => $error,
            ':u' => gmdate('c'),
            ':id' => $docId,
        ]);
    }
}
