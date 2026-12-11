<?php

namespace App\Livewire\Platform;

use App\Livewire\Concerns\StaffScreen;
use App\Messaging\Providers\EskiProvider;
use App\Support\Labels;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;

/** Platform admin: every church on the platform, and adding a new one. */
#[Layout('layouts.app')]
#[Title('Churches and subscriptions')]
class Churches extends Component
{
    use StaffScreen;

    public const PLATFORM = true;

    public bool $adding = false;

    public string $name = '';

    public string $code = '';

    public string $conferenceId = '';

    public string $newConference = '';

    public string $city = '';

    public string $region = '';

    public string $default_language = 'sw';

    public string $currency_code = 'TZS';

    public string $timezone = 'Africa/Dar_es_Salaam';

    public string $country_code = 'TZ';

    public string $church_type = 'church';

    public function updatedName(): void
    {
        if ($this->code === '') {
            $this->code = substr(trim(preg_replace('/[^a-z0-9]+/', '-', strtolower(preg_replace('/\b(sda|church)\b/i', '', $this->name))), '-'), 0, 40);
        }
    }

    public function create()
    {
        $this->validate([
            'name' => 'required|string|max:150',
            'code' => 'required|string|max:40',
            'church_type' => [Rule::in(array_keys(Labels::CHURCH_TYPE))],
            'default_language' => [Rule::in(array_keys(Labels::LANGUAGE))],
        ]);

        // the database's steps decide; each is a savepoint of this request
        $conference = $this->conferenceId;
        if (trim($this->newConference) !== '') {
            $conference = $this->step('save_organization', [trim($this->newConference), 'conference']);
            if ($conference === null) {
                return;
            }
            $this->conferenceId = (string) $conference;
            $this->newConference = '';
        }

        $id = $this->step('save_church', [json_encode([
            'name' => $this->name, 'code' => $this->code, 'church_type' => $this->church_type,
            'conference_id' => $conference ?: null, 'city' => $this->city, 'region' => $this->region,
            'country_code' => $this->country_code, 'currency_code' => $this->currency_code,
            'timezone' => $this->timezone, 'default_language' => $this->default_language,
        ])]);

        if ($id !== null) {
            session()->flash('status', __('The church was added with the default platform package. Set it up next.'));

            return $this->redirectRoute('platform.churches.show', $id);
        }
    }

    /**
     * What is left on the platform's own account with the SMS provider, asked of
     * the provider and kept for five minutes. Only this screen shows it, and this
     * screen is for platform admins only. Null when SMS do not go through Eski.
     *
     * @return ?array{balance: ?string, expires: ?string, error: ?string}
     */
    private function providerBalance(): ?array
    {
        if (config('messaging.channels.sms') !== 'eski') {
            return null;
        }

        return Cache::remember('eski.balance', 300, function () {
            try {
                return app(EskiProvider::class)->balance() + ['error' => null];
            } catch (\Throwable $e) {
                report($e);

                return ['balance' => null, 'expires' => null, 'error' => $e->getMessage()];
            }
        });
    }

    public function refreshProviderBalance(): void
    {
        Cache::forget('eski.balance');
    }

    public function render()
    {
        $db = $this->db();

        return view('livewire.platform.churches', [
            'providerBalance' => $this->providerBalance(),
            'churches' => $db->table('churches as c')->leftJoin('organizations as o', 'o.id', '=', 'c.conference_id')
                ->selectRaw("c.id, c.name, c.code, c.city, c.is_active, o.short_name as conference,
                    church_setup_status(c.id) ->> 'ready_for_first_receipt' as ready,
                    (select jsonb_build_object('status', s.effective_status, 'ends_on', s.ends_on, 'days_left', s.days_left, 'plan', s.plan_name, 'in_service', s.in_service_today)
                       from v_church_subscriptions s where s.church_id = c.id and s.service_code = 'platform' and s.status not in ('cancelled', 'expired')
                      order by s.starts_on desc limit 1) as platform,
                    (select v.balance from v_sms_credit v where v.church_id = c.id) as sms_balance,
                    church_has_service(c.id, 'sms') as has_sms")
                ->orderBy('c.name')->get()
                ->each(fn ($church) => $church->platform = $church->platform ? json_decode($church->platform) : null),
            'conferences' => $db->table('organizations')->where('is_active', true)->orderBy('name')->pluck('name', 'id')->all(),
            'senderRequests' => $db->table('church_sms_sender_ids as s')->join('churches as c', 'c.id', '=', 's.church_id')
                ->where('s.status', 'pending')->orderBy('s.requested_at')->get(['c.id', 'c.name', 's.sender_id', 's.requested_at']),
        ]);
    }
}
