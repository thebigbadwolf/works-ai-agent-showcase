<?php
// src/Utils/BotQueryBuilder.php
// Copyright (c) 2026 The Solo Software Group

namespace TSSG\Works\Utils;

defined('ABSPATH') || exit;

use InvalidArgumentException;
use TSSG\Works\AI\AISpecRegistry;
use TSSG\Works\AI\Abstracts\AbstractAiEntitySpec;
use TSSG\Works\Bootstrap\Access;

/**
 * Compiles a query description from the model into SQL and bound
 * params. A pure builder: it reads entity specs, returns SQL and
 * params, and never touches the database.
 *
 * Every identifier (entity, column, operator, aggregate, join type,
 * sort direction) is checked against a whitelist and fails closed.
 * Values are bound as placeholders and tables as %i identifiers, so
 * there is no keyword blacklist and no escaping of identifiers. A
 * value aimed at an enum column must be one of its declared values,
 * so a guessed value cannot match nothing and return a truthful but
 * wrong count.
 *
 * Joins are INNER and LEFT. LEFT expresses "has none of" and "include
 * zeroes"; RIGHT and FULL OUTER are refused, since the model always
 * picks the root and MySQL has no FULL OUTER. A LEFT join's scope
 * (soft delete, draft, type, read guard) goes in its ON clause,
 * because in WHERE it would drop the null-extended rows and turn the
 * LEFT back into an INNER.
 *
 * The compiler holds the viewer and is the one access check for every
 * caller, because only it sees every aliased entity: a join can hang
 * off any entity in the query, not just the root. The root and each
 * join must carry a capability the viewer holds, checked as each one
 * resolves. An entity whose rows belong to people declares an
 * assignee scope, applied wherever it appears for a viewer who cannot
 * see everyone's schedule.
 */
final class BotQueryBuilder
{
    private const OPERATORS = [
        '=', '!=', '>', '<', '>=', '<=',
        'LIKE', 'NOT LIKE', 'IN', 'NOT IN', 'IS NULL', 'IS NOT NULL',
    ];

    private const AGG_FUNCTIONS = ['COUNT', 'SUM', 'AVG', 'MIN', 'MAX'];

    private const JOIN_TYPES = ['INNER', 'LEFT'];

    public const MAX_LIMIT     = 200;
    private const DEFAULT_LIMIT = 50;
    private const ID_PROBE_LIMIT = 11;

    /**
     * A detail read of one record may select long-form columns a bulk
     * query may not.
     */
    private bool $detailScope = false;

    /** @var array<string, class-string<AbstractAiEntitySpec>> entity => spec */
    private array $aliases = [];

    /** @var array<int, mixed> ordered bound params in SQL textual order */
    private array $params = [];

    /** @var array<string, bool> declared aggregate aliases for this build */
    private array $aggregateAliases = [];

    private ?bool $allSchedules = null;

    public function __construct(
        private int $viewerId,
    ) {
    }

    /**
     * A row-returning query for the results page. Without the limit,
     * the page can wrap the select in a derived table and own the
     * paging.
     *
     * @return array{sql: string, params: array, columns: array<int, string>}
     */
    /**
     * As compileSelect(), with the spec's detail fields allowed too:
     * one record by id cannot become a bulk extract of long text.
     */
    public function compileDetail(array $query): array
    {
        $this->detailScope = true;

        try {
            return $this->compileSelect($query);
        } finally {
            $this->detailScope = false;
        }
    }

    public function compileSelect(array $query, bool $withLimit = true): array
    {
        $parts = $this->parseCommon($query);
        $root  = $parts['root'];
        $spec  = $parts['spec'];

        [$selectSql, $columns] = $this->buildSelect($query, $root, $spec);

        $sql = $selectSql
            . ' ' . $parts['from']
            . $parts['joins']
            . $parts['where']
            . $parts['group']
            . $this->buildOrder($query, $root, $spec)
            . ($withLimit ? $this->buildLimit($query) : '');

        return ['sql' => $sql, 'params' => $this->params, 'columns' => $columns];
    }

    /**
     * With a group by, the count is the number of groups, so the
     * grouped select is wrapped.
     *
     * @return array{sql: string, params: array}
     */
    public function compileCount(array $query): array
    {
        $parts = $this->parseCommon($query);

        if ($parts['group'] !== '') {
            $inner = 'SELECT 1 ' . $parts['from'] . $parts['joins'] . $parts['where'] . $parts['group'];
            $sql   = 'SELECT COUNT(*) FROM (' . $inner . ') AS grouped';
        } else {
            $sql = 'SELECT COUNT(*) ' . $parts['from'] . $parts['joins'] . $parts['where'];
        }

        return ['sql' => $sql, 'params' => $this->params];
    }

    /**
     * The distinct root ids, capped one past the disclosure limit so
     * the caller can tell whether the set is small enough to return.
     * A query with its own limit discloses the ids of that window, so
     * "latest 4" gives those 4.
     *
     * @return array{sql: string, params: array}
     */
    public function compileIds(array $query): array
    {
        $parts = $this->parseCommon($query);
        $root  = $parts['root'];
        $spec  = $parts['spec'];

        if (isset($query['limit']) && empty($query['aggregates'])) {
            $inner = 'SELECT ' . $root . '.id AS id '
                . $parts['from']
                . $parts['joins']
                . $parts['where']
                . $parts['group']
                . $this->buildOrder($query, $root, $spec)
                . $this->buildLimit($query);

            $sql = 'SELECT DISTINCT id FROM (' . $inner . ') AS ids LIMIT ' . self::ID_PROBE_LIMIT;

            return ['sql' => $sql, 'params' => $this->params];
        }

        $sql = 'SELECT DISTINCT ' . $root . '.id AS id '
            . $parts['from']
            . $parts['joins']
            . $parts['where']
            . $parts['group']
            . ' LIMIT ' . self::ID_PROBE_LIMIT;

        return ['sql' => $sql, 'params' => $this->params];
    }

    // -- Shared parse

    /**
     * Resolves root, joins, where and group. Params are bound in
     * textual order: the root table, then each join's table and ON
     * params, then the where params.
     *
     * @return array{root: string, spec: class-string<AbstractAiEntitySpec>, from: string, joins: string, where: string, group: string}
     */
    private function parseCommon(array $query): array
    {
        $this->aliases          = [];
        $this->params           = [];
        $this->aggregateAliases = [];

        $root = (string) ($query['from'] ?? '');

        if ($root === '' || !AISpecRegistry::has($root)) {
            throw new InvalidArgumentException("Unknown entity: '{$root}'.");
        }

        $spec = AISpecRegistry::get($root);
        $this->assertReadable($root, $spec);
        $this->aliases[$root] = $spec;

        // The root table is the first placeholder of every compiled
        // statement, so it is bound before the joins push theirs.
        $this->params[] = $spec::tableName();
        $from = 'FROM %i AS ' . $root;

        $whereScopeEntities = [$root];

        $joins = $this->buildJoins($query, $root, $whereScopeEntities);
        $where = $this->buildWhere($query, $root, $whereScopeEntities);
        $group = $this->buildGroup($query, $root);

        return [
            'root'  => $root,
            'spec'  => $spec,
            'from'  => $from,
            'joins' => $joins,
            'where' => $where,
            'group' => $group,
        ];
    }

    /**
     * LEFT joins carry the joined table's scope in their ON clause and
     * bind its params at once, ahead of any WHERE params. INNER joins
     * leave their scope to the WHERE clause.
     */
    private function buildJoins(array $query, string $root, array &$whereScopeEntities): string
    {
        $joins = $query['joins'] ?? [];

        if (!is_array($joins) || $joins === []) {
            return '';
        }

        $sql = '';

        foreach ($joins as $join) {
            $name         = is_array($join) ? (string) ($join['name'] ?? '') : (string) $join;
            $typeOverride = is_array($join) ? ($join['type'] ?? null) : null;

            [$ownerEntity, $rel] = $this->resolveRelationship($name);

            $targetEntity = (string) $rel['entity'];

            if (!AISpecRegistry::has($targetEntity)) {
                throw new InvalidArgumentException("Join target not registered: '{$targetEntity}'.");
            }

            $targetSpec = AISpecRegistry::get($targetEntity);
            $this->assertReadable($targetEntity, $targetSpec);

            $joinType = strtoupper((string) ($typeOverride ?? $rel['type'] ?? 'INNER'));
            $this->assertJoinType($joinType);

            $ownerSpec = $this->aliases[$ownerEntity];
            $localKey  = (string) $rel['local_key'];
            $foreignKey = (string) $rel['foreign_key'];

            $this->assertColumn($ownerSpec, $localKey, $ownerEntity);
            $this->assertColumn($targetSpec, $foreignKey, $targetEntity);

            $this->aliases[$targetEntity] = $targetSpec;

            $on = $ownerEntity . '.' . $localKey . ' = ' . $targetEntity . '.' . $foreignKey;

            // The joined table is bound as an identifier, and its
            // placeholder precedes the join's own ON params.
            $this->params[] = $targetSpec::tableName();

            if ($joinType === 'LEFT') {
                [$preds, $scopeParams] = $this->scopePredicates($targetEntity, $targetSpec);

                foreach ($preds as $p) {
                    $on .= ' AND ' . $p;
                }

                foreach ($scopeParams as $sp) {
                    $this->params[] = $sp;
                }

                $sql .= ' LEFT JOIN %i AS ' . $targetEntity . ' ON ' . $on;
            } else {
                $sql .= ' INNER JOIN %i AS ' . $targetEntity . ' ON ' . $on;
                $whereScopeEntities[] = $targetEntity;
            }
        }

        return $sql;
    }

    /**
     * The relationship named $name on the first entity already in the
     * query that declares it and whose target is not yet joined.
     *
     * @return array{0: string, 1: array}
     */
    private function resolveRelationship(string $name): array
    {
        foreach ($this->aliases as $ownerEntity => $ownerSpec) {
            $rels = $ownerSpec::relationships();

            if (!isset($rels[$name])) {
                continue;
            }

            $target = (string) ($rels[$name]['entity'] ?? '');

            if ($target !== '' && isset($this->aliases[$target])) {
                continue;
            }

            return [$ownerEntity, $rels[$name]];
        }

        throw new InvalidArgumentException("Unknown or unavailable join: '{$name}'.");
    }

    private function buildWhere(array $query, string $root, array $whereScopeEntities): string
    {
        $parts = [];

        foreach ($whereScopeEntities as $entity) {
            [$preds, $scopeParams] = $this->scopePredicates($entity, $this->aliases[$entity]);

            foreach ($preds as $p) {
                $parts[] = $p;
            }

            foreach ($scopeParams as $sp) {
                $this->params[] = $sp;
            }
        }

        foreach (($query['where'] ?? []) as $cond) {
            $parts[] = $this->buildCondition($cond, $root);
        }

        return $parts === [] ? '' : ' WHERE ' . implode(' AND ', $parts);
    }

    private function buildCondition(array $cond, string $root): string
    {
        $operator = strtoupper((string) ($cond['operator'] ?? '='));

        if (!in_array($operator, self::OPERATORS, true)) {
            throw new InvalidArgumentException("Unsupported operator: '{$operator}'.");
        }

        $field = $this->qualifyField((string) ($cond['field'] ?? ''), $root);

        if ($operator === 'IS NULL' || $operator === 'IS NOT NULL') {
            return $field . ' ' . $operator;
        }

        // Equality and membership against a declared enum column
        // must use declared values; range and pattern operators
        // pass through.
        [$fieldEntity, $fieldColumn] = explode('.', $field, 2);
        $fieldSpec = $this->aliases[$fieldEntity];

        $value = $cond['value'] ?? null;

        if ($operator === 'IN' || $operator === 'NOT IN') {
            if (!is_array($value) || $value === []) {
                throw new InvalidArgumentException("Operator '{$operator}' requires a non-empty list.");
            }

            $placeholders = [];

            foreach ($value as $item) {
                $this->assertEnumValue($fieldSpec, $fieldEntity, $fieldColumn, $item);
                $placeholders[] = $this->bind($item);
            }

            return $field . ' ' . $operator . ' (' . implode(', ', $placeholders) . ')';
        }

        if ($value === null || is_array($value)) {
            throw new InvalidArgumentException("Operator '{$operator}' requires a scalar value.");
        }

        if ($operator === '=' || $operator === '!=') {
            $this->assertEnumValue($fieldSpec, $fieldEntity, $fieldColumn, $value);
        }

        return $field . ' ' . $operator . ' ' . $this->bind($value);
    }

    private function buildGroup(array $query, string $root): string
    {
        $group = $query['group_by'] ?? [];

        if (!is_array($group) || $group === []) {
            return '';
        }

        $cols = [];

        foreach ($group as $ref) {
            $cols[] = $this->qualifyField((string) $ref, $root);
        }

        return ' GROUP BY ' . implode(', ', $cols);
    }

    // -- Select, order, limit

    /**
     * @return array{0: string, 1: array<int, string>}
     */
    private function buildSelect(array $query, string $root, string $spec): array
    {
        $refs = $query['select'] ?? $spec::defaultColumns();

        $select  = [];
        $columns = [];

        foreach ($refs as $ref) {
            $ref = (string) $ref;

            if (str_contains($ref, '.')) {
                [$alias, $col] = explode('.', $ref, 2);
                $qualified = $this->qualifyField($ref, $root);
                $out = $alias . '_' . $col;
            } else {
                $qualified = $this->qualifyField($ref, $root);
                $out = $ref;
            }

            $select[]  = $qualified . ' AS ' . $out;
            $columns[] = $out;
        }

        foreach (($query['aggregates'] ?? []) as $agg) {
            $function = strtoupper((string) ($agg['function'] ?? ''));

            if (!in_array($function, self::AGG_FUNCTIONS, true)) {
                throw new InvalidArgumentException("Unsupported aggregate function: '{$function}'.");
            }

            $alias = (string) ($agg['alias'] ?? '');
            $this->assertAggregateAlias($alias, $columns);

            $fieldRef = (string) ($agg['field'] ?? '');

            if ($function === 'COUNT' && ($fieldRef === '' || $fieldRef === '*')) {
                $expr = 'COUNT(*)';
            } else {
                $expr = $function . '(' . $this->qualifyField($fieldRef, $root) . ')';
            }

            $select[]  = $expr . ' AS ' . $alias;
            $columns[] = $alias;

            $this->aggregateAliases[$alias] = true;
        }

        // id and type ride along for record links when not already
        // selected.
        if (!in_array('id', $columns, true)) {
            $select[] = $root . '.id AS id';
        }

        if (in_array('type', $spec::queryFields(), true) && !in_array('type', $columns, true)) {
            $select[] = $root . '.type AS type';
        }

        return ['SELECT ' . implode(', ', $select), $columns];
    }

    private function buildOrder(array $query, string $root, string $spec): string
    {
        $order = $query['order_by'] ?? null;

        if (is_array($order) && isset($order['field'])) {
            $field     = (string) $order['field'];
            $direction = strtoupper((string) ($order['direction'] ?? 'ASC'));

            if ($direction !== 'ASC' && $direction !== 'DESC') {
                throw new InvalidArgumentException("Invalid sort direction: '{$direction}'.");
            }

            $expr = isset($this->aggregateAliases[$field])
                ? $field
                : $this->qualifyField($field, $root);

            return ' ORDER BY ' . $expr . ' ' . $direction;
        }

        if (in_array('created_at', $spec::queryFields(), true)) {
            return ' ORDER BY ' . $root . '.created_at DESC';
        }

        return ' ORDER BY ' . $root . '.id DESC';
    }

    private function buildLimit(array $query): string
    {
        $limit  = (int) ($query['limit'] ?? self::DEFAULT_LIMIT);
        $limit  = max(1, min(self::MAX_LIMIT, $limit));
        $offset = max(0, (int) ($query['offset'] ?? 0));

        return ' LIMIT ' . $limit . ($offset > 0 ? ' OFFSET ' . $offset : '');
    }

    // -- Validation and helpers

    /**
     * Scope predicates for an entity under its own alias: soft delete,
     * draft, type, the read guard, the viewer guard and the assignee
     * scope, with their params in textual order. The assignee scope
     * applies only to a viewer who cannot see every schedule.
     *
     * @return array{0: array<int, string>, 1: array<int, mixed>}
     */
    private function scopePredicates(string $entity, string $spec): array
    {
        $preds  = [];
        $params = [];

        if ($spec::usesSoftDeletes()) {
            $preds[] = $entity . '.deleted_at IS NULL';
        }

        if ($spec::usesDrafts()) {
            $preds[] = '(' . $entity . '.draft = 0 OR ' . $entity . '.draft IS NULL)';
        }

        $type = $spec::typeScope();

        if ($type !== '') {
            $preds[]  = $entity . '.type = %s';
            $params[] = $type;
        }

        $guard = $spec::readGuard($entity);

        if ($guard !== null) {
            $preds[] = $guard[0];

            foreach ($guard[1] as $p) {
                $params[] = $p;
            }
        }

        $own = $spec::viewerGuard($entity, $this->viewerId);

        if ($own !== null) {
            $preds[] = $own[0];

            foreach ($own[1] as $p) {
                $params[] = $p;
            }
        }

        if (!$this->viewsAllSchedules()) {
            $scope = $spec::assigneeScope($entity, $this->viewerId);

            if ($scope !== null) {
                $preds[] = $scope[0];

                foreach ($scope[1] as $p) {
                    $params[] = $p;
                }
            }
        }

        return [$preds, $params];
    }

    /**
     * Managers see every row; everyone else gets the specs' assignee
     * scopes.
     */
    private function viewsAllSchedules(): bool
    {
        return $this->allSchedules ??= Access::canViewAllSchedules($this->viewerId);
    }

    /**
     * Resolves a possibly qualified field to a safe {alias}.{column},
     * checking both parts against the spec's whitelist.
     */
    private function qualifyField(string $ref, string $root): string
    {
        if (str_contains($ref, '.')) {
            [$alias, $col] = explode('.', $ref, 2);

            if (!isset($this->aliases[$alias])) {
                throw new InvalidArgumentException("Unknown entity in field: '{$ref}'.");
            }

            $this->assertColumn($this->aliases[$alias], $col, $alias);

            return $alias . '.' . $col;
        }

        $this->assertColumn($this->aliases[$root], $ref, $root);

        return $root . '.' . $ref;
    }

    /**
     * The viewer must hold the capability, and the app access, of
     * every entity the query reaches, the root and each join at any
     * depth, so a count cannot leak across access tiers or apps by
     * way of a join.
     */
    private function assertReadable(string $entity, string $spec): void
    {
        if (!AISpecRegistry::readableBy($spec, $this->viewerId)) {
            throw new InvalidArgumentException("You do not have access to {$entity}.");
        }
    }

    private function assertColumn(string $spec, string $column, string $entity): void
    {
        if (in_array($column, $spec::queryFields(), true)) {
            return;
        }

        // A detail read of one record may also select the long-form
        // columns a spec keeps out of its query surface. The
        // exclusion stops a body being pulled across fifty rows at
        // once, not one record being read.
        if ($this->detailScope && in_array($column, $spec::detailFields(), true)) {
            return;
        }

        throw new InvalidArgumentException("Unknown field '{$column}' on '{$entity}'.");
    }

    /**
     * Fails closed with the valid set in a message written for the
     * model, so a guessed value is corrected inside the tool loop
     * instead of matching nothing.
     */
    private function assertEnumValue(string $spec, string $entity, string $column, mixed $value): void
    {
        $options = $spec::enumOptions()[$column] ?? null;

        if ($options === null) {
            return;
        }

        if (is_scalar($value) && array_key_exists((string) $value, $options)) {
            return;
        }

        $given = is_scalar($value) ? (string) $value : gettype($value);

        throw new InvalidArgumentException(
            "Invalid value '{$given}' for {$entity}.{$column}. Valid values: "
            . implode(', ', array_keys($options)) . '.'
        );
    }

    private function assertJoinType(string $type): void
    {
        if (in_array($type, self::JOIN_TYPES, true)) {
            return;
        }

        if ($type === 'RIGHT') {
            throw new InvalidArgumentException(
                'RIGHT joins are not supported. Make the other entity the root and use a LEFT join.'
            );
        }

        if ($type === 'FULL' || $type === 'OUTER' || $type === 'FULL OUTER') {
            throw new InvalidArgumentException(
                'FULL OUTER joins are not supported by the database.'
            );
        }

        throw new InvalidArgumentException("Unsupported join type: '{$type}'.");
    }

    private function assertAggregateAlias(string $alias, array $columns): void
    {
        if (!preg_match('/^[a-z][a-z0-9_]{0,30}$/', $alias)) {
            throw new InvalidArgumentException("Invalid aggregate alias: '{$alias}'.");
        }

        if (in_array($alias, $columns, true) || isset($this->aggregateAliases[$alias])) {
            throw new InvalidArgumentException("Duplicate output alias: '{$alias}'.");
        }
    }

    /** Register a bound value and return its typed placeholder. */
    private function bind(mixed $value): string
    {
        $this->params[] = $value;

        return is_int($value) ? '%d' : '%s';
    }
}
