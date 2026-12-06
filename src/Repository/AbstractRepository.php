<?php
// src/Repository/AbstractRepository.php
// Copyright (c) 2026 The Solo Software Group

namespace TSSG\Works\Repository;

defined('ABSPATH') || exit;

use TSSG\Works\Database\Tables;
use TSSG\Works\Model\AbstractModel;
use TSSG\Works\Utils\Pagination\SortCriteria;
use TSSG\Works\Utils\FilterCollection;
use wpdb;
use TSSG\Works\Utils\Log;

/**
 * Default CRUD and query operations for every repository: find,
 * create, update, soft and hard delete, restore, paginated lists,
 * aggregates, token lookups, reference numbers and subtype scoping on
 * shared tables. All SQL lives in repositories; a custom query belongs
 * in the concrete one.
 */
abstract class AbstractRepository
{
    protected string $table;
    protected ?string $modelClass = null;
    protected string $primaryKey = 'id';
    protected wpdb $db;

    public function __construct()
    {
        global $wpdb;
        $this->db = $wpdb;
        $this->table = $wpdb->prefix . $this->table;
    }

    public function getTable(): string
    {
        return $this->table;
    }

    /**
     * Expose wpdb for QueryBuilder's wherePrepared().
     */
    public function getDb(): wpdb
    {
        return $this->db;
    }

    // -- Column cache

    /** @var array<string, string[]> */
    private static array $columnCache = [];

    protected function tableColumns(): array
    {
        if (isset(self::$columnCache[$this->table])) {
            return self::$columnCache[$this->table];
        }

        $cols = $this->db->get_col(
            $this->db->prepare('SHOW COLUMNS FROM %i', $this->table)
        );

        return self::$columnCache[$this->table] = $cols ?: [];
    }

    /**
     * Drops keys that are not real columns. Fails open when the schema
     * cannot be read, so wpdb gives a descriptive error.
     */
    protected function filterToColumns(array $data): array
    {
        $cols = $this->tableColumns();
        if (!$cols) {
            return $data;
        }
        return array_intersect_key($data, array_flip($cols));
    }
    
    /**
     * Cleans a data array for INSERT or UPDATE: strips the primary
     * key, immutable fields on update, generated columns and unknown
     * columns.
     */
    protected function prepareForPersist(array $data, bool $isUpdate): array
    {
        unset($data['id']);

        if ($isUpdate) {
            unset($data['created_at']);
        }

        if ($this->modelClass) {
            foreach ($this->modelClass::persistExclude() as $key) {
                unset($data[$key]);
            }
        }

        return $this->filterToColumns($data);
    }

    // -- Query builder

    public function query(): QueryBuilder
    {
        return new QueryBuilder($this);
    }

    // -- Subtype scoping

    /**
     * Adds a type filter when the model declares a TYPE constant, so
     * find() and findOneBy() never load another subtype from a shared
     * table.
     */
    protected function applyTypeScope(QueryBuilder $query): void
    {
        $type = defined($this->modelClass . '::TYPE')
            ? $this->modelClass::TYPE
            : '';

        if ($type !== '') {
            $query->filter('type', $type);
        }
    }

    // -- Hydration

    /**
     * Builds a model from a raw row. Repositories of shared tables
     * override this to build the right subclass.
     */
    protected function hydrateRow(array $row): AbstractModel
    {
        return new $this->modelClass($row);
    }

    // -- CRUD

    public function find(int $id): ?AbstractModel
    {
        $query = $this->query()
            ->filter('id', $id)
            ->limit(1);

        $this->applyTypeScope($query);

        [$sql, $params] = $query->toSelectSql();

        $row = $this->db->get_row(
            $this->db->prepare($sql, $params),
            ARRAY_A
        );

        return $row ? $this->hydrateRow($row) : null;
    }

    public function findOneBy(string $column, mixed $value, bool $includeDeleted = false): ?AbstractModel
    {
        $query = $this->query()
            ->filter($column, $value)
            ->limit(1);

        $this->applyTypeScope($query);

        if (!$includeDeleted && $this->schemaHasColumn('deleted_at')) {
            $query->excludeDeleted();
        }

        [$sql, $params] = $query->toSelectSql();

        $row = $this->db->get_row(
            $this->db->prepare($sql, $params),
            ARRAY_A
        );

        return $row ? $this->hydrateRow($row) : null;
    }

    public function findRaw(int $id): ?array
    {
        $row = $this->db->get_row(
            $this->db->prepare(
                "SELECT * FROM %i
                 WHERE %i = %d LIMIT 1",
                $this->table,
                $this->primaryKey,
                $id
            ),
            ARRAY_A
        );

        return $row ?: null;
    }

    /**
     * Finds by primary key with no type scope, hydrating the right
     * concrete model. Includes soft-deleted rows, so list actions can
     * act on trashed records.
     */
    public function findAny(int $id): ?AbstractModel
    {
        $row = $this->findRaw($id);
        return $row ? $this->hydrateRow($row) : null;
    }

    /**
     * All non-deleted, non-draft records. Each scope applies only where
     * the schema declares the column it reads.
     */
    public function all(): array
    {
        $query = $this->query();

        if ($this->schemaHasColumn('deleted_at')) {
            $query->excludeDeleted();
        }

        if ($this->schemaHasColumn('draft')) {
            $query->excludeDrafts();
        }

        return $this->execute($query);
    }

    public function create(AbstractModel $model): bool
    {
        $data   = $this->prepareForPersist($model->toArray(), false);
        $result = $this->db->insert($this->table, $data);

        if ($result === false) {
            Log::debug('[AbstractRepository::create] FAILED: ' . $this->db->last_error);
            return false;
        }

        $model->id = $this->db->insert_id;
        return true;
    }

    /**
     * Writes only the columns that changed since the model was
     * loaded, so two requests that each change one field of a record
     * both land; a whole-row write let the later one put the earlier
     * one's field back. updated_at rides every write, because a
     * statement that leaves it out has MySQL stamp it on the database
     * server's clock, not the site's.
     */
    public function update(AbstractModel $model): bool
    {
        $row  = $this->prepareForPersist($model->toArray(), true);
        $data = $model->changedColumns($row);

        if (array_key_exists('updated_at', $row)) {
            $data['updated_at'] = $row['updated_at'];
        }

        if ($data === []) {
            return true;
        }

        $result = $this->db->update($this->table, $data, ['id' => $model->id]);

        if ($result === false) {
            Log::debug('[AbstractRepository::update] FAILED: ' . $this->db->last_error);
            return false;
        }

        return true;
    }

    public function softDelete(int $id): bool
    {
        $now = current_time('mysql');

        [$sql, $params] = $this->query()
            ->filter($this->primaryKey, $id)
            ->where('deleted_at IS NULL')
            ->toUpdateSql(['deleted_at' => $now, 'updated_at' => $now]);

        $result = $this->db->query($this->db->prepare($sql, $params));

        return $result !== false;
    }

    public function restore(int $id): bool
    {
        [$sql, $params] = $this->query()
            ->filter($this->primaryKey, $id)
            ->where('deleted_at IS NOT NULL')
            ->toUpdateSql([
                'deleted_at'  => null,
                'updated_at'  => current_time('mysql'),
            ]);

        $result = $this->db->query($this->db->prepare($sql, $params));

        return $result !== false && $result > 0;
    }

    public function hardDelete(int $id): bool
    {
        $result = $this->db->delete($this->table, ['id' => $id]);
        return $result !== false;
    }
    
    public function get(int $id): AbstractModel
    {
        $model = $this->find($id);

        if ($model === null) {
            throw new \RuntimeException(
                static::class . "::get({$id}) -- record not found"
            );
        }

        return $model;
    }

    /**
     * Loads by primary key in no guaranteed order, to prime caches.
     *
     * @param int[] $ids
     * @return AbstractModel[]
     */
    public function findByIds(array $ids): array
    {
        $ids = array_values(array_unique(array_filter(
            array_map('intval', $ids),
            fn($id) => $id > 0
        )));

        if (empty($ids)) {
            return [];
        }

        $placeholders = implode(',', array_fill(0, count($ids), '%d'));

        return $this->execute(
            $this->query()->where(
                $this->db->prepare("id IN ({$placeholders})", ...$ids)
            )
        );
    }

    /**
     * How many rows the table holds and when one last changed, as one
     * string. A report cached on this table turns its cache over when
     * it moves. For a table with updated_at.
     */
    public function changeStamp(): string
    {
        $row = $this->db->get_row(
            $this->db->prepare('SELECT COUNT(*) AS held, COALESCE(MAX(updated_at), %s) AS latest FROM %i', '', $this->table),
            ARRAY_A
        );

        return (int) ($row['held'] ?? 0) . '@' . (string) ($row['latest'] ?? '');
    }

    // -- Write execution

    /** Returns the affected row count, 0 on error. */
    protected function executeDelete(QueryBuilder $query): int
    {
        [$sql, $params] = $query->toDeleteSql();

        $result = $this->db->query($this->db->prepare($sql, $params));

        return $result !== false ? (int) $result : 0;
    }

    /** Returns the affected row count, 0 on error. */
    protected function executeUpdate(QueryBuilder $query, array $data): int
    {
        [$sql, $params] = $query->toUpdateSql($data);

        $result = $this->db->query($this->db->prepare($sql, $params));

        return $result !== false ? (int) $result : 0;
    }

    // -- Token and reference lookups

    public function findByToken(string $token): ?AbstractModel
    {
        $token = trim((string) $token);
        if ($token === '') {
            return null;
        }
        return $this->findOneBy('public_token', $token);
    }

    /**
     * Next sequential reference number for a prefix such as INV. Raw
     * SQL, because MAX(CAST(SUBSTRING(...))) is not expressible
     * through QueryBuilder; the table is still bound as %i.
     */
    public function nextReferenceNumber(string $prefix): int
    {
        $pattern = $prefix . '-%';

        $max = $this->db->get_var(
            $this->db->prepare(
                "SELECT MAX(
                    CAST(SUBSTRING(reference_number, %d) AS UNSIGNED)
                 )
                 FROM %i
                 WHERE reference_number LIKE %s",
                strlen($prefix) + 2,
                $this->table,
                $pattern
            )
        );

        return ((int) $max) + 1;
    }

    // -- Pagination

    /**
     * View-mode scoping for paginated queries. Repositories without
     * draft or deleted_at columns override it.
     */
    protected function scopeForViewMode(QueryBuilder $query, string $viewMode): void
    {
        match ($viewMode) {
            'drafts' => $query->excludeDeleted()->where('draft = 1'),
            'trash'  => $query->excludeDrafts()->where('deleted_at IS NOT NULL'),
            default  => $query->excludeDeleted()->excludeDrafts(),
        };
    }

    public function findPaginated(
        FilterCollection $filters,
        SortCriteria $sort,
        int $perPage,
        int $page,
        string $viewMode = 'default'
    ): array {
        $filters = $filters->expand($this->modelClass);
        $sort    = $this->declaredSort($sort);
        $query   = $this->query();

        $this->scopeForViewMode($query, $viewMode);

        $query->filters($filters)
              ->sort($sort)
              ->paginate($perPage, $page);

        if ($filters->has('search')) {
            $orderedIds = $this->getSearchOrderedIds(
                $filters->getValue('search'), $sort
            );
            $query->withOrderedIds(empty($orderedIds) ? [-1] : $orderedIds);
        }

        return $this->execute($query);
    }

    public function countFiltered(
        FilterCollection $filters,
        string $viewMode = 'default'
    ): int {
        $filters = $filters->expand($this->modelClass);
        $query = $this->query();

        $this->scopeForViewMode($query, $viewMode);

        $query->filters($filters);

        if ($filters->has('search')) {
            $orderedIds = $this->getSearchOrderedIds(
                $filters->getValue('search'), null
            );
            $query->withOrderedIds(empty($orderedIds) ? [-1] : $orderedIds);
        }

        return $this->executeCount($query);
    }

    // -- Execution

    public function execute(QueryBuilder $query): array
    {
        [$sql, $params] = $query->toSelectSql();

        if ($sql === '') {
            return [];
        }

        $rows = $this->db->get_results($this->db->prepare($sql, $params), ARRAY_A);

        if ($rows === null) {
            return [];
        }

        return array_map(fn($row) => $this->hydrateRow($row), $rows);
    }

    public function executeCount(QueryBuilder $query): int
    {
        [$sql, $params] = $query->toCountSql();

        if ($sql === '') {
            return 0;
        }

        return (int) $this->db->get_var($this->db->prepare($sql, $params));
    }

    /** Returns the raw value; callers cast it. */
    protected function aggregate(QueryBuilder $query, string $function, string $column): mixed
    {
        [$sql, $params] = $query->toAggregateSql($function, $column);

        return $this->db->get_var($this->db->prepare($sql, $params));
    }

    // -- Schema capabilities

    /** Resolved Table classes, keyed by prefixed table name. */
    private static array $tableClasses = [];

    protected function tableClass(): ?string
    {
        if (!array_key_exists($this->table, self::$tableClasses)) {
            self::$tableClasses[$this->table] = $this->resolveTableClass();
        }

        return self::$tableClasses[$this->table];
    }

    private function resolveTableClass(): ?string
    {
        foreach (Tables::all() as $class) {
            if ($class::tableName() === $this->table) {
                return $class;
            }
        }

        return null;
    }

    /**
     * False when the table is unregistered, so callers fail toward
     * skipping optional work.
     */
    protected function schemaHasColumn(string $column): bool
    {
        $class = $this->tableClass();

        return $class !== null && $class::hasColumn($column);
    }

    /**
     * The updated_at stamp an UPDATE writes when its caller names none,
     * on the site's clock, or null when the table has no such column.
     */
    public function updateStamp(): ?string
    {
        return $this->schemaHasColumn('updated_at') ? current_time('mysql') : null;
    }

    /**
     * The requested sort when its field is a column the schema
     * declares, otherwise the default, so a plausible name that is
     * not on this table never reaches MySQL.
     */
    protected function declaredSort(SortCriteria $sort): SortCriteria
    {
        if ($this->tableClass() === null || $this->schemaHasColumn($sort->field)) {
            return $sort;
        }

        return SortCriteria::default();
    }

    // -- Cleanup queries

    /** No-op when the schema has no draft column. */
    public function findDraftIdsBefore(string $cutoff): array
    {
        if (!$this->schemaHasColumn('draft')) {
            return [];
        }

        [$sql, $params] = $this->query()
            ->select('id')
            ->filter('draft', 1)
            ->filter('created_at', $cutoff, '<')
            ->toSelectSql();

        return array_map(
            'intval',
            $this->db->get_col($this->db->prepare($sql, $params))
        );
    }

    /** No-op when the schema has no deleted_at column. */
    public function findSoftDeletedIdsBefore(string $cutoff): array
    {
        if (!$this->schemaHasColumn('deleted_at')) {
            return [];
        }

        [$sql, $params] = $this->query()
            ->select('id')
            ->where('deleted_at IS NOT NULL')
            ->filter('deleted_at', $cutoff, '<')
            ->toSelectSql();

        return array_map(
            'intval',
            $this->db->get_col($this->db->prepare($sql, $params))
        );
    }

    // -- Search support

    private ?SearchQuery $searchQueryInstance = null;

    /** Overridden by repositories with searchable columns. */
    protected function searchConfig(): ?SearchConfig
    {
        return null;
    }

    protected function searchQuery(): ?SearchQuery
    {
        if ($this->searchQueryInstance === null) {
            $config = $this->searchConfig();
            if ($config !== null) {
                $this->searchQueryInstance = new SearchQuery($this, $config);
            }
        }
        return $this->searchQueryInstance;
    }

    protected function getSearchOrderedIds(
        string $searchTerm,
        ?SortCriteria $sort = null
    ): array {
        $sq = $this->searchQuery();
        return $sq ? $sq->orderedIds($searchTerm, $sort) : [];
    }

    /** @return AbstractModel[] */
    public function search(string $term): array
    {
        $sq = $this->searchQuery();
        return $sq ? $sq->search($term) : [];
    }
}
