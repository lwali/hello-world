<?php

namespace App\Support;

use App\Auth\Permissions;
use App\Conference\Conferences;
use App\Models\User;

class Menu
{
    public function __construct(private Permissions $permissions, private Conferences $conferences) {}

    /** @return list<array{label: string, route?: ?string, phase?: int}> the entries this user may see */
    public function for(User $user, bool $hasChurch): array
    {
        return array_values(array_filter(config('menu'), function (array $item) use ($user, $hasChurch) {
            if ($item['platform'] ?? false) {
                return $user->is_platform_admin;
            }

            if ($item['conference'] ?? false) {
                return $this->conferences->any();
            }

            if (isset($item['permission'])) {
                // "a|b": either permission shows the entry
                return $hasChurch && array_filter(explode('|', $item['permission']), fn ($code) => $this->permissions->has($code)) !== [];
            }

            return true;
        }));
    }
}
