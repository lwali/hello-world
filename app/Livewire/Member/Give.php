<?php

namespace App\Livewire\Member;

use App\Livewire\Concerns\MemberScreen;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;

/**
 * The member tells the office what they gave by mobile money or through the
 * bank (part 9): how much for each giving, and the reference of the payment.
 * It waits for a teller, who checks that the money arrived and issues the
 * receipt, corrects it with a reason, or turns it down with a reason. The
 * member can take it back while it waits.
 */
#[Layout('layouts.member')]
#[Title('Give')]
class Give extends Component
{
    use MemberScreen;

    /** The ways a member can have paid without coming to the desk. */
    public const METHODS = ['mobile_money', 'bank_transfer'];

    public string $method = 'mobile_money';

    public string $reference = '';

    public string $paidOn = '';

    public string $note = '';

    /** @var array<string, string> giving category id => amount typed */
    public array $amounts = [];

    /** @var array<string, string> pledge id => amount typed */
    public array $towards = [];

    public function mount(): void
    {
        $this->paidOn = (string) $this->frame->today;
    }

    public function send(): void
    {
        $this->validate([
            'method' => [Rule::in(self::METHODS)],
            'reference' => 'required|string|max:60',
            'paidOn' => 'required|date_format:Y-m-d|before_or_equal:'.$this->frame->today,
            'note' => 'nullable|string|max:300',
            'amounts.*' => ['nullable', 'regex:/^\s*\d[\d,]*(\.\d{1,2})?\s*$/'],
            'towards.*' => ['nullable', 'regex:/^\s*\d[\d,]*(\.\d{1,2})?\s*$/'],
        ], [], ['reference' => 'reference', 'paidOn' => 'date paid', 'note' => 'note', 'amounts.*' => 'amount', 'towards.*' => 'amount']);

        $number = fn ($typed) => (float) str_replace([',', ' '], '', (string) $typed);
        $lines = [];

        foreach ($this->amounts as $category => $typed) {
            if ($number($typed) > 0) {
                $lines[] = ['category_id' => $category, 'amount' => $number($typed)];
            }
        }

        // a gift towards a pledge goes under the giving its campaign is receipted under
        $pledges = $this->db()->table('v_my_pledges')->where('status', 'active')->pluck('category_id', 'pledge_id');
        foreach ($this->towards as $pledge => $typed) {
            if ($number($typed) > 0 && isset($pledges[$pledge])) {
                $lines[] = ['category_id' => $pledges[$pledge], 'amount' => $number($typed), 'pledge_id' => $pledge];
            }
        }

        if ($lines === []) {
            $this->addError('database', __('Type an amount for at least one giving.'));

            return;
        }

        $sent = $this->step('submit_my_collection', [
            json_encode($lines), $this->method, trim($this->reference), $this->paidOn, trim($this->note) === '' ? null : trim($this->note),
        ], __('Sent to the treasury office. A teller will check that the money arrived, and your receipt will follow.'));

        if ($sent !== null) {
            $this->reset('reference', 'note', 'amounts', 'towards');
        }
    }

    public function takeBack(string $collectionId): void
    {
        $this->step('cancel_my_collection', [$collectionId], __('It was taken back. The office will not look at it.'));
    }

    public function render()
    {
        $db = $this->db();
        $categories = $db->table('v_my_giving_categories')->orderBy('sort_order')->orderBy('name')->get();

        return view('livewire.member.give', [
            'categories' => $categories,
            'pledges' => $db->table('v_my_pledges')->where('status', 'active')
                ->whereIn('category_id', $categories->pluck('category_id'))->orderBy('pledge_date')->get(),
            'sent' => $db->table('v_my_collections')->orderByDesc('submitted_at')->limit(20)->get()
                ->each(function ($row) {
                    $row->lines = json_decode((string) $row->lines) ?? [];
                    $row->received_lines = json_decode((string) $row->received_lines) ?? [];
                }),
            'canSend' => $this->canSend(),
        ]);
    }
}
