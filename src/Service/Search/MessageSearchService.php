<?php

declare(strict_types=1);

namespace App\Service\Search;

use App\Entity\Account;
use App\Entity\Folder;
use App\Repository\MessageRepository;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;

final readonly class MessageSearchService
{
    public function __construct(
        private Connection $connection,
        private MessageRepository $messages,
        private SearchHighlighter $highlighter,
    ) {
    }

    public function search(
        string $query,
        ?Account $account,
        ?Folder $folder,
        int $page,
        int $perPage,
    ): SearchPageResult {
        $query = trim($query);

        if ('' === $query || $perPage < 1) {
            return new SearchPageResult([], 0, 1, 1);
        }

        $params = [
            'query' => $query,
            'account_id' => $account?->getId()->toRfc4122(),
            'folder_id' => $folder?->getId()->toRfc4122(),
        ];
        $types = [
            'query' => ParameterType::STRING,
            'account_id' => ParameterType::STRING,
            'folder_id' => ParameterType::STRING,
        ];

        $countSql = <<<'SQL'
            SELECT COUNT(*)
            FROM message m
            CROSS JOIN (SELECT websearch_to_tsquery('german', :query) AS q) query
            WHERE m.search_vector @@ query.q
              AND (CAST(:account_id AS uuid) IS NULL OR m.account_id = CAST(:account_id AS uuid))
              AND (CAST(:folder_id AS uuid) IS NULL OR m.folder_id = CAST(:folder_id AS uuid))
            SQL;
        $totalValue = $this->connection->fetchOne($countSql, $params, $types);
        $total = \is_int($totalValue) || \is_string($totalValue) ? (int) $totalValue : 0;
        $totalPages = max(1, (int) ceil($total / $perPage));
        $page = min(max(1, $page), $totalPages);
        $offset = ($page - 1) * $perPage;

        if (0 === $total) {
            return new SearchPageResult([], 0, 1, 1);
        }

        $sql = <<<'SQL'
            SELECT m.id,
                   ts_rank(m.search_vector, query.q) AS rank,
                   ts_headline(
                       'german',
                       coalesce(m.subject, '') || ' ' || coalesce(m.snippet, '') || ' ' || coalesce(m.body_text, ''),
                       query.q,
                       :options
                   ) AS headline
            FROM message m
            CROSS JOIN (SELECT websearch_to_tsquery('german', :query) AS q) query
            WHERE m.search_vector @@ query.q
              AND (CAST(:account_id AS uuid) IS NULL OR m.account_id = CAST(:account_id AS uuid))
              AND (CAST(:folder_id AS uuid) IS NULL OR m.folder_id = CAST(:folder_id AS uuid))
            ORDER BY rank DESC, m.date DESC NULLS LAST, m.id DESC
            LIMIT :limit OFFSET :offset
            SQL;
        $rows = $this->connection->fetchAllAssociative($sql, [
            ...$params,
            'options' => $this->highlighter->headlineOptions(),
            'limit' => $perPage,
            'offset' => $offset,
        ], [
            ...$types,
            'options' => ParameterType::STRING,
            'limit' => ParameterType::INTEGER,
            'offset' => ParameterType::INTEGER,
        ]);

        $ids = [];
        $rankedRows = [];

        foreach ($rows as $row) {
            $id = $row['id'] ?? null;

            if (!\is_string($id)) {
                continue;
            }

            $ids[] = $id;
            $rankedRows[$id] = [
                'rank' => isset($row['rank']) && is_numeric($row['rank']) ? (float) $row['rank'] : 0.0,
                'headline' => \is_string($row['headline'] ?? null) ? $row['headline'] : '',
            ];
        }

        $messagesById = $this->messages->findByIds($ids);
        $items = [];

        foreach ($ids as $id) {
            $message = $messagesById[$id] ?? null;

            if (null === $message) {
                continue;
            }

            $items[] = new SearchResultItem(
                message: $message,
                rank: $rankedRows[$id]['rank'],
                headline: $rankedRows[$id]['headline'],
            );
        }

        return new SearchPageResult($items, $total, $page, $totalPages);
    }
}
