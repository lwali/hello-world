<?php

namespace App\Livewire\Collections;

use App\Livewire\Concerns\StaffScreen;
use App\Support\Labels;
use Illuminate\Support\Str;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

/** The receipts of the church: find one, see a day's or a Sabbath's receipts and their total. */
#[Layout('layouts.app')]
#[Title('Receipts')]
class Receipts extends Component
{
    use StaffScreen, WithPagination;

    public const PERMISSION = 'receipts.view';

    #[Url]
    public string $from = '';

    #[Url]
    public string $to = '';

    /** A Sabbath's report instead of a range of days. */
    #[Url]
    public string $sabbath = '';

    #[Url]
    public string $status = '';

    #[Url]
    public string $teller = '';

    #[Url]
    public string $method = '';

    #[Url(as: 'q')]
    public string $query = '';

    public function mount(): void
    {
        if ($this->from === '' && $this->to === '' && $this->sabbath === '' && $this->status === '' && $this->query === '') {
            $this->from = $this->to = $this->today();
        }
    }

    public function updated(): void
    {
        $this->resetPage();
    }

    /** Receipts waiting for a second person to decide their void, whatever the date. */
    public function waiting(): void
    {
        $this->reset('from', 'to', 'sabbath', 'teller', 'method', 'query');
        $this->status = 'void_requested';
        $this->resetPage();
    }

    private function isDate(string $value): bool
    {
        return (bool) preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) && strtotime($value) !== false;
    }

    public function render()
    {
        $db = $this->db();
        $q = trim($this->query);

        $base = $db->table('receipts as r')
            ->leftJoin('people as p', 'p.id', '=', 'r.person_id')
            ->leftJoin('users as u', 'u.id', '=', 'r.issued_by')
            ->join('money_accounts as m', 'm.id', '=', 'r.money_account_id')
            ->where('r.status', '<>', 'draft')
            ->when($this->isDate($this->sabbath), fn ($x) => $x->where('r.report_date', $this->sabbath))
            ->when(! $this->isDate($this->sabbath) && $this->isDate($this->from), fn ($x) => $x->where('r.receipt_date', '>=', $this->from))
            ->when(! $this->isDate($this->sabbath) && $this->isDate($this->to), fn ($x) => $x->where('r.receipt_date', '<=', $this->to))
            ->when(isset(Labels::RECEIPT_STATUS[$this->status]), fn ($x) => $x->where('r.status', $this->status))
            ->when(isset(Labels::PAYMENT_METHOD[$this->method]), fn ($x) => $x->where('r.payment_method', $this->method))
            ->when($this->teller !== '' && Str::isUuid($this->teller), fn ($x) => $x->where('r.issued_by', $this->teller))
            ->when($q !== '', fn ($x) => $x->where(fn ($w) => $w
                ->where('r.receipt_number', 'ilike', "%{$q}%")
                ->orWhere('r.payment_reference', 'ilike', "%{$q}%")
                ->orWhere('r.payer_name', 'ilike', "%{$q}%")
                ->orWhere('p.member_number', 'ilike', "%{$q}%")
                ->orWhereRaw("concat_ws(' ', p.first_name, p.middle_name, p.last_name) ilike ?", ["%{$q}%"])
                ->orWhereRaw("concat_ws(' ', p.first_name, p.last_name) ilike ?", ["%{$q}%"])));

        $totals = (clone $base)->selectRaw("count(*) as receipts,
            coalesce(sum(r.total_amount) filter (where r.status <> 'voided'), 0) as total,
            coalesce(sum(r.total_amount) filter (where r.status <> 'voided' and r.payment_method = 'cash'), 0) as cash,
            count(*) filter (where r.status = 'voided') as voided,
            count(*) filter (where r.status = 'void_requested') as waiting")->first();

        return view('livewire.collections.receipts', [
            'receipts' => $base->selectRaw("r.id, r.receipt_number, r.receipt_date, r.report_date, r.status, r.payment_method, r.payment_reference,
                    r.total_amount, r.payer_type, r.payer_name, p.first_name, p.middle_name, p.last_name, p.member_number,
                    u.full_name as teller_name, m.name as account_name,
                    (select string_agg(coalesce(gc.name_local, gc.name) || ' ' || to_char(rl.amount, 'FM999,999,999,990.00'), ', ' order by rl.line_no)
                       from receipt_lines rl join giving_categories gc on gc.id = rl.category_id where rl.receipt_id = r.id) as lines")
                ->orderByDesc('r.receipt_date')->orderByDesc('r.issued_at')->paginate(50),
            'totals' => $totals,
            'tellers' => $db->table('receipts as r')->join('users as u', 'u.id', '=', 'r.issued_by')
                ->distinct()->orderBy('u.full_name')->pluck('u.full_name', 'u.id')->all(),
            'waitingEverywhere' => (int) $db->table('receipts')->where('status', 'void_requested')->count(),
            'currency' => $this->currency(),
            'canIssue' => $this->allowed('receipts.create'),
        ]);
    }
}
