<?php
declare(strict_types=1);

namespace Project1960\Tests\Unit\CourtListener;

use DateTimeImmutable;
use DateTimeZone;
use PDO;
use PHPUnit\Framework\TestCase;
use Project1960\CourtListener\PacerCredentials;
use Project1960\RecapFetchStore;
use Project1960\Schema;

final class RecapFetchStoreTest extends TestCase
{
    private string $path;
    private PDO $pdo;
    private RecapFetchStore $store;

    protected function setUp(): void
    {
        $this->path = sys_get_temp_dir() . '/p1960_rfs_' . bin2hex(random_bytes(4)) . '.db';
        $this->pdo = new PDO('sqlite:' . $this->path);
        $this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        Schema::migrate($this->pdo);
        $this->store = new RecapFetchStore($this->pdo);
    }

    protected function tearDown(): void
    {
        if (is_file($this->path)) {
            unlink($this->path);
        }
    }

    public function testQuarterHelpers(): void
    {
        $utc = new DateTimeZone('UTC');
        self::assertSame('2026-Q1', RecapFetchStore::currentQuarter(new DateTimeImmutable('2026-01-15', $utc)));
        self::assertSame('2026-Q2', RecapFetchStore::currentQuarter(new DateTimeImmutable('2026-06-30', $utc)));
        self::assertSame('2026-Q3', RecapFetchStore::currentQuarter(new DateTimeImmutable('2026-07-01', $utc)));
        self::assertSame('2026-Q4', RecapFetchStore::currentQuarter(new DateTimeImmutable('2026-12-19', $utc)));

        self::assertSame('2026-04-01', RecapFetchStore::nextQuarterResetDate('2026-Q1'));
        self::assertSame('2026-07-01', RecapFetchStore::nextQuarterResetDate('2026-Q2'));
        self::assertSame('2026-10-01', RecapFetchStore::nextQuarterResetDate('2026-Q3'));
        self::assertSame('2027-01-01', RecapFetchStore::nextQuarterResetDate('2026-Q4'));
        self::assertMatchesRegularExpression('/^\d{4}-\d{2}-01$/', RecapFetchStore::nextQuarterResetDate('bogus'));
    }

    public function testEstimateCostAndFormatting(): void
    {
        self::assertSame(0, RecapFetchStore::estimateCostCents(15, true));
        self::assertSame(300, RecapFetchStore::estimateCostCents(null, false));
        self::assertSame(300, RecapFetchStore::estimateCostCents(0, false));
        self::assertSame(50, RecapFetchStore::estimateCostCents(5, false));
        self::assertSame(300, RecapFetchStore::estimateCostCents(30, false));
        self::assertSame(300, RecapFetchStore::estimateCostCents(250, false));
        self::assertSame('$28.00', RecapFetchStore::formatDollars(2800));
    }

    public function testSpendLedgerAndReconcileAndSkipLogic(): void
    {
        self::assertSame(0, $this->store->quarterSpentCents('2026-Q4'));
        self::assertTrue($this->store->canAfford(0, 0, '2026-Q4'));
        self::assertTrue($this->store->canAfford(300, 2800, '2026-Q4'));

        $this->store->recordSubmission(101, 10, 1, null, 300, 1, 'queued', '2026-Q4');
        self::assertSame(300, $this->store->quarterSpentCents('2026-Q4'));
        self::assertTrue($this->store->shouldSkipDocument(10));
        self::assertCount(1, $this->store->openFetches());
        self::assertNotNull($this->store->getByFetchId(101));

        // Upsert on same fetch_id does not duplicate
        $this->store->recordSubmission(101, 10, 1, null, 300, 4, 'working', '2026-Q4');
        self::assertSame(300, $this->store->quarterSpentCents('2026-Q4'));

        // Poll succeeded + reconcile 5 pages -> $0.50 (50 cents)
        self::assertSame('succeeded', $this->store->updatePollResult(101, 2, 'ok'));
        $this->store->reconcileActualCost(10, 5, false);
        self::assertSame(50, $this->store->quarterSpentCents('2026-Q4'));
        $this->store->reconcileActualCost(10, null, false); // no-op
        self::assertSame(50, $this->store->quarterSpentCents('2026-Q4'));

        // Different quarter is isolated
        self::assertSame(0, $this->store->quarterSpentCents('2027-Q1'));

        // Permanent fail (code 6) -> skipped and $0 actual
        $this->store->recordSubmission(102, 20, 1, null, 300, 1, null, '2026-Q4');
        self::assertSame('failed', $this->store->updatePollResult(102, 6, 'invalid'));
        self::assertSame(50, $this->store->quarterSpentCents('2026-Q4'));
        self::assertTrue($this->store->shouldSkipDocument(20));

        // Transient fail (code 3) once -> not skipped; twice -> skipped
        $this->store->recordSubmission(103, 30, 1, null, 300, 1, null, '2026-Q4');
        $this->store->updatePollResult(103, 3, 'timeout');
        self::assertFalse($this->store->shouldSkipDocument(30));
        $this->store->recordSubmission(104, 30, 1, null, 300, 1, null, '2026-Q4');
        $this->store->updatePollResult(104, 3, 'timeout2');
        self::assertTrue($this->store->shouldSkipDocument(30));

        // Auth error mapping
        self::assertSame('auth_error', RecapFetchStore::mapClStatus(3, 'Invalid PACER password'));
        self::assertSame('processing', RecapFetchStore::mapClStatus(5, 'retrying'));
    }

    public function testPrayersAndCredentials(): void
    {
        self::assertFalse($this->store->hasPrayer(99));
        $this->store->recordPrayer(99, 555, 1, 'waiting', 'quarter_budget_cap');
        self::assertTrue($this->store->hasPrayer(99));

        self::assertNull(PacerCredentials::fromEnv(['PACER_USERNAME' => 'u']));
        self::assertNull(PacerCredentials::fromEnv(['PACER_PASSWORD' => 'p']));
        $c = PacerCredentials::fromEnv([
            'PACER_USERNAME' => 'alice',
            'PACER_PASSWORD' => 's3cr3t',
            'PACER_CLIENT_CODE' => 'p1960',
        ]);
        self::assertNotNull($c);
        self::assertSame([
            'pacer_username' => 'alice',
            'pacer_password' => 's3cr3t',
            'client_code' => 'p1960',
        ], $c->toPayload());
        self::assertStringNotContainsString('s3cr3t', (string) $c);
        self::assertSame('***', $c->__debugInfo()['password']);
        self::assertTrue(PacerCredentials::isAuthErrorMessage('anything', 401));
        self::assertTrue(PacerCredentials::isAuthErrorMessage('Your password has expired'));
        self::assertFalse(PacerCredentials::isAuthErrorMessage('Document sealed', 400));
        self::assertFalse(PacerCredentials::isAuthErrorMessage(''));
    }
}
