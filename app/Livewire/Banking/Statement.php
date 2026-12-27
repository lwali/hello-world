<?php

namespace App\Livewire\Banking;

use App\Livewire\Concerns\StaffScreen;
use Illuminate\Support\Str;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * The statement of one drawer, safe, bank or mobile money account: every
 * movement in a period with the balance after it. The database decides which
 * accounts the user may read (may_see_money_account): the treasury office
 * reads them all, and a teller reads the drawer in their own name.
 */
#[Layout('layouts.app')]
#[Title('Account statements')]
class Statement extends Component
{
    use StaffScreen;

    public const PERMISSION = 'ledger.view|transfers.create|transfers.approve|receipts.create';

    #[Url]
    public string $account = '';

    #[Url]
    public string $from = '';

    #[Url]
    public string $to = '';

    public function mount(): void
    {
        $this->settle();
    }

    public function updated(): void
    {
        $this->settle();
    }

    /** The accounts the database lets this user read. */
    private function accounts(): array
    {
        return collect($this->db()->select(
            "select m.id, m.name from money_accounts m where may_see_money_account(m.id)
              order by m.is_active desc, case m.kind when 'safe' then 0 when 'bank' then 1 when 'mobile_money' then 2 else 3 end, m.name"
        ))->pluck('name', 'id')->all();
    }

    /** Real dates in order, and an account from the list. */
    private function settle(): void
    {
        $today = $this->today();
        $date = fn (string $value) => preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) && strtotime($value) !== false;

        if (! $date($this->to)) {
            $this->to = $today;
        }
        if (! $date($this->from) || $this->from > $this->to) {
            $this->from = substr($this->to, 0, 8).'01';
        }
        if (! Str::isUuid($this->account) || ! isset($this->accounts()[$this->account])) {
            $this->account = (string) (array_key_first($this->accounts()) ?? '');
        }
    }

    public function render()
    {
        $db = $this->db();
        $accounts = $this->accounts();
        $has = $this->account !== '';

        return view('livewire.banking.statement', [
            'accounts' => $accounts,
            'detail' => $has ? $db->table('money_accounts')->where('id', $this->account)->first(['name', 'kind', 'institution_name', 'account_number']) : null,
            'opening' => $has ? $db->scalar('select money_account_balance_on(?, ?::date - 1)', [$this->account, $this->from]) : 0,
            'closing' => $has ? $db->scalar('select money_account_balance_on(?, ?::date)', [$this->account, $this->to]) : 0,
            'lines' => $has ? $db->select('select * from money_account_statement(?, ?, ?)', [$this->account, $this->from, $this->to]) : [],
            'currency' => $this->currency(),
            'churchName' => (string) $db->table('churches')->where('id', $this->churchId())->value('name'),
        ]);
    }
}
