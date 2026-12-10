<?php

namespace App\Livewire\Platform;

use App\Livewire\Concerns\StaffScreen;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;

/**
 * Platform admin: the packages a church can be subscribed to, and the
 * platform-wide settings that go with them. A subscription copies its
 * package's terms when it is made, so a change here touches new ones only.
 */
#[Layout('layouts.app')]
#[Title('Service packages')]
class Packages extends Component
{
    use StaffScreen;

    public const PLATFORM = true;

    public const PERIODS = ['month' => 'Monthly', 'quarter' => 'Quarterly', 'year' => 'Yearly', 'one_off' => 'One-off'];

    public bool $editing = false;

    public string $service_code = 'platform';

    public string $code = '';

    public string $name = '';

    public string $billing_period = 'year';

    public string $price = '0';

    public string $currency_code = 'TZS';

    public string $included_units = '';

    public string $duration_days = '';

    public bool $is_default = false;

    public bool $is_active = true;

    public string $defaultSenderId = '';

    public string $graceDays = '';

    public function mount(): void
    {
        $settings = $this->db()->table('platform_settings')->pluck('value', 'key')->map(fn ($value) => json_decode($value, true));
        $this->defaultSenderId = (string) ($settings['sms.default_sender_id'] ?? '');
        $this->graceDays = (string) ($settings['subscriptions.lapse_grace_days'] ?? '');
    }

    public function edit(?string $planId = null): void
    {
        $this->resetErrorBag();
        $this->notice = null;
        $this->reset('service_code', 'code', 'name', 'billing_period', 'price', 'currency_code', 'included_units', 'duration_days', 'is_default', 'is_active');
        $this->editing = true;

        if ($planId !== null) {
            $plan = $this->db()->table('service_plans')->where('id', $planId)->first();
            abort_if($plan === null, 404);
            $this->service_code = $plan->service_code;
            $this->code = $plan->code;
            $this->name = $plan->name;
            $this->billing_period = $plan->billing_period;
            $this->price = (string) (float) $plan->price;
            $this->currency_code = trim((string) $plan->currency_code) ?: 'TZS';
            $this->included_units = (string) $plan->included_units;
            $this->duration_days = (string) $plan->duration_days;
            $this->is_default = (bool) $plan->is_default;
            $this->is_active = (bool) $plan->is_active;
        }
    }

    public function save(): void
    {
        $this->validate([
            'code' => ['required', 'string', 'max:40', 'regex:/^[a-z0-9][a-z0-9-]*$/'],
            'name' => 'required|string|max:100',
            'billing_period' => [Rule::in(array_keys(self::PERIODS))],
            'price' => 'required|numeric|min:0',
            'included_units' => 'nullable|integer|min:1',
            'duration_days' => 'nullable|integer|min:1',
        ], ['code.regex' => __('A code is small letters, digits and hyphens, such as yearly.')],
            ['included_units' => 'SMS included', 'duration_days' => 'length in days']);

        $saved = $this->step('save_service_plan', [
            $this->service_code, $this->code, trim($this->name), $this->billing_period, (float) $this->price,
            (float) $this->price > 0 ? strtoupper($this->currency_code) : null,
            $this->included_units === '' ? null : (int) $this->included_units,
            $this->duration_days === '' ? null : (int) $this->duration_days,
            $this->is_default ? 'true' : 'false', $this->is_active ? 'true' : 'false',
        ], __('The package was saved.'));

        if ($saved !== null) {
            $this->editing = false;
        }
    }

    public function saveSettings(): void
    {
        $this->validate(['graceDays' => 'required|integer|min:0|max:60', 'defaultSenderId' => 'nullable|string|max:11'],
            attributes: ['graceDays' => 'days', 'defaultSenderId' => 'sender ID']);

        if ($this->step('set_default_sms_sender_id', [trim($this->defaultSenderId)]) !== null
            && $this->step('set_lapse_grace_days', [(int) $this->graceDays]) !== null) {
            $this->notice = __('The platform settings were saved.');
        }
    }

    public function render()
    {
        $db = $this->db();

        return view('livewire.platform.packages', [
            'services' => $db->table('platform_services')->orderBy('sort_order')->get(),
            'plans' => $db->table('service_plans as p')
                ->selectRaw("p.*, (select count(*) from church_subscriptions s where s.plan_id = p.id and s.status in ('trial', 'active', 'past_due')) as churches")
                ->orderByDesc('is_active')->orderBy('name')->get()->groupBy('service_code'),
            'periods' => self::PERIODS,
        ]);
    }
}
