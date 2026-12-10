<?php

namespace App\Livewire\Collections;

use App\Livewire\Concerns\StaffScreen;
use Illuminate\Support\Str;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;

/**
 * Collection batches: one service's collection, opened by a teller and
 * counted by two people. The count must equal the batch's cash receipts
 * (close_collection_batch); a counted batch takes no more receipts.
 */
#[Layout('layouts.app')]
#[Title('Collection batches')]
class Batches extends Component
{
    use StaffScreen;

    public const PERMISSION = 'receipts.create|batches.close';

    public string $label = '';

    public string $batchDate = '';

    public string $drawerId = '';

    /** The batch being counted. */
    public ?string $counting = null;

    public string $counted = '';

    public string $counter2 = '';

    public function mount(): void
    {
        $this->batchDate = $this->today();
    }

    /** Cash drawers this user may receive into: the database's answer. */
    private function drawers(): array
    {
        return collect($this->db()->select(
            "select m.id, m.name from money_accounts m
              where m.is_active and m.kind = 'cash_drawer' and may_receive_into(m.id, 'cash') is null
              order by (m.custodian_user_id is not distinct from current_app_user_id()) desc, m.name"
        ))->pluck('name', 'id')->all();
    }

    public function open(): void
    {
        $drawers = $this->drawers();
        $this->drawerId = $this->drawerId ?: (string) array_key_first($drawers);

        $this->validate([
            'label' => 'required|string|max:80', 'batchDate' => 'required|date', 'drawerId' => 'required|uuid',
        ], ['drawerId.required' => __('You have no cash drawer in your name to collect into.')], ['label' => 'name', 'batchDate' => 'date', 'drawerId' => 'drawer']);

        if ($this->attempt(fn () => $this->db()->table('collection_batches')->insert([
            'id' => (string) Str::uuid(), 'church_id' => $this->churchId(), 'batch_date' => $this->batchDate,
            'label' => trim($this->label), 'money_account_id' => $this->drawerId,
        ]), __('The batch is open. Choose it on the receipt screen for each receipt of this collection.'))) {
            $this->reset('label');
        }
    }

    public function remove(string $batchId): void
    {
        $this->attempt(fn () => $this->db()->table('collection_batches')->where('id', $batchId)->where('status', 'open')->delete(),
            __('The empty batch was removed.'));
    }

    public function count(string $batchId): void
    {
        $this->resetErrorBag();
        $this->counting = $this->counting === $batchId ? null : $batchId;
        $this->reset('counted', 'counter2');
    }

    public function close(): void
    {
        $this->validate([
            'counted' => ['required', 'regex:/^\d[\d,]*(\.\d{1,2})?$/'], 'counter2' => 'required|uuid',
        ], [
            'counted.regex' => __('Write the amount as a number, such as 125000.'),
            'counter2.required' => __('A batch is counted by two people. Choose who counted it with you.'),
        ], ['counted' => 'cash counted']);

        if ($this->step('close_collection_batch', [$this->counting, (float) str_replace(',', '', $this->counted), $this->counter2],
            __('The batch is counted. It takes no more receipts.')) !== null) {
            $this->counting = null;
            $this->reset('counted', 'counter2');
        }
    }

    public function render()
    {
        $db = $this->db();

        return view('livewire.collections.batches', [
            'batches' => $db->select(
                "select b.id, b.batch_number, b.label, b.batch_date, b.status, b.counted_total, b.counted_at, m.name as drawer,
                        u1.full_name as counter_1, u2.full_name as counter_2, uc.full_name as opened_by,
                        x.receipts, x.cash, x.non_cash, x.waiting
                   from collection_batches b
                   join money_accounts m on m.id = b.money_account_id
                   left join users u1 on u1.id = b.counted_by_1
                   left join users u2 on u2.id = b.counted_by_2
                   left join users uc on uc.id = b.created_by
                   cross join lateral (
                        select count(*) filter (where r.status in ('issued', 'void_requested')) as receipts,
                               coalesce(sum(r.total_amount) filter (where r.status in ('issued', 'void_requested') and r.payment_method = 'cash'), 0) as cash,
                               coalesce(sum(r.total_amount) filter (where r.status in ('issued', 'void_requested') and r.payment_method <> 'cash'), 0) as non_cash,
                               count(*) filter (where r.status = 'void_requested') as waiting
                          from receipts r where r.batch_id = b.id) x
                  where b.status = 'open' or b.batch_date >= church_today() - 14
                  order by (b.status = 'open') desc, b.batch_date desc, b.created_at desc"
            ),
            'drawers' => $this->drawers(),
            'staff' => $db->table('church_users as cu')->join('users as u', 'u.id', '=', 'cu.user_id')
                ->where('cu.is_active', true)->where('u.id', '<>', $this->userId())->orderBy('u.full_name')->pluck('u.full_name', 'u.id')->all(),
            'currency' => $this->currency(),
            'tz' => $this->timezone(),
            'canOpen' => $this->allowed('receipts.create'),
            'canCount' => $this->allowed('batches.close'),
        ]);
    }
}
