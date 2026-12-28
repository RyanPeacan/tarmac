<?php

declare(strict_types=1);

namespace App\Enums;

enum SyncSkipReason: string
{
    case Archived = 'archived';
    case Duplicate = 'duplicate';
    case Ignored = 'ignored';
    case InvalidRepo = 'invalid_repo';
}
