<?php
declare(strict_types=1);

namespace Project1960\Tests\Unit\CourtListener;

use PDO;
use PHPUnit\Framework\TestCase;
use Project1960\CourtListener\DocketMatcher;
use Project1960\CourtListener\SearchGateway;
use Project1960\CourtListenerDocketStore;
use Project1960\CourtListenerMatchFailureStore;
use Project1960\CourtListenerMatchReviewStore;
use Project1960\Schema;

final class MatchFailureStoreTest extends TestCase
{
    private string $path;
    private PDO $pdo;
    private CourtListenerMatchFailureStore $store;

    protected function setUp(): void
    {
        $this->path = sys_get_temp_dir() . '/p1960_fail_' . bin2hex(random_bytes(4)) . '.db';
        $this->pdo = new PDO('sqlite:' . $this->path);
        $this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        Schema::migrate($this->pdo);
        $this->store = new CourtListenerMatchFailureStore($this->pdo);
    }

    protected function tearDown(): void
    {
        if (is_file($this->path)) {
            unlink($this->path);
        }
    }

    public function testQuarantinesAfterThreeConsecutiveIdentical400s(): void
    {
        $msg = 'Client error 400: {"detail":"The query contains unbalanced quotes."}';
        $r1 = $this->store->recordFailure('seed-1', $msg);
        self::assertSame(1, $r1['count']);
        self::assertSame(400, $r1['status_code']);
        self::assertFalse($r1['quarantined']);
        self::assertFalse($r1['newly_quarantined']);

        $r2 = $this->store->recordFailure('seed-1', $msg);
        self::assertSame(2, $r2['count']);
        self::assertFalse($r2['quarantined']);

        $r3 = $this->store->recordFailure('seed-1', $msg);
        self::assertSame(3, $r3['count']);
        self::assertTrue($r3['quarantined']);
        self::assertTrue($r3['newly_quarantined']);

        $r4 = $this->store->recordFailure('seed-1', $msg);
        self::assertTrue($r4['quarantined']);
        self::assertFalse($r4['newly_quarantined']);

        self::assertCount(1, $this->store->listQuarantined());
    }

    public function testDifferentErrorResetsCountAnd500DoesNotQuarantine(): void
    {
        $this->store->recordFailure('seed-1', 'Client error 400: bad a');
        $this->store->recordFailure('seed-1', 'Client error 400: bad a');
        $r = $this->store->recordFailure('seed-1', 'Client error 400: bad b');
        self::assertSame(1, $r['count']);
        self::assertFalse($r['quarantined']);

        for ($i = 0; $i < 5; $i++) {
            $r5 = $this->store->recordFailure('seed-500', 'Server error 500: upstream');
            self::assertFalse($r5['quarantined']);
        }
    }

    public function testClearAndLoadSeedsSkipsQuarantined(): void
    {
        $this->pdo->exec(
            "INSERT INTO cases (id, title, date, verified_1960) VALUES ('q1', 'Bad Seed', '2024-01-01', 1)"
        );
        for ($i = 0; $i < 3; $i++) {
            $this->store->recordFailure('q1', 'Client error 400: unbalanced quotes');
        }
        $gw = new class implements SearchGateway {
            public function search(array $params): array
            {
                return ['results' => []];
            }
        };
        $matcher = new DocketMatcher(
            $gw,
            new CourtListenerDocketStore($this->pdo),
            new CourtListenerMatchReviewStore($this->pdo),
            $this->pdo
        );
        self::assertSame([], $matcher->loadSeeds(10, verifiedOnly: true));

        $this->store->clear('q1');
        self::assertNull($this->store->get('q1'));
        self::assertCount(1, $matcher->loadSeeds(10, verifiedOnly: true));
    }

    public function testExtractHttpStatusAndRejectsEmptyCaseId(): void
    {
        self::assertSame(400, CourtListenerMatchFailureStore::extractHttpStatus('err', 400));
        self::assertSame(429, CourtListenerMatchFailureStore::extractHttpStatus('HTTP 429 too many'));
        self::assertNull(CourtListenerMatchFailureStore::extractHttpStatus('cURL timeout'));

        $this->expectException(\InvalidArgumentException::class);
        $this->store->recordFailure('  ', 'Client error 400: x');
    }
}
