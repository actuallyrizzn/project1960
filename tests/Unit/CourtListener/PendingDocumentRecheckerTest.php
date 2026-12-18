<?php
declare(strict_types=1);

namespace Project1960\Tests\Unit\CourtListener;

use PDO;
use PHPUnit\Framework\TestCase;
use Project1960\CourtListener\DocumentDownloader;
use Project1960\CourtListener\DocumentIngestor;
use Project1960\CourtListener\HttpFetcher;
use Project1960\CourtListener\IngestGateway;
use Project1960\CourtListener\PendingDocumentRechecker;
use Project1960\CourtListenerDocketStore;
use Project1960\CourtListenerDocumentStore;
use Project1960\PendingDocumentStore;
use Project1960\Schema;

final class PendingDocumentRecheckerTest extends TestCase
{
    private string $dbPath;
    private string $storage;
    private PDO $pdo;
    /** @var array{results: list<array<string, mixed>>} */
    private array $entriesResponse = ['results' => []];
    private bool $httpShouldSucceed = true;

    protected function setUp(): void
    {
        $this->dbPath = sys_get_temp_dir() . '/p1960_pend_' . bin2hex(random_bytes(4)) . '.db';
        $this->storage = sys_get_temp_dir() . '/p1960_penddocs_' . bin2hex(random_bytes(4));
        $this->pdo = new PDO('sqlite:' . $this->dbPath);
        $this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        Schema::migrate($this->pdo);
        $this->pdo->exec("INSERT INTO cases (id, title) VALUES ('c1', 'Case One'), ('c2', 'Case Two')");
        $dockets = new CourtListenerDocketStore($this->pdo);
        $dockets->upsertDocket(['cl_docket_id' => 101, 'case_name' => 'US v. One']);
        $dockets->upsertCaseLink([
            'case_id' => 'c1',
            'cl_docket_id' => 101,
            'match_confidence' => 0.9,
            'match_method' => 'auto',
        ]);
        $dockets->upsertDocket(['cl_docket_id' => 102, 'case_name' => 'US v. Two']);
        $dockets->upsertCaseLink([
            'case_id' => 'c2',
            'cl_docket_id' => 102,
            'match_confidence' => 0.9,
            'match_method' => 'auto',
        ]);
    }

    protected function tearDown(): void
    {
        if (is_file($this->dbPath)) {
            unlink($this->dbPath);
        }
        if (is_dir($this->storage)) {
            foreach (glob($this->storage . '/*') ?: [] as $f) {
                unlink($f);
            }
            rmdir($this->storage);
        }
    }

    /** @return array{results: list<array<string, mixed>>} */
    public function getEntries(): array
    {
        return $this->entriesResponse;
    }

    public function isHttpOk(): bool
    {
        return $this->httpShouldSucceed;
    }

    private function makeRechecker(): PendingDocumentRechecker
    {
        $gw = new class ($this) implements IngestGateway {
            public function __construct(private PendingDocumentRecheckerTest $t)
            {
            }

            public function listDocketEntries(array $params): array
            {
                return $this->t->getEntries();
            }

            public function listRecapDocuments(array $params): array
            {
                return ['results' => []];
            }
        };
        $http = new class ($this) implements HttpFetcher {
            public function __construct(private PendingDocumentRecheckerTest $t)
            {
            }

            public function get(string $url): array
            {
                if ($this->t->isHttpOk()) {
                    return ['ok' => true, 'status' => 200, 'body' => '%PDF-1.4 free copy'];
                }

                return ['ok' => false, 'status' => 403, 'body' => '', 'error' => 'http_403'];
            }
        };
        $docStore = new CourtListenerDocumentStore($this->pdo);

        return new PendingDocumentRechecker(
            new DocumentIngestor($gw, $docStore, $this->pdo),
            new DocumentDownloader($http, $docStore, $this->pdo, $this->storage),
            new PendingDocumentStore($this->pdo),
            $this->pdo
        );
    }

    public function testIngestRespectsIsAvailableFalseAndEnqueuesPending(): void
    {
        $this->entriesResponse = [
            'results' => [
                [
                    'id' => 500,
                    'entry_number' => '1',
                    'description' => 'Indictment',
                    'recap_documents' => [
                        [
                            'id' => 900,
                            'description' => 'Indictment',
                            'is_available' => false,
                            'filepath_local' => null,
                            'filepath_ia' => '',
                            'absolute_url' => '/docket/101/1/us-v-one/',
                        ],
                    ],
                ],
            ],
        ];

        $gw = new class ($this) implements IngestGateway {
            public function __construct(private PendingDocumentRecheckerTest $t)
            {
            }
            public function listDocketEntries(array $params): array { return $this->t->getEntries(); }
            public function listRecapDocuments(array $params): array { return ['results' => []]; }
        };
        $ingestor = new DocumentIngestor($gw, new CourtListenerDocumentStore($this->pdo), $this->pdo);
        $res = $ingestor->ingestDocket(101);
        self::assertSame(0, $res['free_docs']);
        self::assertSame(1, $res['pacer_only_docs']);

        $doc = (new CourtListenerDocumentStore($this->pdo))->getDocument(900);
        self::assertNull($doc['filepath_or_url']);

        $store = new PendingDocumentStore($this->pdo);
        $row = $store->get(101);
        self::assertNotNull($row);
        self::assertSame(PendingDocumentStore::STATUS_PENDING, $row['status']);
        self::assertSame('c1', $row['case_id']);
        self::assertSame('all', $row['wanted_docs']);
    }

    public function testBackfillAndFullTransitionToDownloaded(): void
    {
        $store = new PendingDocumentStore($this->pdo);
        self::assertSame(2, $store->backfillFromExisting());
        self::assertSame(0, $store->backfillFromExisting()); // idempotent

        $due = $store->dueForRecheck(10);
        self::assertCount(2, $due);

        // Day 1: still PACER-only
        $this->entriesResponse = [
            'results' => [
                [
                    'id' => 500,
                    'entry_number' => '1',
                    'recap_documents' => [
                        ['id' => 900, 'description' => 'Indictment', 'is_available' => false, 'filepath_local' => null],
                    ],
                ],
            ],
        ];
        $rechecker = $this->makeRechecker();
        $r1 = $rechecker->recheckOne(101);
        self::assertFalse($r1['flipped']);
        self::assertSame(PendingDocumentStore::STATUS_PENDING, $r1['status']);
        self::assertSame(1, (int) $store->get(101)['check_count']);

        // Day 2: harvested into RECAP -> flips available -> downloads -> downloaded
        $this->entriesResponse = [
            'results' => [
                [
                    'id' => 500,
                    'entry_number' => '1',
                    'recap_documents' => [
                        [
                            'id' => 900,
                            'description' => 'Indictment',
                            'is_available' => true,
                            'filepath_local' => 'recap/gov.uscourts.dcd.1/1.1.0.pdf',
                        ],
                    ],
                ],
            ],
        ];
        $r2 = $rechecker->recheckOne(101);
        self::assertTrue($r2['flipped']);
        self::assertSame(1, $r2['downloaded']);
        self::assertSame(PendingDocumentStore::STATUS_DOWNLOADED, $r2['status']);

        $counts = $store->counts();
        self::assertSame(1, $counts['downloaded']);
        self::assertSame(1, $counts['pending_download']);
    }

    public function testPartialAvailabilityReturnsToPending(): void
    {
        $store = new PendingDocumentStore($this->pdo);
        $store->enqueue(101, 'c1');
        $this->entriesResponse = [
            'results' => [
                [
                    'id' => 500,
                    'entry_number' => '1',
                    'recap_documents' => [
                        ['id' => 900, 'is_available' => true, 'filepath_local' => 'recap/a/1.pdf'],
                        ['id' => 901, 'is_available' => false, 'filepath_local' => null],
                    ],
                ],
            ],
        ];
        $r = $this->makeRechecker()->recheckOne(101);
        self::assertTrue($r['flipped']);
        self::assertSame(1, $r['downloaded']);
        self::assertSame(PendingDocumentStore::STATUS_PENDING, $r['status']);
    }

    public function testExpiresAfterMaxChecksAndQuarantinesOnPermanentErrors(): void
    {
        $store = new PendingDocumentStore($this->pdo);
        $store->enqueue(101, 'c1');
        $rechecker = $this->makeRechecker();
        $this->entriesResponse = ['results' => []];

        $r1 = $rechecker->recheckOne(101, maxChecks: 2);
        self::assertSame(PendingDocumentStore::STATUS_PENDING, $r1['status']);
        $r2 = $rechecker->recheckOne(101, maxChecks: 2);
        self::assertSame(PendingDocumentStore::STATUS_UNAVAILABLE_PERMANENT, $r2['status']);

        // Never resurrected by enqueue
        self::assertFalse($store->enqueue(101, 'c1'));
        // Excluded from dueForRecheck even with minAgeHours=0
        self::assertSame([], $store->dueForRecheck(10, minAgeHours: 0));

        // Permanent 404 error quarantine
        $store->enqueue(102, 'c2');
        self::assertSame(PendingDocumentStore::STATUS_PENDING, $store->markError(102, 'Client error 404', true, 2));
        self::assertSame(PendingDocumentStore::STATUS_UNAVAILABLE_PERMANENT, $store->markError(102, 'Client error 404', true, 2));
    }

    public function testDryRunMakesNoChanges(): void
    {
        $store = new PendingDocumentStore($this->pdo);
        $store->enqueue(101, 'c1');
        $this->entriesResponse = [
            'results' => [
                [
                    'id' => 500,
                    'recap_documents' => [
                        ['id' => 900, 'is_available' => true, 'filepath_local' => 'recap/a/1.pdf'],
                    ],
                ],
            ],
        ];
        $r = $this->makeRechecker()->recheckOne(101, dryRun: true);
        self::assertTrue($r['flipped']);
        self::assertSame(0, $r['downloaded']);
        self::assertSame(0, (int) $store->get(101)['check_count']);
        self::assertSame(PendingDocumentStore::STATUS_PENDING, $store->get(101)['status']);
    }

    public function testEnqueueUpdateMarkDownloadedAndDownloadFailureKeepsAvailable(): void
    {
        $store = new PendingDocumentStore($this->pdo);
        self::assertTrue($store->enqueue(101, null, 'all'));
        self::assertFalse($store->enqueue(101, 'c1', 'all'));
        self::assertSame('c1', $store->get(101)['case_id']);

        $store->markDownloaded(101);
        self::assertSame(PendingDocumentStore::STATUS_DOWNLOADED, $store->get(101)['status']);
        self::assertFalse($store->enqueue(101, 'c1'));
        self::assertTrue($store->enqueue(101, 'c1', 'all', forceReopen: true));

        // When download fails (attempt 1 < 3), docket stays available for retry.
        $this->httpShouldSucceed = false;
        $this->entriesResponse = [
            'results' => [
                [
                    'id' => 500,
                    'recap_documents' => [
                        ['id' => 900, 'is_available' => true, 'filepath_local' => 'recap/a/1.pdf'],
                    ],
                ],
            ],
        ];
        $r = $this->makeRechecker()->recheckOne(101);
        self::assertSame(1, $r['download_failed']);
        self::assertSame(PendingDocumentStore::STATUS_AVAILABLE, $r['status']);

        $this->expectException(\InvalidArgumentException::class);
        $store->enqueue(0);
    }
}
