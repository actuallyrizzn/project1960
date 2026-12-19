<?php
declare(strict_types=1);

namespace Project1960;

use DateTimeImmutable;
use DateTimeZone;
use PDO;
use Project1960\CourtListener\PacerCredentials;

/**
 * Quarterly PACER spend ledger, async recap-fetch request tracker, and prayers tracker (CL-I6).
 *
 * PACER Electronic Public Access Fee Schedule uses calendar quarters:
 * Q1 Jan 1–Mar 31, Q2 Apr 1–Jun 30, Q3 Jul 1–Sep 30, Q4 Oct 1–Dec 31.
 * Default cap is $28.00 (2800 cents) — a $2.00 buffer below the $30.00/quarter waiver cliff.
 */
final class RecapFetchStore
{
    public const STATUS_QUEUED = 'queued';
    public const STATUS_PROCESSING = 'processing';
    public const STATUS_SUCCEEDED = 'succeeded';
    public const STATUS_FAILED = 'failed';
    public const STATUS_AUTH_ERROR = 'auth_error';

    public const PRAYER_WAITING = 'waiting';
    public const PRAYER_GRANTED = 'granted';
    public const PRAYER_ERROR = 'error';

    public const DEFAULT_QUARTER_CAP_CENTS = 2800;
    public const CENTS_PER_PAGE = 10;
    public const MAX_DOC_COST_CENTS = 300;
    public const DEFAULT_ESTIMATE_CENTS = 300;
    public const MAX_FAILED_ATTEMPTS_PER_DOC = 2;

    /** CL recap-fetch status codes that indicate permanent failure (validity / missing metadata). */
    public const PERMANENT_CL_CODES = [6, 7];

    public function __construct(private readonly PDO $pdo)
    {
    }

    public static function currentQuarter(?DateTimeImmutable $now = null): string
    {
        $dt = ($now ?? new DateTimeImmutable('now', new DateTimeZone('UTC')))
            ->setTimezone(new DateTimeZone('UTC'));
        $q = (int) ceil(((int) $dt->format('n')) / 3);

        return sprintf('%s-Q%d', $dt->format('Y'), $q);
    }

    public static function nextQuarterResetDate(?string $quarter = null): string
    {
        $qStr = $quarter ?? self::currentQuarter();
        if (preg_match('/^(\d{4})-Q([1-4])$/', $qStr, $m)) {
            $year = (int) $m[1];
            $q = (int) $m[2];
        } else {
            return self::nextQuarterResetDate(self::currentQuarter());
        }
        $nextQ = $q === 4 ? 1 : $q + 1;
        $nextYear = $q === 4 ? $year + 1 : $year;
        $month = (($nextQ - 1) * 3) + 1;

        return sprintf('%04d-%02d-01', $nextYear, $month);
    }

    public static function estimateCostCents(?int $pageCount, bool $isFreeOnPacer = false): int
    {
        if ($isFreeOnPacer) {
            return 0;
        }
        if ($pageCount === null || $pageCount <= 0) {
            return self::DEFAULT_ESTIMATE_CENTS;
        }

        return min(self::MAX_DOC_COST_CENTS, $pageCount * self::CENTS_PER_PAGE);
    }

    public static function formatDollars(int $cents): string
    {
        return sprintf('$%.2f', $cents / 100);
    }

    public static function mapClStatus(int $clStatusCode, string $message = ''): string
    {
        if (PacerCredentials::isAuthErrorMessage($message)) {
            return self::STATUS_AUTH_ERROR;
        }

        return match ($clStatusCode) {
            1 => self::STATUS_QUEUED,
            4, 5 => self::STATUS_PROCESSING,
            2 => self::STATUS_SUCCEEDED,
            default => self::STATUS_FAILED,
        };
    }

    /**
     * Sum of estimated (while in-flight) or actual (once resolved) spend for the quarter.
     */
    public function quarterSpentCents(?string $quarter = null): int
    {
        $q = $quarter ?? self::currentQuarter();
        $stmt = $this->pdo->prepare(
            "SELECT COALESCE(SUM(COALESCE(actual_cost_cents, estimated_cost_cents)), 0)
             FROM cl_recap_fetches
             WHERE quarter = :q
               AND (
                   status IN ('queued', 'processing', 'succeeded')
                   OR (status = 'failed' AND actual_cost_cents IS NOT NULL)
               )"
        );
        $stmt->execute([':q' => $q]);

        return (int) $stmt->fetchColumn();
    }

    public function canAfford(
        int $estimatedCents,
        int $capCents = self::DEFAULT_QUARTER_CAP_CENTS,
        ?string $quarter = null,
    ): bool {
        if ($estimatedCents <= 0) {
            return true;
        }
        $spent = $this->quarterSpentCents($quarter);

        return ($spent + $estimatedCents) <= $capCents;
    }

    public function recordSubmission(
        int $clFetchId,
        int $clDocumentId,
        int $clDocketId,
        ?int $estimatedPages,
        int $estimatedCostCents,
        int $clStatusCode = 1,
        ?string $message = null,
        ?string $quarter = null,
    ): void {
        $now = gmdate('c');
        $q = $quarter ?? self::currentQuarter();
        $status = self::mapClStatus($clStatusCode, (string) $message);
        $stmt = $this->pdo->prepare(
            'INSERT INTO cl_recap_fetches (
                cl_fetch_id, cl_document_id, cl_docket_id, quarter, request_type,
                status, cl_status_code, estimated_pages, estimated_cost_cents,
                message, submitted_at, updated_at
             ) VALUES (
                :fid, :did, :dkid, :q, 2,
                :st, :code, :ep, :ec,
                :msg, :sub, :upd
             )
             ON CONFLICT(cl_fetch_id) DO UPDATE SET
                status = excluded.status,
                cl_status_code = excluded.cl_status_code,
                message = COALESCE(excluded.message, cl_recap_fetches.message),
                updated_at = excluded.updated_at'
        );
        $stmt->execute([
            ':fid' => $clFetchId,
            ':did' => $clDocumentId,
            ':dkid' => $clDocketId,
            ':q' => $q,
            ':st' => $status,
            ':code' => $clStatusCode,
            ':ep' => $estimatedPages,
            ':ec' => max(0, $estimatedCostCents),
            ':msg' => $message,
            ':sub' => $now,
            ':upd' => $now,
        ]);
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function openFetches(int $limit = 50): array
    {
        $stmt = $this->pdo->prepare(
            "SELECT * FROM cl_recap_fetches
             WHERE status IN ('queued', 'processing')
             ORDER BY submitted_at ASC, id ASC
             LIMIT :lim"
        );
        $stmt->bindValue(':lim', max(1, $limit), PDO::PARAM_INT);
        $stmt->execute();

        return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }

    public function getByFetchId(int $clFetchId): ?array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM cl_recap_fetches WHERE cl_fetch_id = :fid LIMIT 1');
        $stmt->execute([':fid' => $clFetchId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : null;
    }

    public function shouldSkipDocument(int $clDocumentId): bool
    {
        $stmt = $this->pdo->prepare(
            "SELECT
                SUM(CASE WHEN status IN ('queued', 'processing', 'succeeded') THEN 1 ELSE 0 END) AS active_or_done,
                SUM(CASE WHEN status = 'failed' AND cl_status_code IN (6, 7) THEN 1 ELSE 0 END) AS perm_fail,
                SUM(CASE WHEN status = 'failed' THEN 1 ELSE 0 END) AS total_fail
             FROM cl_recap_fetches
             WHERE cl_document_id = :did"
        );
        $stmt->execute([':did' => $clDocumentId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];

        if ((int) ($row['active_or_done'] ?? 0) > 0) {
            return true;
        }
        if ((int) ($row['perm_fail'] ?? 0) > 0) {
            return true;
        }

        return (int) ($row['total_fail'] ?? 0) >= self::MAX_FAILED_ATTEMPTS_PER_DOC;
    }

    public function updatePollResult(
        int $clFetchId,
        int $clStatusCode,
        ?string $message = null,
        ?int $actualPages = null,
        ?int $actualCostCents = null,
    ): string {
        $status = self::mapClStatus($clStatusCode, (string) $message);
        $now = gmdate('c');
        $completedAt = in_array($status, [self::STATUS_SUCCEEDED, self::STATUS_FAILED, self::STATUS_AUTH_ERROR], true)
            ? $now
            : null;
        if ($actualCostCents === null && in_array($status, [self::STATUS_FAILED, self::STATUS_AUTH_ERROR], true)) {
            $actualCostCents = 0;
        }

        $stmt = $this->pdo->prepare(
            'UPDATE cl_recap_fetches
             SET status = :st,
                 cl_status_code = :code,
                 message = :msg,
                 actual_pages = COALESCE(:ap, actual_pages),
                 actual_cost_cents = COALESCE(:ac, actual_cost_cents),
                 last_polled_at = :polled,
                 completed_at = COALESCE(:comp, completed_at),
                 updated_at = :upd
             WHERE cl_fetch_id = :fid'
        );
        $stmt->execute([
            ':st' => $status,
            ':code' => $clStatusCode,
            ':msg' => $message,
            ':ap' => $actualPages,
            ':ac' => $actualCostCents,
            ':polled' => $now,
            ':comp' => $completedAt,
            ':upd' => $now,
            ':fid' => $clFetchId,
        ]);

        return $status;
    }

    public function reconcileActualCost(int $clDocumentId, ?int $pageCount, bool $isFreeOnPacer = false): void
    {
        if (!$isFreeOnPacer && ($pageCount === null || $pageCount <= 0)) {
            return;
        }
        $actual = self::estimateCostCents($pageCount, $isFreeOnPacer);
        $stmt = $this->pdo->prepare(
            "UPDATE cl_recap_fetches
             SET actual_pages = :ap,
                 actual_cost_cents = :ac,
                 updated_at = :upd
             WHERE cl_document_id = :did
               AND status = 'succeeded'"
        );
        $stmt->execute([
            ':ap' => $pageCount,
            ':ac' => $actual,
            ':upd' => gmdate('c'),
            ':did' => $clDocumentId,
        ]);
    }

    public function hasPrayer(int $clDocumentId): bool
    {
        $stmt = $this->pdo->prepare('SELECT 1 FROM cl_prayers WHERE cl_document_id = :did LIMIT 1');
        $stmt->execute([':did' => $clDocumentId]);

        return $stmt->fetchColumn() !== false;
    }

    public function recordPrayer(
        int $clDocumentId,
        ?int $clPrayerId,
        int $clDocketId,
        string $status = self::PRAYER_WAITING,
        ?string $reason = null,
    ): void {
        $now = gmdate('c');
        $stmt = $this->pdo->prepare(
            'INSERT INTO cl_prayers (
                cl_document_id, cl_prayer_id, cl_docket_id, status, reason, created_at, updated_at
             ) VALUES (:did, :pid, :dkid, :st, :rsn, :crt, :upd)
             ON CONFLICT(cl_document_id) DO UPDATE SET
                cl_prayer_id = COALESCE(excluded.cl_prayer_id, cl_prayers.cl_prayer_id),
                status = excluded.status,
                reason = COALESCE(excluded.reason, cl_prayers.reason),
                updated_at = excluded.updated_at'
        );
        $stmt->execute([
            ':did' => $clDocumentId,
            ':pid' => $clPrayerId,
            ':dkid' => $clDocketId,
            ':st' => $status,
            ':rsn' => $reason,
            ':crt' => $now,
            ':upd' => $now,
        ]);
    }
}
