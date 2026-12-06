<?php
// src/Service/ConsentLedger.php
// Copyright (c) 2026 The Solo Software Group

namespace TSSG\Works\Service;

defined('ABSPATH') || exit;

use TSSG\Works\Crm\Model\AbstractClient;
use TSSG\Works\Model\ConsentRecord;
use TSSG\Works\Crm\Model\Contact;
use TSSG\Works\Settings\UserSettings;

/**
 * The only writer to the consent ledger. Every path that moves consent
 * calls through here, so the snapshot is taken the same way each time
 * and a new capture path cannot invent its own shape.
 *
 * A failed write never blocks the consent change itself. Refusing to
 * honour a STOP because an audit row would not save is the wrong way
 * round: the subscriber's instruction comes first, and the failure
 * goes to the debug log.
 */
final class ConsentLedger
{
    /**
     * Records an event for a client or contact. $phoneOverride is for a
     * number change, where the row must carry the number the event
     * concerns rather than the one now on the record.
     *
     * @param string $type  ConsentRecord::TYPE_*
     * @param string $event ConsentRecord::EVENT_*
     */
    public static function record(
        string $type,
        string $event,
        object $record,
        ConsentEvidence $evidence,
        ?string $phoneOverride = null
    ): void {
        $phone = $phoneOverride !== null
            ? trim($phoneOverride)
            : trim((string) ($record->phone ?? ''));

        self::write($type, $event, $evidence, [
            'subject_type'  => self::subjectType($record),
            'subject_id'    => (int) ($record->id ?? 0),
            'client_id'     => self::clientId($record),
            'subject_name'  => self::nameOf($record),
            'subject_email' => trim((string) ($record->email ?? '')),
            'subject_phone' => $phone,
        ]);
    }

    /**
     * Records an event for a team member. Staff are subscribers under
     * TCPA too. Their number lives in user meta, so the snapshot is
     * built from UserSettings.
     */
    public static function recordStaff(
        string $event,
        int $userId,
        ConsentEvidence $evidence
    ): void {
        self::write(ConsentRecord::TYPE_SMS, $event, $evidence, [
            'subject_type'  => ConsentRecord::SUBJECT_USER,
            'subject_id'    => $userId,
            'client_id'     => null,
            'subject_name'  => UserSettings::displayName($userId),
            'subject_email' => UserSettings::emailOverride($userId),
            'subject_phone' => UserSettings::phone($userId),
        ]);
    }

    private static function write(
        string $type,
        string $event,
        ConsentEvidence $evidence,
        array $subject
    ): void {
        try {
            $entry = new ConsentRecord();

            $entry->consent_type        = $type;
            $entry->event               = $event;
            $entry->method              = $evidence->method;
            $entry->subject_type        = $subject['subject_type'];
            $entry->subject_id          = $subject['subject_id'] ?: null;
            $entry->client_id           = $subject['client_id'];
            $entry->subject_name        = $subject['subject_name'] ?: null;
            $entry->subject_email       = $subject['subject_email'] ?: null;
            $entry->subject_phone       = $subject['subject_phone'] ?: null;
            $entry->subject_phone_clean = self::digits($subject['subject_phone']);
            $entry->ip                  = $evidence->ip ?: null;
            $entry->user_agent          = $evidence->userAgent ?: null;
            $entry->disclosure_text     = $evidence->disclosure ?: null;
            $entry->reference           = $evidence->reference ?: null;
            $entry->actor_user_id       = get_current_user_id() ?: null;
            $entry->occurred_at         = current_time('mysql');

            $entry->save();
        } catch (\Throwable $e) {
            \TSSG\Works\Utils\Log::debug(
                '[ConsentLedger] could not record ' . $event . ': ' . $e->getMessage()
            );
        }
    }

    private static function subjectType(object $record): string
    {
        return $record instanceof Contact
            ? ConsentRecord::SUBJECT_CONTACT
            : ConsentRecord::SUBJECT_CLIENT;
    }

    /**
     * The client the event belongs under. A contact carries its
     * parent id; a client is its own.
     */
    private static function clientId(object $record): ?int
    {
        if ($record instanceof AbstractClient) {
            return (int) $record->id ?: null;
        }

        return (int) ($record->client_id ?? 0) ?: null;
    }

    private static function nameOf(object $record): string
    {
        if (method_exists($record, 'fullName')) {
            $name = trim((string) $record->fullName());
            if ($name !== '') {
                return $name;
            }
        }

        return trim((string) ($record->title ?? ''));
    }

    private static function digits(string $phone): ?string
    {
        $digits = preg_replace('/\D+/', '', $phone);

        return $digits !== '' ? $digits : null;
    }
}
