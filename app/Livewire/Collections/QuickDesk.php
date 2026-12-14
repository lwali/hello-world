<?php

namespace App\Livewire\Collections;

use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;

/**
 * The quick receipt: the teller's desk laid out for the four everyday cases
 * (tithe only; systematic giving, half tithe and half offerings; tithe and
 * offerings in other amounts; offerings only). There is one box for tithe, one
 * for offerings and one that halves a single amount between the two, so the
 * teller never chooses a kind of giving from a list for these. A fourth box
 * takes the church budget offering, which stands apart from the other three.
 *
 * Only the way of entering differs. The receipt is written and issued by the
 * desk's own issue(), so it is numbered, split by fund and posted by the
 * database's post_receipt exactly as on the Issue a receipt screen.
 */
#[Layout('layouts.app')]
#[Title('Quick receipt')]
class QuickDesk extends Desk
{
    private const AMOUNT = '/^\d[\d,]*(\.\d{1,2})?$/';

    public string $tithe = '';

    public string $offering = '';

    /** The church budget offering: its own amount, not touched by the halving. */
    public string $budget = '';

    /**
     * Any other giving on the same receipt (building, camp meeting ...).
     *
     * @var list<array{category: string, amount: string, pledge: string}>
     */
    public array $extras = [];

    public function mount(): void
    {
        parent::mount();

        // a corrected receipt starts from what the old one said: put its lines in the boxes
        $pair = $this->pair();

        foreach ($this->lines as $line) {
            if ($line['category'] === '' && $line['amount'] === '') {
                continue;
            }

            if ($line['category'] === ($pair['TITHE'] ?? null) && $this->tithe === '') {
                $this->tithe = $line['amount'];
            } elseif ($line['category'] === ($pair['COMBINED'] ?? null) && $this->offering === '') {
                $this->offering = $line['amount'];
            } elseif ($line['category'] === ($pair['BUDGET'] ?? null) && $this->budget === '') {
                $this->budget = $line['amount'];
            } else {
                $this->extras[] = $line;
            }
        }

        $this->lines = [];
    }

    /** The church's Tithe, Combined offering and Church budget offering, by code. */
    private function pair(): array
    {
        return $this->db()->table('giving_categories')->whereIn('code', ['TITHE', 'COMBINED', 'BUDGET'])->where('is_active', true)->pluck('id', 'code')->all();
    }

    private function number(string $amount): float
    {
        return round((float) str_replace(',', '', $amount), 2);
    }

    public function pick(string $id): void
    {
        parent::pick($id);

        if ($this->pickedId !== null) {
            $this->dispatch('giver-picked');      // the screen moves to the Tithe box
        }
    }

    /** Enter in the search box takes the first person found. */
    public function pickFirst(): void
    {
        if ($found = $this->foundPeople()) {
            $this->pick($found[0]->person_id);
        }
    }

    public function updatedPayerType(): void
    {
        parent::updatedPayerType();

        if ($this->payerType === 'anonymous') {
            $this->tithe = $this->systematic = '';        // tithe must name its giver
        }
    }

    public function addExtra(): void
    {
        $this->extras[] = ['category' => '', 'amount' => '', 'pledge' => ''];
    }

    public function removeExtra(int $index): void
    {
        unset($this->extras[$index]);
        $this->extras = array_values($this->extras);
    }

    public function issue(): void
    {
        $this->resetErrorBag();
        $this->last = null;
        $this->tithe = trim($this->tithe);
        $this->offering = trim($this->offering);
        $this->budget = trim($this->budget);
        $this->systematic = trim($this->systematic);
        $this->extras = array_values(array_filter($this->extras, fn ($line) => $line['category'] !== '' || trim((string) $line['amount']) !== ''));
        $pair = $this->pair();

        // the screen halves the one amount as it is typed; this is the same sum for when it did not
        if ($this->systematic !== '' && $this->tithe === '' && $this->offering === '') {
            $this->validate(['systematic' => ['regex:'.self::AMOUNT]], ['systematic.regex' => __('Write the amount as a number, such as 5000 or 5,000.50.')]);
            $amount = $this->number($this->systematic);
            $half = round($amount / 2, 2);
            $this->tithe = (string) $half;
            $this->offering = (string) round($amount - $half, 2);
        }

        $this->validate([
            'tithe' => ['nullable', 'regex:'.self::AMOUNT],
            'offering' => ['nullable', 'regex:'.self::AMOUNT],
            'budget' => ['nullable', 'regex:'.self::AMOUNT],
            'extras.*.category' => 'required|uuid',
            'extras.*.amount' => ['required', 'regex:'.self::AMOUNT],
            'extras.*.pledge' => 'nullable|uuid',
        ], [
            'tithe.regex' => __('Write the amount as a number, such as 5000 or 5,000.50.'),
            'offering.regex' => __('Write the amount as a number, such as 5000 or 5,000.50.'),
            'budget.regex' => __('Write the amount as a number, such as 5000 or 5,000.50.'),
            'extras.*.category.required' => __('Choose what the amount is for.'),
            'extras.*.amount.required' => __('Enter the amount.'),
            'extras.*.amount.regex' => __('Write the amount as a number, such as 5000 or 5,000.50.'),
        ]);

        $lines = [];

        foreach (['TITHE' => 'tithe', 'COMBINED' => 'offering', 'BUDGET' => 'budget'] as $code => $box) {
            if ($this->number($this->$box) <= 0) {
                continue;
            }

            if (! isset($pair[$code])) {
                $this->addError($box, __('This church does not have this giving in use.'));

                return;
            }

            $lines[] = ['category' => $pair[$code], 'amount' => $this->$box, 'pledge' => ''];
        }

        $lines = [...$lines, ...$this->extras];

        if ($lines === []) {
            $this->addError('tithe', __('Enter the amount given.'));

            return;
        }

        $this->lines = $lines;
        parent::issue();

        if ($this->last !== null) {
            $this->reset('tithe', 'offering', 'budget', 'extras');
            $this->dispatch('receipt-issued');      // the screen goes back to the search box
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

    public function render()
    {
        return view('livewire.collections.quick-desk', parent::render()->getData() + [
            'pair' => $this->pair(),
            'recent' => $this->recent(),
        ]);
    }
}
