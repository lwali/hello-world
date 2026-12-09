<?php

namespace App\Support;

use App\Auth\Permissions;
use App\Models\User;

class Menu
{
    public function __construct(private Permissions $permissions) {}

    /** @return list<array{label: string, route?: ?string, phase?: int}> the entries this user may see */
    public function for(User $user, bool $hasChurch): array
    {
        return array_values(array_filter(config('menu'), function (array $item) use ($user, $hasChurch) {
            if ($item['platform'] ?? false) {
                return $user->is_platform_admin;
            }

            if (isset($item['permission'])) {
                return $hasChurch && $this->permissions->has($item['permission']);
            }

            return true;
        }));
    }
}
