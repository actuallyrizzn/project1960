<?php
declare(strict_types=1);

namespace Project1960;

use PDO;

/**
 * Worklist of matched CourtListener dockets whose documents are not yet freely
 * available on RECAP (PACER-only or unharvested). Drives daily bounded rechecks.
 */
final class PendingDocumentStore
{
    public const STATUS_PENDING = 'pending_download';
    public const STATUS_AVAILABLE = 'available';
    public const STATUS_DOWNLOADED = 'downloaded';
    public const STATUS_UNAVAILABLE_PERMANENT = 'unavailable_permanent';

    public const DEFAULT_MAX_CHECKS = 90;
    public const DEFAULT_MAX_ERRORS = 3;

    public function __construct(private PDO $pdo)
    {
    }

    /**
     * Add a docket to the pending worklist if not already tracked.
     * Never resurrects an unavailable_permanent or downloaded row unless $forceReopen is true.
     */
    public function enqueue(
        int $clDocketId,
        ?string $caseId = null,
        string $wantedDocs = 'all',
        bool $forceReopen = false,
    ): bool {
        if ($clDocketId <= 0) {
            throw new \InvalidArgumentException('cl_docket_id must be positive');
        }
        $wantedDocs = trim($wantedDocs) !== '' ? trim($wantedDocs) : 'all';
        $caseId = $caseId !== null && trim($caseId) !== '' ? trim($caseId) : null;
        $now = gmdate('c');

        $existing = $this->get($clDocketId);
        if ($existing === null) {
            $stmt = $this->pdo->prepare(
                'INSERT INTO cl_pending_documents (
                    cl_docket_id, case_id, wanted_docs, status, added_at, updated_at
                 ) VALUES (:docket, :case_id, :wanted, :status, :added, :updated)'
            );
            $stmt->bindValue(':docket', $clDocketId, PDO::PARAM_INT);
            $stmt->bindValue(':case_id', $caseId, $caseId === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
            $stmt->bindValue(':wanted', $wantedDocs);
            $stmt->bindValue(':status', self::STATUS_PENDING);
            $stmt->bindValue(':added', $now);
            $stmt->bindValue(':updated', $now);
            $stmt->execute();

            return true;
        }

        $status = (string) ($existing['status'] ?? '');
        if (!$forceReopen && in_array($status, [self::STATUS_UNAVAILABLE_PERMANENT, self::STATUS_DOWNLOADED], true)) {
            return false;
        }

        $nextStatus = $forceReopen ? self::STATUS_PENDING : $status;
        $stmt = $this->pdo->prepare(
            'UPDATE cl_pending_documents
             SET case_id = COALESCE(:case_id, case_id),
                 wanted_docs = CASE WHEN wanted_docs = \'all\' THEN wanted_docs ELSE :wanted END,
                 status = :status,
                 updated_at = :updated
             WHERE cl_docket_id = :docket'
        );
        $stmt->bindValue(':case_id', $caseId, $caseId === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
        $stmt->bindValue(':wanted', $wantedDocs);
        $stmt->bindValue(':status', $nextStatus);
        $stmt->bindValue(':updated', $now);
        $stmt->bindValue(':docket', $clDocketId, PDO::PARAM_INT);
        $stmt->execute();

        return $forceReopen && $status !== self::STATUS_PENDING;
    }

    /**
     * Populate worklist from existing linked dockets that have no positive RECAP docs yet
     * or still have PACER-only (no free filepath_or_url / skipped_pacer) docs.
     */
    public function backfillFromExisting(): int
    {
        $now = gmdate('c');
        $sql = "INSERT OR IGNORE INTO cl_pending_documents (
                    cl_docket_id, case_id, wanted_docs, status, added_at, updated_at
                )
                SELECT l.cl_docket_id,
                       MIN(l.case_id) AS case_id,
                       'all' AS wanted_docs,
                       'pending_download' AS status,
                       :now_added AS added_at,
                       :now_updated AS updated_at
                FROM case_courtlistener_links l
                LEFT JOIN cl_pending_documents p ON p.cl_docket_id = l.cl_docket_id
                WHERE p.cl_docket_id IS NULL
                  AND l.cl_docket_id > 0
                  AND (
                    NOT EXISTS (
                        SELECT 1 FROM courtlistener_documents d
                        WHERE d.cl_docket_id = l.cl_docket_id AND d.cl_document_id > 0
                    )
                    OR EXISTS (
                        SELECT 1 FROM courtlistener_documents d
                        WHERE d.cl_docket_id = l.cl_docket_id
                          AND d.cl_document_id > 0
                          AND (
                              d.filepath_or_url IS NULL
                              OR d.filepath_or_url = ''
                              OR d.download_status = 'skipped_pacer'
                          )
                    )
                  )
                GROUP BY l.cl_docket_id";
        $stmt = $this->pdo->prepare($sql);
        $stmt->bindValue(':now_added', $now);
        $stmt->bindValue(':now_updated', $now);
        $stmt->execute();

        return $stmt->rowCount();
    }

    /**
     * Return pending_download rows eligible for recheck (never checked, or older than $minAgeHours).
     *
     * @return list<array<string, mixed>>
     */
    public function dueForRecheck(int $limit, int $minAgeHours = 20): array
    {
        $cutoff = gmdate('c', time() - max(0, $minAgeHours) * 3600);
        $stmt = $this->pdo->prepare(
            "SELECT *
             FROM cl_pending_documents
             WHERE status = 'pending_download'
               AND (last_checked_at IS NULL OR last_checked_at <= :cutoff)
             ORDER BY CASE WHEN last_checked_at IS NULL THEN 0 ELSE 1 END ASC,
                      last_checked_at ASC,
                      check_count ASC,
                      id ASC
             LIMIT :lim"
        );
        $stmt->bindValue(':cutoff', $cutoff);
        $stmt->bindValue(':lim', max(1, $limit), PDO::PARAM_INT);
        $stmt->execute();

        return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }

    /** @return array<string, mixed>|null */
    public function get(int $clDocketId): ?array
    {
        $stmt = $this->pdo->prepare(
            'SELECT * FROM cl_pending_documents WHERE cl_docket_id = :docket'
        );
        $stmt->bindValue(':docket', $clDocketId, PDO::PARAM_INT);
        $stmt->execute();
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row === false ? null : $row;
    }

    /**
     * Record a completed availability check. Returns the resulting status.
     */
    public function markChecked(
        int $clDocketId,
        bool $hasAvailable,
        int $maxChecks = self::DEFAULT_MAX_CHECKS,
    ): string {
        $existing = $this->get($clDocketId);
        if ($existing === null) {
            $this->enqueue($clDocketId);
            $existing = $this->get($clDocketId);
        }
        $nextCount = ((int) ($existing['check_count'] ?? 0)) + 1;
        $maxChecks = max(1, $maxChecks);
        if ($hasAvailable) {
            $status = self::STATUS_AVAILABLE;
        } elseif ($nextCount >= $maxChecks) {
            $status = self::STATUS_UNAVAILABLE_PERMANENT;
        } else {
            $status = self::STATUS_PENDING;
        }
        $now = gmdate('c');
        $stmt = $this->pdo->prepare(
            'UPDATE cl_pending_documents
             SET status = :status,
                 check_count = :cnt,
                 consecutive_errors = 0,
                 last_error = NULL,
                 last_checked_at = :now_checked,
                 updated_at = :now_updated
             WHERE cl_docket_id = :docket'
        );
        $stmt->bindValue(':status', $status);
        $stmt->bindValue(':cnt', $nextCount, PDO::PARAM_INT);
        $stmt->bindValue(':now_checked', $now);
        $stmt->bindValue(':now_updated', $now);
        $stmt->bindValue(':docket', $clDocketId, PDO::PARAM_INT);
        $stmt->execute();

        return $status;
    }

    /**
     * Record a recheck error. Permanent-class errors (e.g. HTTP 400/404) quarantine the
     * row as unavailable_permanent after $maxErrors consecutive failures.
     */
    public function markError(
        int $clDocketId,
        string $error,
        bool $permanentClass = false,
        int $maxErrors = self::DEFAULT_MAX_ERRORS,
    ): string {
        $existing = $this->get($clDocketId);
        if ($existing === null) {
            $this->enqueue($clDocketId);
            $existing = $this->get($clDocketId);
        }
        $errCount = ((int) ($existing['consecutive_errors'] ?? 0)) + 1;
        $checkCount = ((int) ($existing['check_count'] ?? 0)) + 1;
        $maxErrors = max(1, $maxErrors);
        $status = ($permanentClass && $errCount >= $maxErrors)
            ? self::STATUS_UNAVAILABLE_PERMANENT
            : (string) ($existing['status'] ?? self::STATUS_PENDING);
        $now = gmdate('c');
        $stmt = $this->pdo->prepare(
            'UPDATE cl_pending_documents
             SET status = :status,
                 check_count = :cc,
                 consecutive_errors = :ec,
                 last_error = :err,
                 last_checked_at = :now_checked,
                 updated_at = :now_updated
             WHERE cl_docket_id = :docket'
        );
        $stmt->bindValue(':status', $status);
        $stmt->bindValue(':cc', $checkCount, PDO::PARAM_INT);
        $stmt->bindValue(':ec', $errCount, PDO::PARAM_INT);
        $stmt->bindValue(':err', mb_substr(trim($error), 0, 500));
        $stmt->bindValue(':now_checked', $now);
        $stmt->bindValue(':now_updated', $now);
        $stmt->bindValue(':docket', $clDocketId, PDO::PARAM_INT);
        $stmt->execute();

        return $status;
    }

    public function markDownloaded(int $clDocketId): void
    {
        $stmt = $this->pdo->prepare(
            'UPDATE cl_pending_documents
             SET status = :status, updated_at = :updated
             WHERE cl_docket_id = :docket'
        );
        $stmt->bindValue(':status', self::STATUS_DOWNLOADED);
        $stmt->bindValue(':updated', gmdate('c'));
        $stmt->bindValue(':docket', $clDocketId, PDO::PARAM_INT);
        $stmt->execute();
    }

    /**
     * Reconcile worklist status after attempting downloads for a docket.
     */
    public function syncAfterDownload(int $clDocketId, int $maxChecks = self::DEFAULT_MAX_CHECKS): string
    {
        $existing = $this->get($clDocketId);
        if ($existing === null) {
            return self::STATUS_DOWNLOADED;
        }
        $stmt = $this->pdo->prepare(
            "SELECT
                SUM(CASE WHEN cl_document_id > 0 AND download_status = 'done' THEN 1 ELSE 0 END) AS done_cnt,
                SUM(CASE WHEN cl_document_id > 0
                          AND filepath_or_url IS NOT NULL AND filepath_or_url != ''
                          AND (download_status IS NULL OR download_status IN ('none', 'failed'))
                          AND COALESCE(download_attempts, 0) < 3
                         THEN 1 ELSE 0 END) AS ready_cnt,
                SUM(CASE WHEN cl_document_id > 0
                          AND (filepath_or_url IS NULL OR filepath_or_url = '' OR download_status = 'skipped_pacer')
                         THEN 1 ELSE 0 END) AS pacer_cnt
             FROM courtlistener_documents
             WHERE cl_docket_id = :docket"
        );
        $stmt->bindValue(':docket', $clDocketId, PDO::PARAM_INT);
        $stmt->execute();
        $row = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];
        $done = (int) ($row['done_cnt'] ?? 0);
        $ready = (int) ($row['ready_cnt'] ?? 0);
        $pacer = (int) ($row['pacer_cnt'] ?? 0);

        if ($ready > 0) {
            $next = self::STATUS_AVAILABLE;
        } elseif ($pacer > 0) {
            $checks = (int) ($existing['check_count'] ?? 0);
            $next = $checks >= max(1, $maxChecks)
                ? self::STATUS_UNAVAILABLE_PERMANENT
                : self::STATUS_PENDING;
        } elseif ($done > 0) {
            $next = self::STATUS_DOWNLOADED;
        } else {
            $next = (string) ($existing['status'] ?? self::STATUS_PENDING);
        }

        if ($next !== (string) ($existing['status'] ?? '')) {
            $upd = $this->pdo->prepare(
                'UPDATE cl_pending_documents SET status = :st, updated_at = :u WHERE cl_docket_id = :docket'
            );
            $upd->bindValue(':st', $next);
            $upd->bindValue(':u', gmdate('c'));
            $upd->bindValue(':docket', $clDocketId, PDO::PARAM_INT);
            $upd->execute();
        }

        return $next;
    }

    /** @return array<string, int> */
    public function counts(): array
    {
        $out = [
            self::STATUS_PENDING => 0,
            self::STATUS_AVAILABLE => 0,
            self::STATUS_DOWNLOADED => 0,
            self::STATUS_UNAVAILABLE_PERMANENT => 0,
        ];
        $rows = $this->pdo->query(
            'SELECT status, COUNT(*) AS cnt FROM cl_pending_documents GROUP BY status'
        )->fetchAll(PDO::FETCH_ASSOC) ?: [];
        foreach ($rows as $r) {
            $st = (string) ($r['status'] ?? '');
            if (array_key_exists($st, $out)) {
                $out[$st] = (int) ($r['cnt'] ?? 0);
            }
        }

        return $out;
    }
}
