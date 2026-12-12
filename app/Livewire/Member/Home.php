<?php

namespace App\Livewire\Member;

use App\Livewire\Concerns\MemberScreen;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;

/**
 * The member's first screen: what they gave this year, what still waits for a
 * teller, their latest receipts and their open pledges. All of it is their own
 * (the v_my_* views and my_statement of the database).
 */
#[Layout('layouts.member')]
#[Title('Home')]
class Home extends Component
{
    use MemberScreen;

    public function render()
    {
        $db = $this->db();
        $year = substr((string) $this->frame->today, 0, 4);
        $statement = json_decode((string) $db->scalar('select my_statement(?, ?, true)', ["{$year}-01-01", "{$year}-12-31"]), true);

        return view('livewire.member.home', [
            'year' => $year,
            'statement' => $statement,
            'receipts' => $db->table('v_my_receipts')->orderByDesc('receipt_date')->orderByDesc('issued_at')->limit(3)->get(),
            'pledges' => $db->table('v_my_pledges')->where('status', 'active')->orderBy('pledge_date')->get(),
        ]);
    }
}
