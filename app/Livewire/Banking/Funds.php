<?php

namespace App\Livewire\Banking;

use App\Livewire\Concerns\StaffScreen;
use Illuminate\Support\Str;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * What each fund (a department's money, the church budget, money held for the
 * conference) holds now, and the statement of one fund: every movement in a
 * period with the balance before and after it. The figures are the ledger's
 * (v_fund_balances, v_fund_statement); nothing is stored.
 */
#[Layout('layouts.app')]
#[Title('Fund balances')]
class Funds extends Component
{
    use StaffScreen;

    public const PERMISSION = 'ledger.view';

    #[Url]
    public string $fund = '';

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

    /** Real dates in order; a fund of this church or none. */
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
        if ($this->fund !== '' && (! Str::isUuid($this->fund) || ! $this->db()->table('funds')->where('id', $this->fund)->exists())) {
            $this->fund = '';
        }
    }

    public function render()
    {
        $db = $this->db();
        $has = $this->fund !== '';
        $lines = $has ? $db->table('v_fund_statement')->where('fund_id', $this->fund)
            ->whereBetween('entry_date', [$this->from, $this->to])
            ->orderBy('entry_date')->orderBy('posted_at')->orderBy('entry_number')->get() : collect();

        return view('livewire.banking.funds', [
            'funds' => $db->table('v_fund_balances as b')->join('funds as f', 'f.id', '=', 'b.fund_id')
                ->leftJoin('groups as g', 'g.id', '=', 'f.owner_group_id')
                ->orderByRaw("case f.fund_class when 'conference' then 1 else 0 end, f.is_active desc, f.name")
                ->get(['f.id', 'f.code', 'f.name', 'f.name_local', 'f.fund_class', 'f.is_active', 'g.name as department', 'b.balance']),
            'detail' => $has ? $db->table('funds')->where('id', $this->fund)->first(['name', 'name_local', 'fund_class']) : null,
            'lines' => $lines,
            // what the fund held before the period: its balance before the first movement shown, or, with
            // nothing in the period, after the last movement before it
            'opening' => ! $has ? 0 : ($lines->isNotEmpty() ? $lines->first()->balance_before
                : (float) ($db->table('v_fund_statement')->where('fund_id', $this->fund)->where('entry_date', '<', $this->from)
                    ->orderByDesc('entry_date')->orderByDesc('posted_at')->orderByDesc('entry_number')->value('balance_after') ?? 0)),
            'currency' => $this->currency(),
        ]);
    }
}
