<?php
// src/Handlers/AIUndoHandler.php
// Copyright (c) 2026 The Solo Software Group

namespace TSSG\Works\Handlers;

defined('ABSPATH') || exit;

use TSSG\Works\AI\AiAccessGuard;
use TSSG\Works\AI\AISpecRegistry;
use TSSG\Works\AI\AIUndoTokenService;
use TSSG\Works\Model\ActivityLog;
use TSSG\Works\Model\AIConversation;
use TSSG\Works\Utils\Lock;
use TSSG\Works\Utils\ValidationError;

/**
 * Reverses the reviewable change a live undo token describes. A field
 * update writes its captured prior values back; a sub-record removal
 * restores the soft-deleted row. Either way the spec's afterUpdate
 * hook runs, so a reversed line item leaves its parent's totals as
 * correct as the change did.
 *
 * The web panel's Undo chip posts to handle(); an AI app reaches
 * reverse() through its undo tool. Both check that the token belongs
 * to the acting user, channel and connection, log the reversal on the
 * record's activity log, and burn the token. A token in use by one
 * request refuses a second.
 *
 * Only what the assistant may still write goes back. A field the spec
 * no longer lists as updatable is refused, and so is a record that has
 * since been locked, or whose fields no longer read as the assistant
 * left them, since writing the old values back would also undo
 * somebody else's later change.
 */
final class AIUndoHandler extends AbstractAjaxHandler
{
    protected static function nonceAction(): string
    {
        return 'tssg_ai_undo';
    }

    protected static function actions(): array
    {
        return ['tssg_ai_undo' => 'handle'];
    }

    public static function handle(): array
    {
        return self::reverse(
            get_current_user_id(),
            AIConversation::CHANNEL_WEB,
            self::requireString('token')
        );
    }

    /**
     * Reverses the change a token describes, for the user and channel
     * it was minted for, and from an AI app for the same connection.
     *
     * @return array{message: string, entity: string, id: int}
     * @throws AjaxException when the token is missing, foreign, expired or the change can no longer be undone
     */
    public static function reverse(int $userId, string $channel, string $token, int $grantId = 0): array
    {
        // Fail closed: undo is an assistant action, and the channel's
        // own gate decides whether the assistant may act at all.
        $denial = AiAccessGuard::channelDenial($userId, $channel);

        if ($denial !== null) {
            throw new AjaxException($denial);
        }

        if (!preg_match('/^u_[A-Za-z0-9]{24}$/', $token)) {
            throw new AjaxException('This undo has expired.');
        }

        $lock = 'ai_undo_' . md5($token);

        if (!Lock::acquire($lock, 30)) {
            throw new AjaxException('That undo is already running.');
        }

        try {
            $payload = AIUndoTokenService::read($token);

            if ($payload === null) {
                throw new AjaxException('This undo has expired.');
            }

            $tokenChannel = (string) ($payload['channel'] ?? AIConversation::CHANNEL_WEB);

            if ((int) ($payload['user_id'] ?? 0) !== $userId
                || $tokenChannel !== $channel
                || ($channel === AIConversation::CHANNEL_MCP && (int) ($payload['grant_id'] ?? 0) !== $grantId)
            ) {
                throw new AjaxException('This undo is not available.');
            }

            $entity = (string) ($payload['entity'] ?? '');
            $id     = (int) ($payload['id'] ?? 0);
            $action = (string) ($payload['action'] ?? AIUndoTokenService::ACTION_FIELDS);
            $before = is_array($payload['before'] ?? null) ? $payload['before'] : [];
            $after  = is_array($payload['after'] ?? null) ? $payload['after'] : [];

            $spec = AISpecRegistry::get($entity);

            if ($spec === null) {
                AIUndoTokenService::delete($token);
                throw new AjaxException('There is nothing to undo.');
            }

            // An undo is a write, so it asks what the change asked:
            // the entity's capability and its app's access, either of
            // which can be revoked inside the window.
            if (!AISpecRegistry::readableBy($spec, $userId)) {
                throw new AjaxException('This undo is not available.');
            }

            // A field the spec has since withdrawn is not written back.
            if ($action !== AIUndoTokenService::ACTION_RESTORE
                && array_diff(array_keys($before), $spec::updatableFields()) !== []
            ) {
                AIUndoTokenService::delete($token);
                throw new AjaxException('This change can no longer be undone.');
            }

            $message = $action === AIUndoTokenService::ACTION_RESTORE
                ? self::restoreRecord($spec, $id, $token)
                : self::revertFields($spec, $id, $before, $after, $token, $userId);

            AIUndoTokenService::delete($token);

            return [
                'message' => $message,
                'entity'  => $entity,
                'id'      => $id,
            ];
        } finally {
            Lock::release($lock);
        }
    }

    /**
     * @param array<string, mixed>  $before Field => prior value.
     * @param array<string, string> $after  Field => value the assistant wrote, in comparable form.
     */
    private static function revertFields(
        string $spec,
        int $id,
        array $before,
        array $after,
        string $token,
        int $userId
    ): string {
        if (empty($before)) {
            throw new AjaxException('There is nothing to undo.');
        }

        $record = self::loadRecord($spec, $id);
        if (!$record) {
            throw new AjaxException('That record is no longer available.');
        }

        // The record may have been locked during the window, such as
        // a line item whose invoice was sent. The rule that would
        // refuse the change now refuses the reversal.
        if ($spec::updateBlockedReason($record, array_keys($before)) !== null) {
            AIUndoTokenService::delete($token);
            throw new AjaxException(
                'That record is locked now (for example, the invoice was sent), so this can\'t be undone here. Open it in the CRM.'
            );
        }

        // The model's own field rules bind the undo as they bound the
        // change.
        foreach ($before as $field => $value) {
            $check = $record->validateField($field, $value);
            if ($check instanceof ValidationError && $check->blocksSave()) {
                AIUndoTokenService::delete($token);
                throw new AjaxException('This can\'t be undone here: ' . $check->message . ' Open it in the CRM.', 409);
            }
        }

        // It may also have been edited again since. Writing the old
        // values over a later change would undo more than the
        // assistant did.
        foreach ($after as $field => $written) {
            if (AIUndoTokenService::comparable($record->{$field} ?? null) !== (string) $written) {
                AIUndoTokenService::delete($token);
                throw new AjaxException(
                    'This record changed after the AI edited it, so undoing could overwrite a later change. Undo it in the CRM.'
                );
            }
        }

        foreach ($before as $field => $value) {
            $record->{$field} = $value;
        }

        if (!$record->save()) {
            throw new AjaxException('Could not undo the change.');
        }

        $changed = array_keys($before);

        $spec::afterUpdate($record, $changed);

        self::log($record, 'Reverted AI field update: ' . implode(', ', $changed), $userId);

        return 'Change undone.';
    }

    /**
     * find() excludes deleted rows, so the row is loaded after the
     * restore; findAny() first tells a row already back from one that
     * is gone for good.
     */
    private static function restoreRecord(string $spec, int $id, string $token): string
    {
        $model = $spec::modelClass();

        $current = $model::findAny($id);

        if ($current && empty($current->deleted_at)) {
            AIUndoTokenService::delete($token);
            throw new AjaxException('That removal was already undone.');
        }

        // The question the removal asked, asked again: a line removed
        // from an open invoice does not come back once the invoice is
        // paid.
        $blocked = $current ? $spec::updateBlockedReason($current, []) : null;
        if ($blocked !== null) {
            throw new AjaxException($blocked, 409);
        }

        if (!$model::restoreById($id)) {
            throw new AjaxException('Could not undo the removal.');
        }

        $record = self::loadRecord($spec, $id);
        if (!$record) {
            throw new AjaxException('That record is no longer available.');
        }

        $spec::afterUpdate($record, ['deleted_at']);

        self::log($record, 'Reverted AI removal', get_current_user_id());

        return 'Removal undone.';
    }

    private static function log(object $record, string $description, int $userId): void
    {
        ActivityLog::record(
            $record,
            'updated',
            $description,
            ['via_ai' => true],
            'admin',
            $userId ?: null
        );
    }

    /**
     * Models with subtypes resolve through resolveById(), every other
     * model through find().
     */
    private static function loadRecord(string $specClass, int $id): ?object
    {
        $model = $specClass::modelClass();

        if (method_exists($model, 'resolveById')) {
            return $model::resolveById($id);
        }

        return $model::find($id);
    }
}
