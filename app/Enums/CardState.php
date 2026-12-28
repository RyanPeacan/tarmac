<?php

declare(strict_types=1);

namespace App\Enums;

enum CardState: string
{
    case OnBoard = 'on_board';
    case Archived = 'archived';
    case Deleted = 'deleted';
    case ProjectArchived = 'project_archived';
}
