<?php
// src/AI/Tools/QueryRecordsTool.php
// Copyright (c) 2026 The Solo Software Group

namespace TSSG\Works\AI\Tools;

defined('ABSPATH') || exit;

use TSSG\Works\AI\Abstracts\AbstractAiTool;
use TSSG\Works\AI\AIOmniTokenService;
use TSSG\Works\AI\AISpecRegistry;
use TSSG\Works\AI\Contracts\AiToolResult;
use TSSG\Works\Bootstrap\Access;
use TSSG\Works\Controllers\Public\GoController;
use TSSG\Works\Repository\AIQueryRepository;
use TSSG\Works\Utils\BotQueryBuilder;

/**
 * The one query tool. The model composes a structured query; the
 * compiler checks every identifier against the entity whitelists and
 * binds every value. The tool returns a count, a link to the results
 * and, for ten matches or fewer, their ids. No row data reaches the
 * model from a list query.
 *
 * Each disclosed id comes with the record's reference, such as
 * INV-000042, so the model can name a record without reading a
 * primary key aloud. The compiler checks access per entity, for the
 * root and every join, so a count cannot leak across access tiers by
 * way of a join. A limit in the query bounds the count, the ids and
 * the results page alike, so "latest 4" is exactly 4.
 */
final class QueryRecordsTool extends AbstractAiTool
{
    private const DISCLOSURE_LIMIT = 10;

    public static function name(): string
    {
        return 'query_records';
    }

    public static function description(): string
    {
        return 'Structured query over CRM records. For lists, filters, counts, and totals, never to resolve one client by name. Returns a count, a results link token, ids when 10 or fewer match, and their references where the entity has one. Never row data: for one record\'s values call get_record_detail. Build it from the schema document.';
    }

    public static function schema(): array
    {
        return [
            'type'                 => 'object',
            'required'             => ['query'],
            'additionalProperties' => false,
            'properties'           => [
                'query' => [
                    'type'        => 'object',
                    'description' => 'Query object per the schema document: {from, select?, joins?, where?, aggregates?, group_by?, order_by?, limit?, offset?}.',
                ],
            ],
        ];
    }

    public static function safetyClass(): string
    {
        return 'query';
    }

    public static function capability(): string
    {
        return Access::CAP_CORE;
    }

    protected function run(array $params, int $userId): AiToolResult
    {
        $query = is_array($params['query'] ?? null) ? $params['query'] : [];

        $builder = new BotQueryBuilder($userId);
        $repo    = new AIQueryRepository();

        $counted = $builder->compileCount($query);
        $raw     = (int) $repo->value($counted['sql'], $counted['params']);
        $count   = self::effectiveTotal($query, $raw);

        $selected = $builder->compileSelect($query);
        $columns  = $selected['columns'] ?? [];

        $token = AIOmniTokenService::create($userId, $query, $columns);
        $url   = GoController::omniUrl($token);

        $modelData = ['count' => $count, 'token' => $token];

        if ($count > 0 && $count <= self::DISCLOSURE_LIMIT) {
            $compiledIds = $builder->compileIds($query);
            $ids         = array_map('intval', $repo->column($compiledIds['sql'], $compiledIds['params']));
            $ids         = array_slice($ids, 0, self::DISCLOSURE_LIMIT);

            $modelData['ids'] = $ids;

            $refs = $this->referencesFor((string) $query['from'], $ids, $userId);
            if ($refs !== []) {
                $modelData['refs'] = $refs;
            }
        }

        // No link for zero matches: it would open an empty page.
        $links = $count > 0 ? [['label' => 'View results', 'url' => $url]] : [];

        return new AiToolResult(
            message: 'Found ' . $count . ' matching record' . ($count === 1 ? '' : 's') . '.',
            modelData: $modelData,
            links: $links,
            ids: $modelData['ids'] ?? [],
        );
    }

    /** The raw count with the query's own offset and limit applied. */
    private static function effectiveTotal(array $query, int $rawCount): int
    {
        $offset    = max(0, (int) ($query['offset'] ?? 0));
        $available = max(0, $rawCount - $offset);

        if (!isset($query['limit'])) {
            return $available;
        }

        $limit = max(1, min(BotQueryBuilder::MAX_LIMIT, (int) $query['limit']));

        return min($limit, $available);
    }

    /**
     * Reference strings for the disclosed ids, keyed by id. Compiled
     * through the same builder as the query, for the same viewer, so
     * access and soft-delete scoping apply the same way and no
     * hand-written SQL exists.
     *
     * @param int[] $ids
     * @return array<int, string>
     */
    private function referencesFor(string $entity, array $ids, int $userId): array
    {
        $spec   = AISpecRegistry::get($entity);
        $column = $spec !== null ? $spec::referenceColumn() : null;

        if ($column === null || $ids === []) {
            return [];
        }

        $compiled = (new BotQueryBuilder($userId))->compileSelect([
            'from'   => $entity,
            'select' => ['id', $column],
            'where'  => [['field' => 'id', 'operator' => 'IN', 'value' => $ids]],
            'limit'  => self::DISCLOSURE_LIMIT,
        ]);

        $refs = [];

        foreach ((new AIQueryRepository())->rows($compiled['sql'], $compiled['params']) as $row) {
            $reference = trim((string) ($row[$column] ?? ''));

            if ($reference !== '') {
                $refs[(int) $row['id']] = $reference;
            }
        }

        return $refs;
    }
}
