<?php

declare(strict_types=1);

namespace App\Models;

use App\Access\ProjectAccess;
use App\Enums\Color;
use Database\Factories\AgentFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * @property Color $color
 */
#[Fillable(['name', 'color', 'description'])]
class Agent extends Model
{
    /** @use HasFactory<AgentFactory> */
    use HasFactory;

    private ?ProjectAccess $access = null;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'color' => Color::class,
        ];
    }

    /**
     * An agent has no access of its own. It borrows that of the token it acts through,
     * and sees nothing until this is called. Reading the agent again drops the access.
     */
    public function actingWith(ProjectAccess $access): static
    {
        $this->access = $access;

        return $this;
    }

    public function projectAccess(): ProjectAccess
    {
        return $this->access ?? ProjectAccess::only([]);
    }
}
