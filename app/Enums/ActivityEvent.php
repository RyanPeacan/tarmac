<?php

declare(strict_types=1);

namespace App\Enums;

use Filament\Support\Contracts\HasLabel;
use Illuminate\Support\Str;

enum ActivityEvent: string implements HasLabel
{
    case AdminToolCalled = 'token.admin_tool_called';
    case AgentCreated = 'agent.created';
    case AgentEdited = 'agent.edited';
    case AppConnected = 'user.app_connected';
    case AppDisconnected = 'user.app_disconnected';
    case AppInstalled = 'app.installed';
    case AttachmentAdded = 'card.attachment_added';
    case AttachmentDeleted = 'card.attachment_deleted';
    case BlockerAdded = 'card.blocker_added';
    case BlockerRemoved = 'card.blocker_removed';
    case CardArchived = 'card.archived';
    case CardClaimed = 'card.claimed';
    case CardCreated = 'card.created';
    case CardDeleted = 'card.deleted';
    case CardDeletedForGood = 'card.deleted_for_good';
    case CardEdited = 'card.edited';
    case CardLabelsChanged = 'card.labels_changed';
    case CardMoved = 'card.moved';
    case CardReleased = 'card.released';
    case CardReordered = 'card.reordered';
    case CardRestored = 'card.restored';
    case CardWebhooksPaused = 'card.webhooks_paused';
    case CardWebhooksResumed = 'card.webhooks_resumed';
    case ChecklistItemAdded = 'card.checklist_item_added';
    case ChecklistItemEdited = 'card.checklist_item_edited';
    case ChecklistItemRemoved = 'card.checklist_item_removed';
    case CommentAdded = 'card.comment_added';
    case CommentDeleted = 'card.comment_deleted';
    case CommentEdited = 'card.comment_edited';
    case InviteAccepted = 'user.invite_accepted';
    case InviteCancelled = 'user.invite_cancelled';
    case InviteResent = 'user.invite_resent';
    case LabelCreated = 'label.created';
    case LabelDeleted = 'label.deleted';
    case LabelEdited = 'label.edited';
    case LinkAdded = 'card.link_added';
    case LinkEdited = 'card.link_edited';
    case LinkRemoved = 'card.link_removed';
    case ListCreated = 'list.created';
    case ListDeleted = 'list.deleted';
    case ListEdited = 'list.edited';
    case ListsReordered = 'list.reordered';
    case ProjectArchived = 'project.archived';
    case ProjectCreated = 'project.created';
    case ProjectEdited = 'project.edited';
    case ProjectLinkAdded = 'project.link_added';
    case ProjectLinkEdited = 'project.link_edited';
    case ProjectLinkMoved = 'project.link_moved';
    case ProjectLinkRemoved = 'project.link_removed';
    case ProjectRestored = 'project.restored';
    case TokenCreated = 'token.created';
    case TokenEdited = 'token.edited';
    case TokenReplaced = 'token.replaced';
    case TokenRevoked = 'token.revoked';
    case UserDeactivated = 'user.deactivated';
    case UserInvited = 'user.invited';
    case UserPasswordChanged = 'user.password_changed';
    case UserPasswordReset = 'user.password_reset';
    case UserProjectLimitsChanged = 'user.project_limits_changed';
    case UserReactivated = 'user.reactivated';
    case UserRecovered = 'user.recovered';
    case UserRenamed = 'user.renamed';
    case UserRoleChanged = 'user.role_changed';
    case TwoFactorDisabled = 'user.two_factor_disabled';
    case TwoFactorEnabled = 'user.two_factor_enabled';
    case TwoFactorReset = 'user.two_factor_reset';
    case TwoFactorLocked = 'user.two_factor_locked';
    case RecoveryCodesReplaced = 'user.recovery_codes_replaced';
    case RecoveryCodeUsed = 'user.recovery_code_used';
    case WatcherAdded = 'card.watcher_added';
    case WatcherRemoved = 'card.watcher_removed';
    case WebhookCreated = 'webhook.created';
    case WebhookDeleted = 'webhook.deleted';
    case WebhookEdited = 'webhook.edited';
    case WebhookPaused = 'webhook.paused';
    case WebhookResumed = 'webhook.resumed';

    public function getLabel(): string
    {
        return match ($this) {
            self::AdminToolCalled => 'Used an admin tool',
            self::AgentCreated => 'Created agent',
            self::AgentEdited => 'Edited agent',
            self::AppConnected => 'Connected an app',
            self::AppDisconnected => 'Disconnected an app',
            self::AppInstalled => 'Installed Tarmac',
            self::AttachmentAdded => 'Attached a file',
            self::AttachmentDeleted => 'Deleted an attachment',
            self::BlockerAdded => 'Added a blocker',
            self::BlockerRemoved => 'Removed a blocker',
            self::CardArchived => 'Archived card',
            self::CardClaimed => 'Claimed card',
            self::CardCreated => 'Created card',
            self::CardDeleted => 'Moved card to the trash',
            self::CardDeletedForGood => 'Deleted card for good',
            self::CardEdited => 'Edited card',
            self::CardLabelsChanged => 'Changed labels',
            self::CardMoved => 'Moved card',
            self::CardReleased => 'Released card',
            self::CardReordered => 'Changed card order',
            self::CardRestored => 'Restored card',
            self::CardWebhooksPaused => 'Paused webhooks for card',
            self::CardWebhooksResumed => 'Resumed webhooks for card',
            self::ChecklistItemAdded => 'Added a checklist item',
            self::ChecklistItemEdited => 'Changed a checklist item',
            self::ChecklistItemRemoved => 'Removed a checklist item',
            self::CommentAdded => 'Commented',
            self::CommentDeleted => 'Deleted a comment',
            self::CommentEdited => 'Edited a comment',
            self::InviteAccepted => 'Accepted the invite',
            self::InviteCancelled => 'Cancelled an invite',
            self::InviteResent => 'Resent an invite',
            self::LabelCreated => 'Created label',
            self::LabelDeleted => 'Deleted label',
            self::LabelEdited => 'Edited label',
            self::LinkAdded => 'Added a link',
            self::LinkEdited => 'Changed a link',
            self::LinkRemoved => 'Removed a link',
            self::ListCreated => 'Created list',
            self::ListDeleted => 'Deleted list',
            self::ListEdited => 'Edited list',
            self::ListsReordered => 'Changed list order',
            self::ProjectArchived => 'Archived project',
            self::ProjectCreated => 'Created project',
            self::ProjectEdited => 'Edited project',
            self::ProjectLinkAdded => 'Linked project to another app',
            self::ProjectLinkEdited => 'Changed a project link',
            self::ProjectLinkMoved => 'Moved a link to project',
            self::ProjectLinkRemoved => 'Removed a link from project',
            self::ProjectRestored => 'Restored project',
            self::TokenCreated => 'Created token',
            self::TokenEdited => 'Edited token',
            self::TokenReplaced => 'Replaced token',
            self::TokenRevoked => 'Revoked token',
            self::UserDeactivated => 'Deactivated user',
            self::UserInvited => 'Invited user',
            self::UserPasswordChanged => 'Changed password',
            self::UserPasswordReset => 'Reset password by email',
            self::UserProjectLimitsChanged => 'Changed project limits',
            self::UserReactivated => 'Reactivated user',
            self::UserRecovered => 'Recovered account',
            self::UserRenamed => 'Changed name',
            self::UserRoleChanged => 'Changed role',
            self::TwoFactorDisabled => 'Turned off two-factor login',
            self::TwoFactorEnabled => 'Turned on two-factor login',
            self::TwoFactorReset => 'Reset two-factor login',
            self::TwoFactorLocked => 'Too many wrong two-factor codes',
            self::RecoveryCodesReplaced => 'Replaced recovery codes',
            self::RecoveryCodeUsed => 'Used a recovery code',
            self::WatcherAdded => 'Added a watcher',
            self::WatcherRemoved => 'Removed a watcher',
            self::WebhookCreated => 'Created webhook',
            self::WebhookDeleted => 'Deleted webhook',
            self::WebhookEdited => 'Edited webhook',
            self::WebhookPaused => 'Paused webhook',
            self::WebhookResumed => 'Resumed webhook',
        };
    }

    public function kind(): ActivityKind
    {
        return match ($this) {
            self::CardClaimed, self::CardReleased => ActivityKind::Claims,
            self::CommentAdded, self::CommentDeleted, self::CommentEdited => ActivityKind::Comments,
            default => match (Str::before($this->value, '.')) {
                'agent', 'token' => ActivityKind::Agents,
                'card' => ActivityKind::Cards,
                'label' => ActivityKind::Labels,
                'list' => ActivityKind::Lists,
                'project' => ActivityKind::Projects,
                'webhook' => ActivityKind::Webhooks,
                default => ActivityKind::Users,
            },
        };
    }
}
