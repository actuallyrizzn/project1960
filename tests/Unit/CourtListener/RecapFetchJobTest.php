<?php
declare(strict_types=1);

namespace Project1960\Tests\Unit\CourtListener;

use CourtListener\Exceptions\AuthenticationException;
use CourtListener\Exceptions\RateLimitException;
use PDO;
use PHPUnit\Framework\TestCase;
use Project1960\CourtListener\PacerCredentials;
use Project1960\CourtListener\RecapFetchGateway;
use Project1960\CourtListener\RecapFetchJob;
use Project1960\CourtListenerDocketStore;
use Project1960\CourtListenerDocumentStore;
use Project1960\RecapFetchStore;
use Project1960\Schema;
use RuntimeException;

final class RecapFetchJobTest extends TestCase
{
    private string $path;
    private PDO $pdo;
    /** @var list<array<string, mixed>> */
    public array $calls = [];
    /** @var list<int> */
    public array $prayers = [];
    /** @var array<int, array<string, mixed>> */
    public array $pollResponses = [];
    /** @var array<int, array<string, mixed>> */
    public array $docResponses = [];
    public ?\Throwable $throwOnFetch = null;
    private int $nextFetchId = 500;

    protected function setUp(): void
    {
        $this->path = sys_get_temp_dir() . '/p1960_rf_' . bin2hex(random_bytes(4)) . '.db';
        $this->pdo = new PDO('sqlite:' . $this->path);
        $this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        Schema::migrate($this->pdo);
        (new CourtListenerDocketStore($this->pdo))->upsertDocket(['cl_docket_id' => 1]);
        $store = new CourtListenerDocumentStore($this->pdo);
        // Core filing (skipped_pacer)
        $store->upsertDocument([
            'cl_document_id' => 1,
            'cl_docket_id' => 1,
            'description' => 'Indictment',
            'filepath_or_url' => 'pacer:1',
            'raw_json' => json_encode(['id' => 1, 'is_available' => false, 'pacer_doc_id' => '111', 'page_count' => 10]),
        ]);
        $this->pdo->exec("UPDATE courtlistener_documents SET download_status='skipped_pacer' WHERE cl_document_id=1");
        // Non-core unsealed PACER-only doc (download_status=none, null filepath_or_url — tests Bug 3 fix)
        $store->upsertDocument([
            'cl_document_id' => 2,
            'cl_docket_id' => 1,
            'description' => 'Order re: Restitution',
            'filepath_or_url' => null,
            'raw_json' => json_encode(['id' => 2, 'is_available' => false, 'pacer_doc_id' => '222', 'page_count' => null]),
        ]);
        // Blank pacer_doc_id (minute order, must be skipped)
        $store->upsertDocument([
            'cl_document_id' => 3,
            'cl_docket_id' => 1,
            'description' => 'Minute Order',
            'filepath_or_url' => null,
            'raw_json' => json_encode(['id' => 3, 'is_available' => false, 'pacer_doc_id' => '']),
        ]);
        // Sealed doc (must be skipped)
        $store->upsertDocument([
            'cl_document_id' => 4,
            'cl_docket_id' => 1,
            'description' => 'Sealed Motion',
            'filepath_or_url' => null,
            'raw_json' => json_encode(['id' => 4, 'is_available' => false, 'is_sealed' => true, 'pacer_doc_id' => '444']),
        ]);
        // Transcript (uncapped on PACER -> skipped + prayed)
        $store->upsertDocument([
            'cl_document_id' => 5,
            'cl_docket_id' => 1,
            'description' => 'Transcript of Sentencing',
            'filepath_or_url' => null,
            'raw_json' => json_encode(['id' => 5, 'is_available' => false, 'pacer_doc_id' => '555']),
        ]);
    }

    protected function tearDown(): void
    {
        if (is_file($this->path)) {
            unlink($this->path);
        }
    }

    private function gateway(): RecapFetchGateway
    {
        return new class ($this) implements RecapFetchGateway {
            private int $id = 500;

            public function __construct(private RecapFetchJobTest $t)
            {
            }

            public function requestFetch(array $payload): array
            {
                if ($this->t->throwOnFetch !== null) {
                    throw $this->t->throwOnFetch;
                }
                $this->t->calls[] = $payload;

                return ['id' => ++$this->id, 'status' => 1];
            }

            public function getFetch(int $fetchId): array
            {
                return $this->t->pollResponses[$fetchId] ?? ['id' => $fetchId, 'status' => 1];
            }

            public function createPrayer(int $recapDocumentId): array
            {
                $this->t->prayers[] = $recapDocumentId;

                return ['id' => 900 + $recapDocumentId, 'status' => 1];
            }

            public function getRecapDocument(int $recapDocumentId): array
            {
                return $this->t->docResponses[$recapDocumentId] ?? [];
            }
        };
    }

    private function creds(): PacerCredentials
    {
        return new PacerCredentials('rizznhopkins', 'secretpass');
    }

    public function testDryRunNeverCallsGatewayAndIncludesAllUnsealed(): void
    {
        $job = new RecapFetchJob($this->gateway(), $this->pdo);
        $stats = $job->run(10, budget: 5, live: false, quarter: '2026-Q4');
        self::assertSame('dry-run', $stats['mode']);
        // Docs 1, 2, 5 considered (3 blank pacer_doc_id, 4 sealed skipped)
        self::assertSame(3, $stats['considered']);
        self::assertSame(2, $stats['would_fetch']);
        self::assertSame(1, $stats['skipped_transcript']);
        self::assertSame(1, $stats['would_pray']);
        self::assertSame([], $this->calls);
        self::assertSame([], $this->prayers);
    }

    public function testLiveRequiresCredentials(): void
    {
        $job = new RecapFetchJob($this->gateway(), $this->pdo);
        $this->expectException(RuntimeException::class);
        $job->run(10, budget: 1, live: true);
    }

    public function testLiveSendsRequestType2RecapDocumentAndCredsAndCapsAtQuarterLimit(): void
    {
        $gw = new class ($this) implements RecapFetchGateway {
            private int $id = 500;
            public function __construct(private RecapFetchJobTest $t) {}
            public function requestFetch(array $payload): array {
                $this->t->calls[] = $payload;
                return ['id' => ++$this->id, 'status' => 1];
            }
            public function getFetch(int $fetchId): array {
                return $this->t->pollResponses[$fetchId] ?? ['id' => $fetchId, 'status' => 1];
            }
            public function createPrayer(int $recapDocumentId): array {
                $this->t->prayers[] = $recapDocumentId;
                return ['id' => 900 + $recapDocumentId];
            }
            public function getRecapDocument(int $recapDocumentId): array {
                return $this->t->docResponses[$recapDocumentId] ?? [];
            }
        };

        $job = new RecapFetchJob($gw, $this->pdo, null, $this->creds());
        // Cap = $2.00 (200 cents): doc #1 is 10 pages ($1.00, fits), doc #2 is unknown ($3.00, CAPPED -> prayed), doc #5 transcript -> prayed
        $stats = $job->run(10, budget: 5, live: true, quarterCapCents: 200, quarter: '2026-Q4');
        self::assertSame(1, $stats['submitted']);
        self::assertSame(1, $stats['skipped_quarter_cap']);
        self::assertSame(2, $stats['prayed']);
        self::assertSame('CAPPED', $stats['cap_status']);
        self::assertSame(100, $stats['quarter_spent_cents']);
        self::assertCount(1, $this->calls);
        self::assertSame(2, $this->calls[0]['request_type']);
        self::assertSame(1, $this->calls[0]['recap_document']);
        self::assertSame('rizznhopkins', $this->calls[0]['pacer_username']);
        self::assertSame('secretpass', $this->calls[0]['pacer_password']);
        self::assertSame([2, 5], $this->prayers);
        self::assertStringContainsString('quarter_spent=$1.00/$2.00 cap=CAPPED', RecapFetchJob::formatSummary($stats));

        // Poll completion of fetch #501 -> reconciles 4 pages ($0.40)
        $this->pollResponses[501] = ['id' => 501, 'status' => 2, 'message' => 'done'];
        $this->docResponses[1] = ['id' => 1, 'page_count' => 4, 'is_free_on_pacer' => false, 'is_available' => true];
        $poll = $job->pollPending(10, dryRun: false, download: false);
        self::assertSame(1, $poll['completed']);
        self::assertSame(40, (new RecapFetchStore($this->pdo))->quarterSpentCents('2026-Q4'));
    }

    public function testAuthErrorAbortsBatchImmediately(): void
    {
        $this->throwOnFetch = new AuthenticationException('Invalid PACER login');
        $job = new RecapFetchJob($this->gateway(), $this->pdo, null, $this->creds());
        $stats = $job->run(10, budget: 5, live: true, quarter: '2026-Q4');
        self::assertTrue($stats['auth_error']);
        self::assertSame(0, $stats['submitted']);
        self::assertSame(1, $stats['errors']);
    }

    public function testRateLimitAbortsBatchImmediately(): void
    {
        $this->throwOnFetch = new RateLimitException('429');
        $job = new RecapFetchJob($this->gateway(), $this->pdo, null, $this->creds());
        $stats = $job->run(10, budget: 5, live: true, quarter: '2026-Q4');
        self::assertTrue($stats['rate_limited']);
        self::assertSame(0, $stats['submitted']);
    }

    public function testCoreOnlyFilterAndHelpers(): void
    {
        $job = new RecapFetchJob($this->gateway(), $this->pdo);
        $cands = $job->candidates(10, 1, coreOnly: true);
        self::assertCount(1, $cands);
        self::assertSame(1, (int) $cands[0]['cl_document_id']);
        self::assertTrue($job->isAllowedDescription('Superseding Indictment'));
        self::assertFalse($job->isAllowedDescription('Certificate of Service'));
        self::assertTrue(RecapFetchJob::looksSealed('ORDER (SEALED)'));
        self::assertTrue(RecapFetchJob::looksLikeTranscript('Trial Transcript'));
    }

    public function testPollEdgeCasesAndDailyBudgetAndPrayerError(): void
    {
        putenv('PACER_USERNAME=envuser');
        putenv('PACER_PASSWORD=envpass');
        putenv('PACER_CLIENT_CODE=envcode');
        try {
            $ec = PacerCredentials::fromEnv();
            self::assertNotNull($ec);
            self::assertSame('envuser', $ec->username);
        } finally {
            putenv('PACER_USERNAME');
            putenv('PACER_PASSWORD');
            putenv('PACER_CLIENT_CODE');
        }

        $store = new RecapFetchStore($this->pdo);
        $store->recordSubmission(701, 1, 1, null, 300, 1, null, '2026-Q4');
        $store->recordSubmission(702, 2, 1, null, 300, 1, null, '2026-Q4');
        $store->recordSubmission(703, 5, 1, null, 300, 1, null, '2026-Q4');

        $this->pollResponses[701] = ['id' => 701, 'status' => 4, 'message' => 'working'];
        $this->pollResponses[702] = ['id' => 702, 'status' => 6, 'message' => 'invalid'];
        $this->pollResponses[703] = ['id' => 703, 'status' => 3, 'message' => 'Invalid PACER password'];

        $job = new RecapFetchJob($this->gateway(), $this->pdo, $store, $this->creds());
        self::assertSame(0, $job->pollPending(10, dryRun: true)['polled']);
        $p = $job->pollPending(10, dryRun: false, download: false);
        self::assertSame(1, $p['still_open']);
        self::assertSame(1, $p['failed']);
        self::assertTrue($p['auth_error']);
        self::assertSame('failed_permanent', (new CourtListenerDocumentStore($this->pdo))->getDocument(2)['download_status']);
        self::assertSame('none', (new CourtListenerDocumentStore($this->pdo))->getDocument(5)['download_status']);

        // Prayer error + duplicate prayer + daily budget=0 + generic non-auth throw
        $store2 = new RecapFetchStore($this->pdo);
        $this->pdo->exec("DELETE FROM cl_recap_fetches");
        $this->pdo->exec("UPDATE courtlistener_documents SET download_status='none'");
        $this->pdo->exec("UPDATE courtlistener_documents SET download_status='skipped_pacer' WHERE cl_document_id=1");
        $gwErr = new class implements RecapFetchGateway {
            public function requestFetch(array $payload): array {
                throw new RuntimeException('HTTP 500 boom');
            }
            public function getFetch(int $fetchId): array {
                throw new RateLimitException('429');
            }
            public function createPrayer(int $recapDocumentId): array {
                throw new RuntimeException('prayer down');
            }
            public function getRecapDocument(int $recapDocumentId): array {
                throw new RuntimeException('doc down');
            }
        };
        $job2 = new RecapFetchJob($gwErr, $this->pdo, $store2, $this->creds());
        $s = $job2->run(10, budget: 1, live: true, quarterCapCents: 2800, quarter: '2026-Q4');
        self::assertGreaterThanOrEqual(2, $s['errors']); // fetch 500 + prayer error

        // Daily budget=0 skips eligible docs
        $s0 = (new RecapFetchJob($this->gateway(), $this->pdo, $store2, $this->creds()))
            ->run(10, budget: 0, live: true, quarterCapCents: 2800, quarter: '2026-Q4', poll: false);
        self::assertSame(2, $s0['skipped_budget']);

        // Poll rate limit & invalid raw_json
        $store2->recordSubmission(801, 1, 1, null, 300, 1, null, '2026-Q4');
        $prl = $job2->run(10, budget: 1, live: true, quarterCapCents: 2800, quarter: '2026-Q4', poll: true);
        self::assertTrue($prl['rate_limited']);
        self::assertNull(RecapFetchJob::extractRawMeta('{bad')['page_count']);
        self::assertNull(RecapFetchJob::extractRawMeta(null)['page_count']);
    }

    public function testCappedPrayerBackfillDoesNotStarveBehindAlreadyPrayedDocs(): void
    {
        $docStore = new CourtListenerDocumentStore($this->pdo);
        $docStore->upsertDocument([
            'cl_document_id' => 6,
            'cl_docket_id' => 1,
            'description' => 'Sentencing Memorandum',
            'filepath_or_url' => null,
            'raw_json' => json_encode(['id' => 6, 'is_available' => false, 'pacer_doc_id' => '666', 'page_count' => 5]),
        ]);

        $store = new RecapFetchStore($this->pdo);
        $job = new RecapFetchJob($this->gateway(), $this->pdo, $store, $this->creds());

        // Cap already at 0, limit=2: run 1 prays oldest 2 eligible (1, 2)
        $r1 = $job->run(2, budget: 2, live: true, quarterCapCents: 0, quarter: '2026-Q4', poll: false);
        self::assertSame('CAPPED', $r1['cap_status']);
        self::assertSame(2, $r1['prayed']);
        self::assertSame([1, 2], $this->prayers);
        self::assertCount(0, $this->calls);

        // Run 2: must skip already-prayed 1 & 2 and back-fill unprayed 5 (transcript) & 6
        $r2 = $job->run(2, budget: 2, live: true, quarterCapCents: 0, quarter: '2026-Q4', poll: false);
        self::assertSame('CAPPED', $r2['cap_status']);
        self::assertSame(2, $r2['prayed']);
        self::assertSame([1, 2, 5, 6], $this->prayers);

        // Mid-quarter addition #7 arrives while still capped -> run 3 prays it without duplicating 1,2,5,6
        $docStore->upsertDocument([
            'cl_document_id' => 7,
            'cl_docket_id' => 1,
            'description' => 'Order Setting Hearing',
            'filepath_or_url' => null,
            'raw_json' => json_encode(['id' => 7, 'is_available' => false, 'pacer_doc_id' => '777', 'page_count' => 2]),
        ]);
        $r3 = $job->run(2, budget: 2, live: true, quarterCapCents: 0, quarter: '2026-Q4', poll: false);
        self::assertSame(1, $r3['prayed']);
        self::assertSame([1, 2, 5, 6, 7], $this->prayers);

        // Dry-run does not double-count unprayed doc #8 across main loop and backfill
        $docStore->upsertDocument([
            'cl_document_id' => 8,
            'cl_docket_id' => 1,
            'description' => 'Notice of Appeal',
            'filepath_or_url' => null,
            'raw_json' => json_encode(['id' => 8, 'is_available' => false, 'pacer_doc_id' => '888', 'page_count' => 3]),
        ]);
        $rDry = $job->run(2, budget: 2, live: false, quarterCapCents: 0, quarter: '2026-Q4', poll: false);
        self::assertSame(1, $rDry['would_pray']);

        // Quarter reset (2027-Q1, OPEN cap): previously-prayed doc #1 is still eligible for purchase
        $rOpen = $job->run(1, budget: 1, live: true, quarterCapCents: 2800, quarter: '2027-Q1', poll: false);
        self::assertSame(1, $rOpen['submitted']);
        self::assertSame(1, $this->calls[0]['recap_document']);

        // Prayer rate-limit does not poison cl_prayers with an error row (remains retryable)
        $gwRl = new class implements RecapFetchGateway {
            public function requestFetch(array $payload): array { return []; }
            public function getFetch(int $fetchId): array { return []; }
            public function createPrayer(int $recapDocumentId): array { throw new RateLimitException('429'); }
            public function getRecapDocument(int $recapDocumentId): array { return []; }
        };
        $rRl = (new RecapFetchJob($gwRl, $this->pdo, $store, $this->creds()))
            ->run(2, budget: 2, live: true, quarterCapCents: 0, quarter: '2026-Q4', poll: false);
        self::assertTrue($rRl['rate_limited']);
        self::assertFalse($store->hasPrayer(8));
    }
}
