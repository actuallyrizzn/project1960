<?php
declare(strict_types=1);

namespace Project1960\CourtListener;

/** Thin port over courtlistener-sdk RecapFetch + Prayers + RecapDocuments (CL-I4 / CL-I6). */
interface RecapFetchGateway
{
    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    public function requestFetch(array $payload): array;

    /**
     * @return array<string, mixed>
     */
    public function getFetch(int $fetchId): array;

    /**
     * @return array<string, mixed>
     */
    public function createPrayer(int $recapDocumentId): array;

    /**
     * @return array<string, mixed>
     */
    public function getRecapDocument(int $recapDocumentId): array;
}
