<?php

namespace App\Livewire\MemberApp;

use App\Livewire\Concerns\StaffScreen;
use App\Support\Language;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * The queue of gifts members entered in the member app (part 9). A teller
 * checks that the money arrived and verifies it: the database issues the real
 * receipt in the teller's name. When the money received differs, the teller
 * corrects the lines and says why; when it cannot be found, the teller turns it
 * down with a reason. The member sees the outcome in the app. The database
 * decides every step (verify_member_collection, reject_member_collection).
 */
#[Layout('layouts.app')]
#[Title('Gifts sent by members')]
class Gifts extends Component
{
    use StaffScreen;

    public const PERMISSION = 'receipts.create';

    /** 'pending' or 'done' */
    #[Url]
    public string $show = 'pending';

    /** The gift being verified. */
    public ?string $openId = null;

    public string $accountId = '';

    public string $receiptDate = '';

    public bool $correct = false;

    /** @var list<array{category: string, amount: string, pledge: ?string}> what was actually received */
    public array $lines = [];

    public string $reason = '';

    /** The gift being turned down. */
    public ?string $rejectId = null;

    public string $rejectReason = '';

    public function verify(string $collectionId): void
    {
        $gift = $this->db()->table('v_member_collections')->where('collection_id', $collectionId)->where('status', 'pending')->first();

        if ($gift === null) {
            return;
        }

        $this->reset('rejectId', 'rejectReason', 'correct', 'reason');
        $this->resetErrorBag();
        $this->openId = $collectionId;
        $this->receiptDate = $this->today();
        $this->lines = $this->db()->table('member_collection_lines')->where('collection_id', $collectionId)->orderBy('line_no')->get()
            ->map(fn ($line) => ['category' => $line->category_id, 'amount' => (string) (float) $line->amount, 'pledge' => $line->pledge_id])->all();

        // the account whose loaded statement already shows it, else the first that takes this kind of payment
        $accounts = array_column($this->accounts($gift->payment_method), 'id');
        $this->accountId = in_array($gift->statement_money_account_id, $accounts, true) ? $gift->statement_money_account_id : ($accounts[0] ?? '');
    }

    public function addLine(): void
    {
        $this->lines[] = ['category' => '', 'amount' => '', 'pledge' => null];
    }

    public function removeLine(int $index): void
    {
        unset($this->lines[$index]);
        $this->lines = array_values($this->lines);
    }

    public function confirm(): void
    {
        $this->validate([
            'accountId' => 'required|uuid',
            'receiptDate' => 'required|date_format:Y-m-d',
            'reason' => $this->correct ? 'required|string|max:300' : 'nullable',
            'lines.*.category' => $this->correct ? 'required|uuid' : 'nullable',
            'lines.*.amount' => $this->correct ? ['required', 'regex:/^\s*\d[\d,]*(\.\d{1,2})?\s*$/'] : 'nullable',
        ], [], ['accountId' => 'money account', 'receiptDate' => 'date', 'reason' => 'reason', 'lines.*.category' => 'giving', 'lines.*.amount' => 'amount']);

        $arguments = ['p_collection_id' => $this->openId, 'p_money_account_id' => $this->accountId, 'p_receipt_date' => $this->receiptDate];

        if ($this->correct) {
            $arguments['p_lines'] = json_encode(array_map(fn ($line) => array_filter([
                'category_id' => $line['category'], 'amount' => (float) str_replace([',', ' '], '', $line['amount']), 'pledge_id' => $line['pledge'] ?? null,
            ], fn ($value) => $value !== null), $this->lines));
            $arguments['p_correction_reason'] = trim($this->reason);
        }

        $number = $this->step('verify_member_collection', $arguments);

        if ($number !== null) {
            $this->notice = __('Receipt :number was issued. The member is told in the app.', ['number' => $number]);
            $this->reset('openId', 'lines', 'correct', 'reason');
        }
    }

    public function turnDown(string $collectionId): void
    {
        $this->reset('openId', 'rejectReason');
        $this->resetErrorBag();
        $this->rejectId = $collectionId;
    }

    public function reject(): void
    {
        $this->validate(['rejectReason' => 'required|string|max:300'], [], ['rejectReason' => 'reason']);

        if ($this->step('reject_member_collection', [$this->rejectId, trim($this->rejectReason)], __('It was turned down. The member sees your reason in the app.')) !== null) {
            $this->reset('rejectId', 'rejectReason');
        }
    }

    public function close(): void
    {
        $this->reset('openId', 'rejectId', 'rejectReason', 'lines', 'correct', 'reason');
        $this->resetErrorBag();
    }

    /** The money accounts this user may record a receipt of this kind into: the database's own answer. */
    private function accounts(string $method): array
    {
        return $this->db()->select(
            "select m.id, m.name, m.kind from money_accounts m
              where m.is_active and may_receive_into(m.id, ?::payment_method_type) is null
              order by (m.kind::text = ?) desc, array_position(array['mobile_money','bank','cash_drawer','safe','petty_cash'], m.kind::text), m.name",
            [$method, $method === 'mobile_money' ? 'mobile_money' : 'bank']
        );
    }

    public function render()
    {
        $db = $this->db();
        $open = $this->openId ? $db->table('v_member_collections')->where('collection_id', $this->openId)->first() : null;

        return view('livewire.member-app.gifts', [
            // members send gifts at any time; whoever checks them records a receipt, so not while their own Sabbath close is open (part 61)
            'blocked' => ($why = $db->scalar('select teller_block_reason()')) === null ? null : Language::refusal($why),
            'gifts' => $db->table('v_member_collections')
                ->when($this->show === 'pending', fn ($q) => $q->where('status', 'pending')->orderBy('submitted_at'),
                    fn ($q) => $q->where('status', '<>', 'pending')->orderByDesc('reviewed_at')->limit(100))
                ->get(),
            'waiting' => $db->table('member_collections')->where('status', 'pending')->count(),
            'open' => $open,
            'accounts' => $open ? $this->accounts($open->payment_method) : [],
            'accountNames' => $db->table('money_accounts')->pluck('name', 'id'),
            'categories' => $db->table('giving_categories')->where('is_active', true)->orderBy('sort_order')->orderBy('name')->get(['id', 'name', 'name_local']),
            'currency' => $this->currency(),
            'timezone' => $this->timezone(),
        ]);
    }
}
