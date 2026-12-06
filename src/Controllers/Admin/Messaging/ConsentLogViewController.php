<?php
// src/Controllers/Admin/Messaging/ConsentLogViewController.php
// Copyright (c) 2026 The Solo Software Group

namespace TSSG\Works\Controllers\Admin\Messaging;

defined('ABSPATH') || exit;

use TSSG\Works\Controllers\Admin\Abstract\AbstractViewController;
use TSSG\Works\Crm\Model\AbstractClient;
use TSSG\Works\Model\AbstractModel;
use TSSG\Works\Model\ConsentRecord;
use TSSG\Works\Settings\UserSettings;
use TSSG\Works\Utils\FormatUtils;

/**
 * Read-only view of one consent event: the page opened when a
 * complaint arrives. It shows the whole record, including what was
 * consented to, how it was captured, from which address and browser,
 * and the disclosure text on screen at the time. A row can outlive the
 * client it describes, so a missing record renders as a muted label
 * and the evidence still reads.
 */
class ConsentLogViewController extends AbstractViewController
{
    protected function modelClass(): string
    {
        return ConsentRecord::class;
    }

    protected function viewPath(): string
    {
        return 'admin.modules.messaging.consent-log-view';
    }

    protected function pageTitle(): string
    {
        return 'Consent Record';
    }

    protected function menuTitle(): string
    {
        return '';
    }

    protected function menuSlug(): string
    {
        return 'tssg-consent-log-view';
    }

    protected function backSlug(): string
    {
        return 'tssg-logs';
    }

    protected function modelLabel(): string
    {
        return 'Consent record';
    }

    protected function afterModelLoaded(AbstractModel $model): array
    {
        /** @var ConsentRecord $model */

        return [
            'subject'          => $this->buildSubjectRow($model),
            'occurredAtLabel'  => $model->occurred_at
                ? FormatUtils::date($model->occurred_at, 'M j, Y g:i A')
                : '',
            'loggedAtLabel'    => $model->created_at
                ? FormatUtils::date($model->created_at, 'M j, Y g:i A')
                : '',
            'actorLabel'       => $this->actorLabel($model),
        ];
    }

    /**
     * The subject as a display row, linked when the record still
     * exists.
     *
     * @return array{label: string, url: string|null, deleted: bool}
     */
    private function buildSubjectRow(ConsentRecord $model): array
    {
        $label     = $model->subjectDisplay();
        $clientId  = (int) ($model->client_id ?? 0);

        if ($model->subject_type === ConsentRecord::SUBJECT_USER || $clientId === 0) {
            return ['label' => $label, 'url' => null, 'deleted' => false];
        }

        $client = AbstractClient::resolveById($clientId);

        if (!$client) {
            return [
                'label'   => $label . ' (record deleted)',
                'url'     => null,
                'deleted' => true,
            ];
        }

        $type = $client->type ?? 'residential';

        return [
            'label'   => $label,
            'url'     => admin_url(
                'admin.php?page=tssg-client-' . $type . '&id=' . (int) $client->id
            ),
            'deleted' => false,
        ];
    }

    /**
     * The staff account signed in when the event was recorded. Blank on
     * the public paths, the normal case: a subscriber acting for
     * themselves has no actor.
     */
    private function actorLabel(ConsentRecord $model): string
    {
        $actorId = (int) ($model->actor_user_id ?? 0);

        if ($actorId === 0) {
            return '';
        }

        $user = get_userdata($actorId);

        return $user ? UserSettings::displayName($actorId) : 'User #' . $actorId;
    }
}
