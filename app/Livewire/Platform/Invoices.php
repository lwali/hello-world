<?php

namespace App\Livewire\Platform;

use App\Livewire\Concerns\StaffScreen;
use Illuminate\Support\Str;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * Platform admin: the invoices to churches. What is owed, issuing an invoice
 * by hand, the daily renewal run, and the billing settings (who invoices are
 * from, how a church pays, when renewal invoices go out). Every change is a
 * database step of part 40 that checks the platform admin itself.
 */
#[Layout('layouts.app')]
#[Title('Invoices to churches')]
class Invoices extends Component
{
    use StaffScreen;

    public const PLATFORM = true;

    public const SETTINGS = ['seller_name', 'seller_address', 'seller_tax_id', 'payment_instructions',
        'due_days', 'invoice_days_before', 'plan_after_trial'];

    /** "open", "overdue", "paid", "cancelled" or "" for all. */
    #[Url]
    public string $show = 'open';

    /** One church only. */
    #[Url]
    public string $church = '';

    public bool $issuing = false;

    // the invoice being written
    public string $toChurch = '';

    public string $service = '';

    public string $plan = '';

    public string $periodFrom = '';

    public string $periodTo = '';

    public string $subAmount = '';

    public string $smsUnits = '';

    public string $smsAmount = '';

    public string $waUnits = '';

    public string $waAmount = '';

    public string $otherText = '';

    public string $otherAmount = '';

    public string $dueOn = '';

    public string $notes = '';

    // settings
    /** @var array<string, string> */
    public array $s = [];

    public bool $autoRenew = true;

    public function mount(): void
    {
        if ($this->church !== '' && ! Str::isUuid($this->church)) {
            $this->church = '';
        }
        $this->toChurch = $this->church;

        $settings = $this->db()->table('platform_settings')->where('key', 'like', 'billing.%')->pluck('value', 'key')
            ->map(fn ($value) => json_decode($value, true));
        foreach (self::SETTINGS as $key) {
            $this->s[$key] = (string) ($settings['billing.'.$key] ?? '');
        }
        $this->autoRenew = (bool) ($settings['billing.auto_renew'] ?? true);
    }

    public function updatedService(): void
    {
        $this->plan = '';
    }

    public function issue(): void
    {
        $this->validate([
            'toChurch' => 'required|uuid',
            'periodFrom' => 'nullable|date', 'periodTo' => 'nullable|date', 'dueOn' => 'nullable|date',
            'subAmount' => 'nullable|numeric|min:0', 'smsUnits' => 'nullable|integer|min:1',
            'smsAmount' => 'nullable|numeric|min:0', 'otherAmount' => 'nullable|numeric|min:0',
            'waUnits' => 'nullable|integer|min:1', 'waAmount' => 'nullable|numeric|min:0',
        ], attributes: ['toChurch' => 'church', 'periodFrom' => 'first day', 'periodTo' => 'last day', 'dueOn' => 'due date',
            'subAmount' => 'amount', 'smsUnits' => 'SMS units', 'smsAmount' => 'amount', 'otherAmount' => 'amount',
            'waUnits' => 'WhatsApp units', 'waAmount' => 'amount']);

        $lines = [];
        if ($this->service !== '') {
            $lines[] = $this->clean(['kind' => 'subscription', 'service_code' => $this->service, 'plan_code' => $this->plan,
                'period_from' => $this->periodFrom, 'period_to' => $this->periodTo, 'amount' => $this->subAmount]);
        }
        if ($this->smsUnits !== '') {
            $lines[] = $this->clean(['kind' => 'sms_units', 'units' => $this->smsUnits, 'amount' => $this->smsAmount]);
        }
        if ($this->waUnits !== '') {
            $lines[] = $this->clean(['kind' => 'whatsapp_units', 'units' => $this->waUnits, 'amount' => $this->waAmount]);
        }
        if (trim($this->otherText) !== '' || $this->otherAmount !== '') {
            $lines[] = $this->clean(['kind' => 'other', 'description' => $this->otherText, 'amount' => $this->otherAmount]);
        }
        if ($lines === []) {
            $this->addError('database', __('Fill in at least one line of the invoice.'));

            return;
        }

        $id = $this->step('issue_invoice', [$this->toChurch, json_encode($lines), $this->dueOn ?: null, trim($this->notes) ?: null]);
        if ($id !== null) {
            $this->redirectRoute('platform.invoices.show', ['invoice' => $id]);
        }
    }

    public function runRenewals(): void
    {
        $count = $this->step('issue_renewal_invoices');
        if ($count !== null) {
            $this->notice = (int) $count === 0
                ? __('No subscription needed a renewal invoice today.')
                : trans_choice(':count renewal invoice was issued.|:count renewal invoices were issued.', (int) $count, ['count' => (int) $count]);
        }
    }

    public function saveSettings(): void
    {
        $this->validate(['s.due_days' => 'required|integer|min:0|max:90', 's.invoice_days_before' => 'required|integer|min:1|max:90'],
            attributes: ['s.due_days' => 'days', 's.invoice_days_before' => 'days']);

        $this->step('set_billing_settings', [json_encode($this->s + ['auto_renew' => $this->autoRenew ? 'true' : 'false'])],
            __('The billing settings were saved.'));
    }

    public function render()
    {
        $db = $this->db();

        $invoices = $db->table('v_platform_invoices')
            ->when($this->church !== '', fn ($q) => $q->where('church_id', $this->church))
            ->when($this->show === 'open', fn ($q) => $q->where('status', 'issued'))
            ->when($this->show === 'overdue', fn ($q) => $q->where('status', 'issued')->where('is_overdue', true))
            ->when(in_array($this->show, ['paid', 'cancelled'], true), fn ($q) => $q->where('status', $this->show))
            ->orderByRaw("status = 'issued' desc, due_on, invoice_number desc")->limit(300)->get();

        return view('livewire.platform.invoices', [
            'invoices' => $invoices,
            'owed' => $db->table('v_platform_invoices')->where('status', 'issued')
                ->selectRaw('currency_code, count(*) as invoices, sum(balance) as balance, sum(balance) filter (where is_overdue) as overdue')
                ->groupBy('currency_code')->get(),
            'churches' => $db->table('churches')->where('is_active', true)->orderBy('name')->pluck('name', 'id')->all(),
            'services' => $db->table('platform_services')->where('is_active', true)->orderBy('sort_order')->pluck('name', 'code')->all(),
            'plans' => $this->service === '' ? [] : $db->table('service_plans')->where('is_active', true)->where('service_code', $this->service)
                ->orderBy('name')->get()->mapWithKeys(fn ($plan) => [$plan->code => $plan->name.($plan->price > 0 ? ' · '.trim($plan->currency_code).' '.number_format((float) $plan->price) : '')])->all(),
            'paidPlans' => $db->table('service_plans')->where('is_active', true)->where('service_code', 'platform')->where('price', '>', 0)
                ->whereIn('billing_period', ['month', 'quarter', 'year'])->orderBy('name')->pluck('name', 'code')->all(),
        ]);
    }
}
