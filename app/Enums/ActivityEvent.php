<?php

declare(strict_types=1);

namespace App\Enums;

enum ActivityEvent: string
{
    case AppInstalled = 'app.installed';
    case InviteAccepted = 'user.invite_accepted';
    case InviteCancelled = 'user.invite_cancelled';
    case InviteResent = 'user.invite_resent';
    case UserDeactivated = 'user.deactivated';
    case UserInvited = 'user.invited';
    case UserPasswordChanged = 'user.password_changed';
    case UserPasswordReset = 'user.password_reset';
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
