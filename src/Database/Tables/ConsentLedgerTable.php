<?php
// src/Database/Tables/ConsentLedgerTable.php
// Copyright (c) 2026 The Solo Software Group

namespace TSSG\Works\Database\Tables;

defined('ABSPATH') || exit;

/**
 * Append-only record of every consent event, with no foreign keys on
 * purpose. A consent record is the business's defence against a TCPA
 * claim, which can come years later, while a client row is purged 30
 * days after a soft delete. A cascade would destroy the evidence when
 * it is most needed, so the name, email and phone are copied onto the
 * row as they stood when consent moved.
 *
 * disclosure_text holds the full text shown, not a pointer to the
 * setting, since that text is editable and today's value says nothing
 * about last year's screen. consent_type carries the scope as one
 * value (sms, sms_marketing, marketing), because "what did they agree
 * to" should be one question with one answer.
 *
 * Each ENUM stays on one line, since dbDelta parses the definition
 * line by line. There is no deleted_at, draft or updated_at column:
 * nothing here is edited or trashed, and the missing columns keep the
 * cleanup tasks away from these rows.
 */
final class ConsentLedgerTable extends AbstractTable
{
    protected const MODULE = 'works';

    protected static function tableSuffix(): string { return 'consent_ledger'; }

    protected function schema(): string
    {
        return "
            id                  BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            consent_type        ENUM('sms','sms_marketing','marketing') NOT NULL DEFAULT 'sms',
            event               ENUM('granted','revoked') NOT NULL DEFAULT 'granted',
            method              ENUM('token_link','inbound_sms','optin_link','unsubscribe_link','number_changed','staff_profile','admin_attested','client_page') NOT NULL DEFAULT 'token_link',
            subject_type        ENUM('client','contact','user') NOT NULL DEFAULT 'client',
            subject_id          BIGINT UNSIGNED NULL,
            client_id           BIGINT UNSIGNED NULL,
            subject_name        VARCHAR(200) NULL,
            subject_email       VARCHAR(255) NULL,
            subject_phone       VARCHAR(50) NULL,
            subject_phone_clean VARCHAR(20) NULL,
            ip                  VARCHAR(45) NULL,
            user_agent          VARCHAR(255) NULL,
            disclosure_text     TEXT NULL,
            reference           VARCHAR(100) NULL,
            actor_user_id       BIGINT UNSIGNED NULL,
            occurred_at         DATETIME NOT NULL,
            created_at          DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,

            PRIMARY KEY (id),
            INDEX idx_consent_type  (consent_type),
            INDEX idx_event         (event),
            INDEX idx_subject       (subject_type, subject_id),
            INDEX idx_client_id     (client_id),
            INDEX idx_phone_clean   (subject_phone_clean),
            INDEX idx_occurred_at   (occurred_at)";
    }
}
