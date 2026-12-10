<?php

namespace App\Livewire\Collections;

use App\Livewire\Concerns\StaffScreen;
use Illuminate\Support\Str;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * The end of a teller's day: check the closing position, count the drawer,
 * hand the cash to the safe and close the day. Closing sends the held messages
 * to givers and to the parents of children who gave (close_teller_day).
 * A supervisor can do the same for another teller.
 */
#[Layout('layouts.app')]
#[Title('Teller day close')]
class TellerDay extends Component
{
    use StaffScreen;

    public const PERMISSION = 'receipts.create|tellers.supervise';

    #[Url]
    public string $date = '';

    /** Whose day: empty for one's own. */
    #[Url]
    public string $teller = '';

    public string $counted = '';

    public string $differenceNote = '';

    public string $notes = '';

    public string $handFrom = '';

    public string $handTo = '';

    public string $handAmount = '';

    public ?string $printUrl = null;

    public function mount(): void
    {
        $this->settle();
    }

    public function updated(string $name): void
    {
        if (in_array($name, ['date', 'teller'], true)) {
            $this->settle();
            $this->reset('counted', 'differenceNote', 'notes', 'handAmount', 'printUrl');
            $this->resetErrorBag();
            $this->notice = null;
        }
    }

    /** Only a supervisor looks at another teller's day; a date is a real date, never in the future. */
    private function settle(): void
    {
        $today = $this->today();

        if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $this->date) || strtotime($this->date) === false || $this->date > $today) {
            $this->date = $today;
        }

        if ($this->teller !== '' && (! Str::isUuid($this->teller) || $this->teller === $this->userId() || ! $this->allowed('tellers.supervise'))) {
            $this->teller = '';
        }
    }

    private function tellerId(): string
    {
        return $this->teller ?: $this->userId();
    }

    private function own(): bool
    {
        return $this->tellerId() === $this->userId();
    }

    /** The teller's cash drawers and what the ledger says each holds. */
    private function drawers(): array
    {
        return $this->db()->select(
            "select m.id, m.name, money_account_balance(m.id) as balance from money_accounts m
              where m.kind = 'cash_drawer' and m.custodian_user_id = ? order by m.name",
            [$this->tellerId()]
        );
    }

    /** The teller asks to hand cash from their own drawer to the safe; someone else approves it. */
    public function handOver(): void
    {
        $drawers = $this->drawers();
        $this->handFrom = $this->handFrom ?: (string) ($drawers[0]->id ?? '');

        $this->validate([
            'handTo' => 'required|uuid', 'handFrom' => 'required|uuid',
            'handAmount' => ['nullable', 'regex:/^\d[\d,]*(\.\d{1,2})?$/'],
        ], ['handAmount.regex' => 'Write the amount as a number.', 'handTo.required' => 'Choose the safe the cash goes to.'],
            ['handFrom' => 'drawer', 'handAmount' => 'amount']);

        $amount = trim($this->handAmount) === '' ? null : (float) str_replace(',', '', $this->handAmount);

        if ($this->step('request_cash_handover', [$this->handTo, $amount, $this->handFrom],
            'The hand-over was asked for. The Treasurer or the Assistant Treasurer approves it when they have the cash.') !== null) {
            $this->reset('handAmount');
        }
    }

    public function withdrawHandover(string $transferId): void
    {
        $this->attempt(fn () => $this->db()->table('money_transfers')->where('id', $transferId)
            ->where('status', 'pending_approval')->update(['status' => 'cancelled']), 'The hand-over request was withdrawn.');
    }

    public function close(): void
    {
        $this->validate([
            'counted' => ['nullable', 'regex:/^\d[\d,]*(\.\d{1,2})?$/'],
            'differenceNote' => 'nullable|string|max:300', 'notes' => 'nullable|string|max:300',
        ], ['counted.regex' => 'Write the cash counted as a number, such as 125000.'], ['counted' => 'cash counted']);

        // the day's hand-over out of this teller's drawer, if one was asked for
        $handover = $this->db()->table('money_transfers')->where('kind', 'teller_close')
            ->whereIn('from_money_account_id', array_column($this->drawers(), 'id'))
            ->where('transfer_date', $this->date)->whereIn('status', ['pending_approval', 'posted'])
            ->orderByDesc('created_at')->value('id');

        $released = $this->step('close_teller_day', $this->clean([
            'p_business_date' => $this->date,
            'p_teller_user_id' => $this->tellerId(),
            'p_money_transfer_id' => $handover,
            'p_notes' => $this->notes,
            'p_counted_cash' => trim($this->counted) === '' ? null : (float) str_replace(',', '', $this->counted),
            'p_difference_note' => $this->differenceNote,
        ]));

        if ($released !== null) {
            $released = (int) $released;
            $this->notice = 'The day is closed. '.($released === 0 ? 'No messages were waiting.'
                : $released.' '.($released === 1 ? 'message was' : 'messages were').' handed to the sender.');
            $this->reset('counted', 'differenceNote', 'notes');
        }
    }

    /** The day's paper receipts, in envelope order (create_receipt_print_run). */
    public function printDay(string $closureId): void
    {
        $run = $this->step('create_receipt_print_run', ['p_closure_id' => $closureId]);
        $this->printUrl = $run === null ? null : route('receipts.print', $run);
    }

    public function render()
    {
        $db = $this->db();
        $teller = $this->tellerId();
        $drawers = $this->drawers();
        $supervises = $this->allowed('tellers.supervise');

        return view('livewire.collections.teller-day', [
            'position' => $db->selectOne('select * from teller_closing_position(?, ?)', [$this->date, $teller]),
            'tellerName' => $db->table('users')->where('id', $teller)->value('full_name'),
            'own' => $this->own(),
            'drawers' => $drawers,
            'expected' => array_sum(array_map(fn ($d) => (float) $d->balance, $drawers)),
            'byMethod' => $db->table('v_teller_day_totals')->where('teller_user_id', $teller)->where('business_date', $this->date)
                ->orderBy('money_account_name')->orderBy('payment_method')->get(),
            'handovers' => $drawers ? $db->table('money_transfers as t')->join('money_accounts as m', 'm.id', '=', 't.to_money_account_id')
                ->leftJoin('users as a', 'a.id', '=', 't.approved_by')
                ->where('t.kind', 'teller_close')->whereIn('t.from_money_account_id', array_column($drawers, 'id'))
                ->where(fn ($w) => $w->where('t.transfer_date', $this->date)->orWhere('t.status', 'pending_approval'))
                ->orderBy('t.created_at')
                ->get(['t.id', 't.amount', 't.status', 't.transfer_date', 't.transfer_number', 't.requested_by', 'm.name as to_name', 'a.full_name as approved_by_name'])
                : collect(),
            'safes' => $db->table('money_accounts')->where('kind', 'safe')->where('is_active', true)->orderBy('name')->pluck('name', 'id')->all(),
            'held' => (int) $db->table('notification_outbox as o')->join('receipts as r', 'r.id', '=', 'o.receipt_id')
                ->where('o.status', 'held')->where('r.issued_by', $teller)->where('r.receipt_date', '<=', $this->date)->count(),
            'openDays' => collect($db->select('select * from open_teller_days(next_sabbath(church_today()))'))
                ->where('teller_user_id', $teller)->values(),
            'closures' => $db->table('teller_day_closures as c')->leftJoin('users as u', 'u.id', '=', 'c.closed_by')
                ->where('c.teller_user_id', $teller)->orderByDesc('c.business_date')->limit(10)
                ->get(['c.*', 'u.full_name as closed_by_name']),
            'tellers' => $supervises ? $db->table('users as u')
                ->whereRaw("u.id in (select issued_by from receipts where issued_by is not null
                                     union select custodian_user_id from money_accounts where kind = 'cash_drawer' and custodian_user_id is not null)")
                ->where('u.id', '<>', $this->userId())->orderBy('u.full_name')->pluck('u.full_name', 'u.id')->all() : [],
            'supervises' => $supervises,
            'canPrint' => $this->allowed('receipts.print'),
            'today' => $this->today(),
            'currency' => $this->currency(),
            'tz' => $this->timezone(),
        ]);
    }
}
