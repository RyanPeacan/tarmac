<?php

declare(strict_types=1);

namespace App\Filament\Concerns;

use Filament\Navigation\NavigationItem;

/**
 * Sets a screen apart in the navigation. Its policy decides who can open it.
 */
trait IsForAdmins
{
    /**
     * @return array<NavigationItem>
     */
    public static function getNavigationItems(): array
    {
        return array_map(
            fn (NavigationItem $item): NavigationItem => $item->extraAttributes(['class' => 'is-admin-item']),
            parent::getNavigationItems(),
        );
    }
}
