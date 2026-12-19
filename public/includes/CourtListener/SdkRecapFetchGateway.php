<?php
declare(strict_types=1);

namespace Project1960\CourtListener;

use CourtListener\CourtListenerClient;

final class SdkRecapFetchGateway implements RecapFetchGateway
{
    public function __construct(private CourtListenerClient $client)
    {
    }

    public function requestFetch(array $payload): array
    {
        /** @var array<string, mixed> $out */
        $out = $this->client->recapFetch->create($payload);

        return is_array($out) ? $out : [];
    }

    public function getFetch(int $fetchId): array
    {
        /** @var array<string, mixed> $out */
        $out = $this->client->recapFetch->get($fetchId);

        return is_array($out) ? $out : [];
    }

    public function createPrayer(int $recapDocumentId): array
    {
        /** @var array<string, mixed> $out */
        $out = $this->client->makeRequest('POST', 'prayers/', [
            'json' => ['recap_document' => $recapDocumentId],
        ]);

        return is_array($out) ? $out : [];
    }

    public function getRecapDocument(int $recapDocumentId): array
    {
        /** @var array<string, mixed> $out */
        $out = $this->client->recapDocuments->get($recapDocumentId);

        return is_array($out) ? $out : [];
    }
}
