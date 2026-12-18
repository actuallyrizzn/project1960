<?php
declare(strict_types=1);

namespace Project1960\CourtListener;

use PDO;
use Project1960\PendingDocumentStore;

/**
 * Re-checks pending dockets against CourtListener (1 docket-entries call per docket),
 * flips worklist state when free RECAP copies appear, and triggers existing DocumentDownloader.
 */
final class PendingDocumentRechecker
{
    public function __construct(
        private DocumentIngestor $ingestor,
        private DocumentDownloader $downloader,
        private PendingDocumentStore $pending,
        private PDO $pdo,
    ) {
    }

    /**
     * @return array{
     *   docket_id: int,
     *   previous_status: string,
     *   status: string,
     *   flipped: bool,
     *   downloaded: int,
     *   download_failed: int,
     *   free_docs: int,
     *   pacer_only_docs: int,
     *   entries_seen: int
     * }
     */
    public function recheckOne(
        int $clDocketId,
        bool $dryRun = false,
        bool $download = true,
        int $maxChecks = PendingDocumentStore::DEFAULT_MAX_CHECKS,
    ): array {
        $beforeRow = $this->pending->get($clDocketId);
        $prevStatus = (string) ($beforeRow['status'] ?? PendingDocumentStore::STATUS_PENDING);

        $ingest = $this->ingestor->ingestDocket($clDocketId, dryRun: $dryRun);
        $freeDocs = (int) ($ingest['free_docs'] ?? 0);
        $pacerOnlyDocs = (int) ($ingest['pacer_only_docs'] ?? 0);
        $entriesSeen = (int) ($ingest['entries_seen'] ?? 0);

        if ($dryRun) {
            return [
                'docket_id' => $clDocketId,
                'previous_status' => $prevStatus,
                'status' => $freeDocs > 0 ? PendingDocumentStore::STATUS_AVAILABLE : $prevStatus,
                'flipped' => $freeDocs > 0 && $prevStatus !== PendingDocumentStore::STATUS_AVAILABLE,
                'downloaded' => 0,
                'download_failed' => 0,
                'free_docs' => $freeDocs,
                'pacer_only_docs' => $pacerOnlyDocs,
                'entries_seen' => $entriesSeen,
            ];
        }

        $readyIds = $this->downloadableDocIdsForDocket($clDocketId);
        $hasNewAvailable = $readyIds !== [];
        $status = $this->pending->markChecked($clDocketId, $hasNewAvailable, $maxChecks);
        $flipped = $status === PendingDocumentStore::STATUS_AVAILABLE
            && $prevStatus !== PendingDocumentStore::STATUS_AVAILABLE;

        $downloaded = 0;
        $downloadFailed = 0;
        if ($download && $hasNewAvailable) {
            foreach ($readyIds as $docId) {
                $res = $this->downloader->downloadOne($docId, dryRun: false);
                if (($res['status'] ?? '') === DocumentDownloader::STATUS_DONE) {
                    $downloaded++;
                } elseif (($res['status'] ?? '') === DocumentDownloader::STATUS_FAILED) {
                    $downloadFailed++;
                }
            }
            $status = $this->pending->syncAfterDownload($clDocketId, $maxChecks);
        } elseif (!$hasNewAvailable && $pacerOnlyDocs === 0 && $freeDocs > 0) {
            // All known docs were already downloaded previously.
            $status = $this->pending->syncAfterDownload($clDocketId, $maxChecks);
        }

        return [
            'docket_id' => $clDocketId,
            'previous_status' => $prevStatus,
            'status' => $status,
            'flipped' => $flipped,
            'downloaded' => $downloaded,
            'download_failed' => $downloadFailed,
            'free_docs' => $freeDocs,
            'pacer_only_docs' => $pacerOnlyDocs,
            'entries_seen' => $entriesSeen,
        ];
    }

    /** @return list<int> */
    public function downloadableDocIdsForDocket(int $clDocketId): array
    {
        $stmt = $this->pdo->prepare(
            "SELECT cl_document_id
             FROM courtlistener_documents
             WHERE cl_docket_id = :docket
               AND cl_document_id > 0
               AND filepath_or_url IS NOT NULL
               AND filepath_or_url != ''
               AND (download_status IS NULL OR download_status IN ('none', 'failed'))
               AND COALESCE(download_attempts, 0) < :maxAttempts
             ORDER BY cl_document_id ASC"
        );
        $stmt->bindValue(':docket', $clDocketId, PDO::PARAM_INT);
        $stmt->bindValue(':maxAttempts', DocumentDownloader::DEFAULT_MAX_ATTEMPTS, PDO::PARAM_INT);
        $stmt->execute();

        return array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN) ?: []);
    }
}
