<?php

declare(strict_types=1);

namespace App\Enums;

enum ActivityEvent: string
{
    case AppInstalled = 'app.installed';
    case CardArchived = 'card.archived';
    case CardCreated = 'card.created';
    case CardDeleted = 'card.deleted';
    case CardDeletedForGood = 'card.deleted_for_good';
    case CardEdited = 'card.edited';
    case CardMoved = 'card.moved';
    case CardReordered = 'card.reordered';
    case CardRestored = 'card.restored';
    case InviteAccepted = 'user.invite_accepted';
    case InviteCancelled = 'user.invite_cancelled';
    case InviteResent = 'user.invite_resent';
    case ListCreated = 'list.created';
    case ListDeleted = 'list.deleted';
    case ListEdited = 'list.edited';
    case ListsReordered = 'list.reordered';
    case ProjectArchived = 'project.archived';
    case ProjectCreated = 'project.created';
    case ProjectEdited = 'project.edited';
    case ProjectRestored = 'project.restored';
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
    case RecoveryCodesReplaced = 'user.recovery_codes_replaced';
    case RecoveryCodeUsed = 'user.recovery_code_used';
}
