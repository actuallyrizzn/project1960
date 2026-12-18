<?php
declare(strict_types=1);

namespace Project1960;

use PDO;

/**
 * Tracks consecutive CourtListener matcher failures per seed and quarantines
 * seeds that repeatedly fail with the same HTTP 400 (prevents infinite hourly loops).
 */
final class CourtListenerMatchFailureStore
{
    public const DEFAULT_MAX_CONSECUTIVE_400 = 3;
    public const QUARANTINE_REASON = 'quarantined_http_400';

    public function __construct(private PDO $pdo)
    {
    }

    /**
     * Extract an HTTP status code (400-599) from an exception code or message.
     */
    public static function extractHttpStatus(string $message, int $code = 0): ?int
    {
        if ($code >= 400 && $code <= 599) {
            return $code;
        }
        if (preg_match('/\b(?:Client|Server)\s+error\s+(\d{3})\b/i', $message, $m)) {
            $n = (int) $m[1];
            if ($n >= 400 && $n <= 599) {
                return $n;
            }
        }
        if (preg_match('/\bHTTP[\s\/]*(\d{3})\b/i', $message, $m)) {
            $n = (int) $m[1];
            if ($n >= 400 && $n <= 599) {
                return $n;
            }
        }

        return null;
    }

    /**
     * Record a matcher failure. Consecutive identical HTTP 400 errors increment
     * error_count and quarantine once error_count >= $maxFailures.
     *
     * @return array{count: int, status_code: ?int, quarantined: bool, newly_quarantined: bool}
     */
    public function recordFailure(
        string $caseId,
        string $errorMessage,
        int $errorCode = 0,
        int $maxFailures = self::DEFAULT_MAX_CONSECUTIVE_400,
    ): array {
        $caseId = trim($caseId);
        if ($caseId === '') {
            throw new \InvalidArgumentException('case_id required');
        }
        $maxFailures = max(1, $maxFailures);
        $statusCode = self::extractHttpStatus($errorMessage, $errorCode);
        $normalized = mb_substr(trim(preg_replace('/\s+/', ' ', $errorMessage) ?? $errorMessage), 0, 500);
        $now = gmdate('c');

        $existing = $this->get($caseId);
        $wasQuarantined = $existing !== null && !empty($existing['quarantined_at']);
        $sameError = $existing !== null
            && ($existing['last_status_code'] === null ? null : (int) $existing['last_status_code']) === $statusCode
            && (string) ($existing['last_error'] ?? '') === $normalized;

        $count = $sameError ? ((int) ($existing['error_count'] ?? 0) + 1) : 1;
        $firstFailed = ($existing !== null && $sameError && !empty($existing['first_failed_at']))
            ? (string) $existing['first_failed_at']
            : $now;

        $quarantinedAt = $wasQuarantined ? (string) $existing['quarantined_at'] : null;
        $newlyQuarantined = false;
        if (!$wasQuarantined && $statusCode === 400 && $count >= $maxFailures) {
            $quarantinedAt = $now;
            $newlyQuarantined = true;
        }

        $stmt = $this->pdo->prepare(
            'INSERT INTO cl_match_failures (
                case_id, error_count, last_status_code, last_error,
                first_failed_at, last_failed_at, quarantined_at
             ) VALUES (
                :id, :cnt, :code, :err, :first, :last, :q
             )
             ON CONFLICT(case_id) DO UPDATE SET
                error_count = excluded.error_count,
                last_status_code = excluded.last_status_code,
                last_error = excluded.last_error,
                first_failed_at = excluded.first_failed_at,
                last_failed_at = excluded.last_failed_at,
                quarantined_at = excluded.quarantined_at'
        );
        $stmt->bindValue(':id', $caseId);
        $stmt->bindValue(':cnt', $count, PDO::PARAM_INT);
        if ($statusCode === null) {
            $stmt->bindValue(':code', null, PDO::PARAM_NULL);
        } else {
            $stmt->bindValue(':code', $statusCode, PDO::PARAM_INT);
        }
        $stmt->bindValue(':err', $normalized);
        $stmt->bindValue(':first', $firstFailed);
        $stmt->bindValue(':last', $now);
        if ($quarantinedAt === null) {
            $stmt->bindValue(':q', null, PDO::PARAM_NULL);
        } else {
            $stmt->bindValue(':q', $quarantinedAt);
        }
        $stmt->execute();

        return [
            'count' => $count,
            'status_code' => $statusCode,
            'quarantined' => $quarantinedAt !== null,
            'newly_quarantined' => $newlyQuarantined,
        ];
    }

    public function clear(string $caseId): void
    {
        $stmt = $this->pdo->prepare('DELETE FROM cl_match_failures WHERE case_id = :id');
        $stmt->bindValue(':id', trim($caseId));
        $stmt->execute();
    }

    /** @return array<string, mixed>|null */
    public function get(string $caseId): ?array
    {
        $stmt = $this->pdo->prepare(
            'SELECT case_id, error_count, last_status_code, last_error,
                    first_failed_at, last_failed_at, quarantined_at
             FROM cl_match_failures WHERE case_id = :id'
        );
        $stmt->bindValue(':id', trim($caseId));
        $stmt->execute();
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row === false ? null : $row;
    }

    /** @return list<array<string, mixed>> */
    public function listQuarantined(int $limit = 100): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT case_id, error_count, last_status_code, last_error,
                    first_failed_at, last_failed_at, quarantined_at
             FROM cl_match_failures
             WHERE quarantined_at IS NOT NULL
             ORDER BY quarantined_at DESC
             LIMIT :lim'
        );
        $stmt->bindValue(':lim', max(1, $limit), PDO::PARAM_INT);
        $stmt->execute();

        return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }
}
