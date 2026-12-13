<?php

namespace App\Conference;

use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * The conferences whose reports the signed-in user may open, asked of the
 * database (my_organizations, part 43). The database stays the judge: every
 * report checks again who asks. This only decides what the frame shows.
 */
class Conferences
{
    /** @var array<string, array<string, object>> by user id */
    private array $mine = [];

    /** @return array<string, object> organization id => its row */
    public function mine(): array
    {
        $userId = (string) Auth::id();
        if ($userId === '') {
            return [];
        }

        return $this->mine[$userId] ??= collect(DB::connection('staff')->select('select * from my_organizations()'))
            ->keyBy('organization_id')->all();
    }

    public function any(): bool
    {
        return $this->mine() !== [];
    }

    public function forget(): void
    {
        $this->mine = [];
    }

    /** The conference, its day, time zone, currency and churches (conference_frame). */
    public function frame(string $organizationId): array
    {
        return json_decode((string) DB::connection('staff')->scalar('select conference_frame(?)', [$organizationId]), true);
    }
}
