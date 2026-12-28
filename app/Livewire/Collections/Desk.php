<?php

namespace App\Livewire\Collections;

use App\Livewire\Concerns\PicksPeople;
use App\Livewire\Concerns\PrintsReceipts;
use App\Livewire\Concerns\StaffScreen;
use App\Support\Labels;
use App\Support\Language;
use App\Support\Phone;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;

/**
 * The teller's desk: find the giver (or add one who is not on record), enter
 * what they gave, and issue the receipt. The receipt is written as a draft and
 * issued by the database's post_receipt in the same step, so nothing half-done
 * is ever left behind; the database numbers it, splits it by fund and posts it.
 */
#[Layout('layouts.app')]
#[Title('Issue a receipt')]
class Desk extends Component
{
    use PicksPeople, PrintsReceipts, StaffScreen;

    public const PERMISSION = 'receipts.create';

    /** person, anonymous (loose offering, no name) or external (a name that is not a person on record) */
    public string $payerType = 'person';

    public string $payerName = '';

    // a giver who is not on record yet (part 25)
    public bool $adding = false;

    public string $g_first = '';

    public string $g_last = '';

    public string $g_phone = '';

    public string $g_gender = '';

    /** Empty: the batch of the reporting Sabbath, chosen by the database (part 49), and none for a gift that is not cash (part 54). Otherwise one opened by hand. */
    public string $batchId = '';

    public string $method = 'cash';

    public string $accountId = '';

    public string $reference = '';

    public string $referenceDate = '';

    public string $receiptDate = '';

    /** @var list<array{category: string, amount: string, pledge: string}> */
    public array $lines = [];

    /** Systematic giving: one amount, half to tithe and half to the combined offering. */
    public string $systematic = '';

    // the Treasurer may report a receipt on another open Sabbath, with a reason
    public string $reportDate = '';

    public string $reportReason = '';

    public string $notes = '';

    /** The receipt just issued: id, number, total, giver, messages held. */
    public ?array $last = null;

    /**
     * The member's chat message (a photo of a slip, a forwarded SMS) this receipt is
     * recorded from (part 10). When the receipt is issued the database tells the
     * member in the chat.
     */
    #[Locked]
    public ?string $fromMessage = null;

    public function mount(): void
    {
        $this->receiptDate = $this->today();
        $this->lines = [$this->blankLine()];

        // "Issue the corrected receipt" on a voided receipt starts from what it said
        if ($from = request()->query('from')) {
            $this->startFrom((string) $from);
        }

        // "Record a receipt" on a message in the members' chat starts with that member
        $message = (string) request()->query('message');
        if (Str::isUuid($message) && $this->allowed('members.chat')) {
            $sent = $this->db()->table('member_messages as m')->join('member_conversations as c', 'c.id', '=', 'm.conversation_id')
                ->where('m.id', $message)->where('m.sender_kind', 'member')->first(['m.id', 'c.person_id']);
            if ($sent) {
                $this->fromMessage = $sent->id;
                $this->pick($sent->person_id);
                $this->method = 'mobile_money';
            }
        }

        $this->chooseAccount();
    }

    private function blankLine(): array
    {
        return ['category' => '', 'amount' => '', 'pledge' => ''];
    }

    private function startFrom(string $receiptId): void
    {
        if (! Str::isUuid($receiptId)) {
            return;
        }

        $old = $this->db()->table('receipts')->where('id', $receiptId)->first();

        if ($old === null) {
            return;
        }

        $this->payerType = in_array($old->payer_type, ['person', 'anonymous', 'external'], true) ? $old->payer_type : 'external';
        $this->payerName = (string) $old->payer_name;
        if ($old->person_id) {
            $this->pick($old->person_id);
        }
        // a cheque, card or other receipt from before is corrected as one through the bank
        $this->method = isset(Labels::RECEIPT_METHOD[$old->payment_method]) ? $old->payment_method : 'bank_transfer';
        $this->accountId = $old->money_account_id;
        $this->reference = (string) $old->payment_reference;
        $this->referenceDate = (string) $old->payment_reference_date;
        $this->lines = $this->db()->table('receipt_lines')->where('receipt_id', $old->id)->orderBy('line_no')->get()
            ->map(fn ($line) => ['category' => $line->category_id, 'amount' => (string) (float) $line->amount, 'pledge' => (string) $line->pledge_id])
            ->all() ?: [$this->blankLine()];
    }

    /**
     * The money accounts this user may record a receipt of this kind into: the database's own answer.
     * Mobile money is offered the mobile money accounts only, and a bank payment the bank accounts only (part 56).
     */
    private function accounts(): array
    {
        return $this->db()->select(
            "select m.id, m.name, m.kind from money_accounts m
              where m.is_active and may_receive_into(m.id, ?::payment_method_type) is null
              order by (m.kind::text = ?) desc, (m.custodian_user_id is not distinct from current_app_user_id()) desc,
                       array_position(array['cash_drawer','safe','petty_cash','mobile_money','bank'], m.kind::text), m.name",
            [$this->method, ['cash' => '', 'mobile_money' => 'mobile_money'][$this->method] ?? 'bank']
        );
    }

    /** Keep the chosen account when it is still allowed; otherwise take the first that is. */
    private function chooseAccount(): void
    {
        $batch = $this->batch();

        if ($batch && $this->method === 'cash') {
            $this->accountId = $batch->money_account_id;       // a cash receipt in a batch goes into the batch's drawer

            return;
        }

        $ids = array_column($this->accounts(), 'id');

        if (! in_array($this->accountId, $ids, true)) {
            $this->accountId = $ids[0] ?? '';
        }
    }

    private function batch(): ?object
    {
        return $this->batchId === '' ? null
            : $this->db()->table('collection_batches')->where('id', $this->batchId)->where('status', 'open')->first();
    }

    /** Another way of paying goes to its own account, not to the one left from the giver before. */
    public function updatedMethod(): void
    {
        $this->accountId = '';
        $this->chooseAccount();
    }

    public function updatedBatchId(): void
    {
        $this->chooseAccount();
    }

    /** Say at once when the day chosen is closed, before anything else is typed. */
    public function updatedReceiptDate(): void
    {
        $this->resetErrorBag('receiptDate');
        $this->dateIsOpen();
    }

    /**
     * A receipt is not dated on or before a closed Sabbath, nor on an earlier day this
     * teller has already closed (part 57). The database refuses it too; this says why
     * beside the date. Returns false, with the reason shown, when the date is in a closed week.
     */
    protected function dateIsOpen(): bool
    {
        if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $this->receiptDate) || ! strtotime($this->receiptDate)) {
            return true;       // not a date yet: validation says so on issue
        }
        if ($this->receiptDate > $this->today()) {
            $this->addError('receiptDate', __('A receipt cannot be dated after today.'));

            return false;
        }
        $why = $this->db()->scalar('select receipt_date_refusal(?::date)', [$this->receiptDate]);
        if ($why !== null) {
            $this->addError('receiptDate', Language::refusal($why));

            return false;
        }

        return true;
    }

    public function updatedPayerType(): void
    {
        $this->unpick();
        $this->adding = false;
    }

    public function addLine(): void
    {
        $this->lines[] = $this->blankLine();
    }

    public function removeLine(int $index): void
    {
        unset($this->lines[$index]);
        $this->lines = array_values($this->lines) ?: [$this->blankLine()];
    }

    /** Systematic giving is done by the entry screen: it writes the two lines. */
    public function split(): void
    {
        $this->resetErrorBag();
        $amount = round((float) str_replace(',', '', $this->systematic), 2);
        $categories = $this->db()->table('giving_categories')->whereIn('code', ['TITHE', 'COMBINED'])->where('is_active', true)->pluck('id', 'code');

        if ($amount <= 0) {
            $this->addError('systematic', __('Enter the amount of systematic giving.'));

            return;
        }

        if (count($categories) < 2) {
            $this->addError('systematic', __('This church has no active Tithe and Combined offering categories to split between.'));

            return;
        }

        $tithe = round($amount / 2, 2);
        $this->lines = [
            ['category' => $categories['TITHE'], 'amount' => (string) $tithe, 'pledge' => ''],
            ['category' => $categories['COMBINED'], 'amount' => (string) round($amount - $tithe, 2), 'pledge' => ''],
        ];
        $this->systematic = '';
    }

    /** Enter in the search box takes the first person found. */
    public function pickFirst(): void
    {
        if ($found = $this->foundPeople()) {
            $this->pick($found[0]->person_id);
        }
    }

    public function startAdding(): void
    {
        $this->adding = true;
        $parts = preg_split('/\s+/', trim($this->find), 2);
        $looksLikeAName = ! preg_match('/\d/', $this->find);
        $this->g_first = $looksLikeAName ? ($parts[0] ?? '') : '';
        $this->g_last = $looksLikeAName ? ($parts[1] ?? '') : '';
        $this->g_phone = $looksLikeAName ? '' : trim($this->find);
        $this->g_gender = '';
    }

    /** A giver who is not on record: saved as a visitor, to be confirmed by the Clerk (add_giver). */
    public function addGiver(): void
    {
        $this->validate([
            'g_first' => 'required|string|max:80', 'g_last' => 'required|string|max:80',
            'g_gender' => ['nullable', Rule::in(array_keys(Labels::GENDER))],
        ], attributes: ['g_first' => 'first name', 'g_last' => 'last name']);

        $country = $this->db()->table('churches')->where('id', $this->churchId())->value('country_code');
        $id = $this->step('add_giver', [
            $this->g_first, $this->g_last, Phone::normalize($this->g_phone, $country), $this->g_gender ?: null,
        ], __('The giver was added as a visitor. The Clerk will confirm their details later.'));

        if ($id !== null) {
            $this->pick((string) $id);
            $this->adding = false;
            $this->reset('g_first', 'g_last', 'g_phone', 'g_gender');
        }
    }

    public function total(): float
    {
        return round(array_sum(array_map(fn ($line) => (float) str_replace(',', '', (string) $line['amount']), $this->lines)), 2);
    }

    public function issue(): void
    {
        $this->last = null;
        $lines = array_values(array_filter($this->lines, fn ($line) => $line['category'] !== '' || trim((string) $line['amount']) !== ''));

        // quick feedback only; the database's answer is final
        $this->lines = $lines ?: [$this->blankLine()];
        $this->validate([
            'payerType' => [Rule::in(['person', 'anonymous', 'external'])],
            'pickedId' => [Rule::requiredIf($this->payerType === 'person')],
            'payerName' => [Rule::requiredIf($this->payerType === 'external'), 'nullable', 'string', 'max:120'],
            'method' => [Rule::in(array_keys(Labels::RECEIPT_METHOD))],
            'accountId' => 'required|uuid',
            'receiptDate' => 'required|date',
            'referenceDate' => 'nullable|date',
            'reportDate' => 'nullable|date',
            'lines' => 'required|array|min:1',
            'lines.*.category' => 'required|uuid',
            'lines.*.amount' => ['required', 'regex:/^\d[\d,]*(\.\d{1,2})?$/'],
            'lines.*.pledge' => 'nullable|uuid',
        ], [
            'pickedId.required' => __('Choose the giver, or say the gift has no name.'),
            'payerName.required' => __('Write the name to put on the receipt.'),
            'accountId.required' => __('There is no money account you may receive this into.'),
            'lines.*.category.required' => __('Choose what the amount is for.'),
            'lines.*.amount.required' => __('Enter the amount.'),
            'lines.*.amount.regex' => __('Write the amount as a number, such as 5000 or 5,000.50.'),
        ]);

        if (! $this->dateIsOpen()) {
            return;
        }

        $id = (string) Str::uuid();
        $number = null;
        $values = $this->clean([
            'id' => $id,
            'church_id' => $this->churchId(),
            'receipt_date' => $this->receiptDate,
            'money_account_id' => $this->accountId,
            'payer_type' => $this->payerType,
            'person_id' => $this->payerType === 'person' ? $this->pickedId : null,
            'payer_name' => $this->payerType === 'person' ? null : $this->payerName,
            'payment_method' => $this->method,
            'payment_reference' => $this->method === 'cash' ? null : $this->reference,
            'payment_reference_date' => $this->method === 'cash' ? null : $this->referenceDate,
            'total_amount' => $this->total(),
            'notes' => $this->notes,
            'report_date' => $this->reportDate,
            'report_date_reason' => $this->reportDate === '' ? null : $this->reportReason,
            'member_message_id' => $this->payerType === 'person' ? $this->fromMessage : null,
        ]);

        $done = $this->attempt(function () use ($values, $lines, $id, &$number) {
            $db = $this->db();
            $values['batch_id'] = $this->batchId ?: $db->scalar('select open_automatic_batch(?, ?::payment_method_type, ?::date, ?::date)',
                [$this->accountId, $this->method, $this->receiptDate, $this->reportDate ?: null]);
            $db->table('receipts')->insert($values);

            foreach ($lines as $i => $line) {
                $db->table('receipt_lines')->insert([
                    'church_id' => $this->churchId(), 'receipt_id' => $id, 'line_no' => $i + 1,
                    'category_id' => $line['category'], 'amount' => (float) str_replace(',', '', $line['amount']),
                    'pledge_id' => $line['pledge'] ?: null,
                ]);
            }

            $number = $db->scalar('select post_receipt(?)', [$id]);
        });

        if (! $done) {
            return;
        }

        $this->last = [
            'id' => $id,
            'number' => $number,
            'total' => $values['total_amount'],
            'giver' => $this->payerType === 'person' ? $this->pickedName : ($this->payerName ?: __('No name (loose offering)')),
            'held' => (int) $this->db()->table('notification_outbox')->where('receipt_id', $id)->where('status', 'held')->count(),
        ];

        // ready for the next giver: the batch, the method and the account stay
        $this->unpick();
        $this->reset('payerName', 'reference', 'referenceDate', 'systematic', 'reportDate', 'reportReason', 'notes', 'adding', 'fromMessage');
        $this->lines = [$this->blankLine()];
    }

    /** The giver wants the message before leaving: send this receipt's messages now. */
    public function sendNow(): void
    {
        if ($this->last === null) {
            return;
        }

        $sent = $this->step('release_held_notifications', [$this->last['id']]);

        if ($sent !== null) {
            $this->notice = ((int) $sent).' '.((int) $sent === 1 ? 'message was' : 'messages were').' handed to the sender.';
            $this->last['held'] = 0;
        }
    }

    /** Record the paper copy (print_receipt) and offer the page to print. */
    public function printLast(): void
    {
        if ($this->last !== null && ($url = $this->printOne($this->last['id'])) !== null) {
            $this->last['print'] = $url;
        }
    }

    /** The last receipts this teller issued, newest first, so they can see what just went through. */
    private function recent(): array
    {
        return $this->db()->select(
            "select r.id, r.receipt_number, r.receipt_date, r.status, r.total_amount, r.payer_name,
                    p.first_name, p.middle_name, p.last_name, p.member_number,
                    (select string_agg(coalesce(gc.name_local, gc.name) || ' ' || to_char(rl.amount, 'FM999,999,999,990.00'), ', ' order by rl.line_no)
                       from receipt_lines rl join giving_categories gc on gc.id = rl.category_id where rl.receipt_id = r.id) as lines
               from receipts r left join people p on p.id = r.person_id
              where r.status <> 'draft' and r.issued_by = current_app_user_id()
              order by r.issued_at desc nulls last
              limit 5"
        );
    }

    /** The name of the batch the next receipt goes into by itself, or null when there is none. */
    private function automaticBatch(): ?string
    {
        $isDate = fn (string $date) => preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) && strtotime($date);

        return $this->accountId === '' ? null : $this->db()->scalar(
            'select label from automatic_batch(?, ?::payment_method_type, ?::date, ?::date)',
            [$this->accountId, $this->method, $isDate($this->receiptDate) ? $this->receiptDate : $this->today(), $isDate($this->reportDate) ? $this->reportDate : null]
        );
    }

    public function render()
    {
        $db = $this->db();
        $batch = $this->batch();

        return view('livewire.collections.desk', [
            'accounts' => $batch && $this->method === 'cash'
                ? $db->table('money_accounts')->where('id', $batch->money_account_id)->get(['id', 'name', 'kind'])->all()
                : $this->accounts(),
            'batches' => $db->select(
                "select b.id, coalesce(b.label, 'Batch of '||to_char(b.batch_date, 'DD Mon')) as label, b.batch_date, m.name as drawer
                   from collection_batches b join money_accounts m on m.id = b.money_account_id
                  where b.status = 'open' and b.report_date is null and may_receive_into(b.money_account_id, 'cash') is null
                  order by b.batch_date desc, b.created_at desc"
            ),
            'automaticBatch' => $this->automaticBatch(),
            'categories' => $db->table('giving_categories')->where('is_active', true)->orderBy('sort_order')->orderBy('name')
                ->get(['id', 'code', 'name', 'name_local', 'requires_giver']),
            'pledges' => $this->pickedId === null ? collect() : $db->table('pledges as p')
                ->join('pledge_campaigns as c', 'c.id', '=', 'p.campaign_id')
                ->join('v_pledge_progress as v', 'v.pledge_id', '=', 'p.id')
                ->where('p.person_id', $this->pickedId)->where('p.status', 'active')
                ->orderBy('c.name')->get(['p.id', 'c.name', 'c.category_id', 'v.outstanding']),
            'picked' => $this->pickedId === null ? null : $db->table('people')->where('id', $this->pickedId)
                ->first(['id', 'is_provisional', 'phone_mobile', 'membership_status']),
            'today' => $this->today(),
            // the first day a receipt may be dated: the day after the last closed Sabbath
            'earliestDate' => $db->scalar('select earliest_receipt_date()'),
            'currency' => $this->currency(),
            'total' => $this->total(),
            'canChooseSabbath' => $this->allowed('receipts.report_date'),
            // why this person may not record now (their Sabbath close waits, or a Sabbath passed without one)
            'blocked' => ($why = $db->scalar('select teller_block_reason()')) === null ? null : Language::refusal($why),
            'comingSabbath' => $db->scalar('select receipt_report_date(current_church_id(), ?::date)', [
                preg_match('/^\d{4}-\d{2}-\d{2}$/', $this->receiptDate) && strtotime($this->receiptDate) ? $this->receiptDate : $this->today(),
            ]),
            'canPrint' => $this->allowed('receipts.print'),
            'recent' => $this->recent(),
        ]);
    }
}
