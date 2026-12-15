<?php

namespace App\Livewire;

use App\Livewire\Concerns\StaffScreen;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;

/**
 * What a church needs before its first real day on the system, and how far
 * it is: its people, its staff and their passwords, its drawers and safe, the
 * fiscal year, and the opening balances. The answers are the database's
 * (go_live_status, part 31); each line leads to the screen where it is done.
 */
#[Layout('layouts.app')]
#[Title('Ready to start')]
class GoLive extends Component
{
    use StaffScreen;

    public const PERMISSION = 'settings.manage|users.manage|opening_balances.enter|opening_balances.sign_off';

    public function render()
    {
        $status = json_decode((string) $this->db()->scalar('select go_live_status()'), true);
        $opening = $status['opening_balances'];
        $opening['nil'] = (bool) $this->db()->table('v_opening_balances')->where('church_id', $this->churchId())->value('nil_balances');

        return view('livewire.go-live', [
            'status' => $status,
            'opening' => $opening,
            'ready' => $status['fiscal_year'] !== null && $status['drawers_with_teller'] > 0 && $status['safes'] > 0
                && $status['staff_without_password'] === [] && $status['people'] > 0
                && $opening['status'] === 'signed_off' && $status['platform_subscription'],
            'can' => [
                'people' => $this->allowed('members.manage'),
                'users' => $this->allowed('users.manage'),
                'accounts' => $this->allowed('settings.manage'),
                'opening' => $this->allowed('opening_balances.enter|opening_balances.sign_off'),
                'months' => $this->allowed('ledger.close_period'),
            ],
            'currency' => $this->currency(),
            'tz' => $this->timezone(),
        ]);
    }
}
