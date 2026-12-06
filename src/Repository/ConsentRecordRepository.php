<?php
// src/Repository/ConsentRecordRepository.php
// Copyright (c) 2026 The Solo Software Group

namespace TSSG\Works\Repository;

defined('ABSPATH') || exit;

use TSSG\Works\Model\ConsentRecord;

/**
 * Consent ledger repository, append-only. ConsentLedger is the only
 * writer and nothing deletes: there is no deleteOlderThan() here, and
 * its absence is the point. Message logs age out after 90 days, and a
 * STOP has to stay provable for far longer.
 */
final class ConsentRecordRepository extends AbstractRepository
{
    protected string $table = 'tssg_works_consent_ledger';
    protected ?string $modelClass = ConsentRecord::class;

    protected function scopeForViewMode(QueryBuilder $query, string $viewMode): void
    {
        // No deleted_at or draft columns to scope by.
    }

    public function totalCount(): int
    {
        return $this->executeCount($this->query());
    }

    /**
     * Every event for one subject, newest first: what a complaint is
     * answered from.
     *
     * @return ConsentRecord[]
     */
    public function historyFor(string $subjectType, int $subjectId): array
    {
        return $this->execute(
            $this->query()
                ->filter('subject_type', $subjectType)
                ->filter('subject_id', $subjectId)
                ->sortBy('occurred_at', 'DESC')
        );
    }

    /**
     * Every event for a phone number, newest first. Digits only, as
     * the column is written, so a number that has moved between
     * records still resolves.
     *
     * @return ConsentRecord[]
     */
    public function historyForPhone(string $phone): array
    {
        $digits = preg_replace('/\D+/', '', $phone);

        if ($digits === '') {
            return [];
        }

        return $this->execute(
            $this->query()
                ->filter('subject_phone_clean', $digits)
                ->sortBy('occurred_at', 'DESC')
        );
    }

    /**
     * Every event for a person, by their email and the numbers their
     * records hold, oldest first: what a request for their data is
     * answered with.
     *
     * @param list<string> $phones digits only
     * @return ConsentRecord[]
     */
    public function forPerson(string $email, array $phones): array
    {
        $parts = [];
        $args  = [];

        if ($email !== '') {
            $parts[] = 'subject_email = %s';
            $args[]  = $email;
        }
        if ($phones !== []) {
            $parts[] = 'subject_phone_clean IN (' . implode(',', array_fill(0, count($phones), '%s')) . ')';
            $args    = array_merge($args, $phones);
        }
        if ($parts === []) {
            return [];
        }

        return $this->execute(
            $this->query()
                ->wherePrepared('(' . implode(' OR ', $parts) . ')', ...$args)
                ->sortBy('occurred_at', 'ASC')
        );
    }

    // -- Search

    protected function searchConfig(): SearchConfig
    {
        return new SearchConfig(
            columns: [
                'subject_name', 'subject_email', 'subject_phone',
                'reference', 'ip',
            ],
            dateFields: ['occurred_at', 'created_at'],
            includeDeleted: true,
        );
    }
}
