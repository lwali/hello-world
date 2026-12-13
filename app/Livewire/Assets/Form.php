<?php

namespace App\Livewire\Assets;

use App\Livewire\Concerns\PicksPeople;
use App\Livewire\Concerns\StaffScreen;
use App\Support\Labels;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * Add an asset to the register or change its details. Leaving the register
 * (lost, disposed of), repairs and checks are recorded on the asset's own
 * page. The database gives the tag number when none is typed and refuses
 * what is not a valid asset (part 44).
 */
#[Layout('layouts.app')]
class Form extends Component
{
    use PicksPeople, StaffScreen;

    public const PERMISSION = 'assets.manage';

    private const TEXT = ['tag_number', 'name', 'model', 'serial_number', 'description', 'location', 'supplier'];

    private const CHOICES = ['category_id', 'group_id', 'fund_id', 'payment_id', 'acquired_date', 'warranty_expires'];

    /** Set when the page opens; the browser cannot change it. */
    #[Locked]
    public ?string $assetId = null;

    /** @var array<string, string> */
    public array $f = [];

    public string $quantity = '1';

    public string $cost = '';

    public string $years = '';

    public string $acquired_how = 'bought';

    public string $condition = 'good';

    /** Useful life in months, as the screens type it: in years. */
    public static function toYears(?int $months): string
    {
        return $months ? rtrim(rtrim(number_format($months / 12, 2, '.', ''), '0'), '.') : '';
    }

    public static function toMonths(mixed $years): ?int
    {
        return is_numeric($years) && (float) $years > 0 ? max(1, (int) round((float) $years * 12)) : null;
    }

    /** "10 years", "18 months", or that it does not wear out. */
    public static function life(?int $months): string
    {
        return match (true) {
            ! $months => __('Does not wear out'),
            $months === 12 => __('1 year'),
            $months % 12 === 0 => __(':count years', ['count' => intdiv($months, 12)]),
            default => __(':count months', ['count' => $months]),
        };
    }

    public function mount(?string $asset = null): void
    {
        $this->f = array_fill_keys([...self::TEXT, ...self::CHOICES], '');

        if ($asset === null) {
            return;
        }
        abort_unless(Str::isUuid($asset), 404);
        $row = $this->db()->table('fixed_assets')->where('id', $asset)->first();
        abort_if($row === null, 404);

        $this->assetId = $row->id;
        foreach (array_keys($this->f) as $field) {
            $this->f[$field] = (string) ($row->{$field} ?? '');
        }
        $this->quantity = (string) $row->quantity;
        $this->cost = $row->cost === null ? '' : (string) (float) $row->cost;
        $this->years = self::toYears($row->useful_life_months);
        $this->acquired_how = $row->acquired_how;
        $this->condition = $row->condition;
        if ($row->custodian_person_id && $this->allowed('members.view')) {
            $this->pick($row->custodian_person_id);
        } else {
            $this->pickedId = $row->custodian_person_id;
        }
    }

    public function save()
    {
        // quick feedback only; the database's answer is final
        $this->validate([
            'f.name' => 'required|string|max:120',
            'f.tag_number' => ['nullable', 'string', 'max:40', Rule::unique('staff.fixed_assets', 'tag_number')
                ->where('church_id', $this->churchId())->ignore($this->assetId)],
            'quantity' => 'required|integer|min:1|max:100000',
            'cost' => 'nullable|numeric|min:0|max:999999999999',
            'years' => 'nullable|numeric|min:0.5|max:100',
            'f.acquired_date' => 'nullable|date_format:Y-m-d|before_or_equal:today',
            'f.warranty_expires' => 'nullable|date_format:Y-m-d',
            'f.category_id' => 'nullable|uuid', 'f.group_id' => 'nullable|uuid', 'f.fund_id' => 'nullable|uuid', 'f.payment_id' => 'nullable|uuid',
            'acquired_how' => [Rule::in(array_keys(Labels::ASSET_ACQUIRED))],
            'condition' => [Rule::in(array_keys(Labels::ASSET_CONDITION))],
        ], ['f.tag_number.unique' => __('Another asset already has this tag number.')], [
            'f.name' => 'name', 'f.tag_number' => 'tag number', 'f.acquired_date' => 'date acquired',
            'f.warranty_expires' => 'warranty end', 'years' => 'useful life',
        ]);

        $values = $this->clean($this->f) + [
            'quantity' => (int) $this->quantity,
            'cost' => $this->cost === '' ? null : $this->cost,
            'useful_life_months' => self::toMonths($this->years),
            'acquired_how' => $this->acquired_how,
            'condition' => $this->condition,
            'custodian_person_id' => $this->pickedId,
        ];

        $id = $this->assetId ?? (string) Str::uuid();

        $saved = $this->attempt(fn () => $this->assetId === null
            ? $this->db()->table('fixed_assets')->insert($values + ['id' => $id, 'church_id' => $this->churchId()])
            : $this->db()->table('fixed_assets')->where('id', $id)->update($values));

        if ($saved) {
            session()->flash('status', $this->assetId === null ? __('The asset was added to the register.') : __('The changes were saved.'));

            return $this->redirectRoute('assets.show', $id);
        }
    }

    public function render()
    {
        $db = $this->db();
        $vouchers = $this->allowed('payments.create|payments.approve|ledger.view')
            ? $db->table('v_payments')->where('status', 'paid')->where('kind', '<>', 'remittance')
                ->orWhere('id', $this->f['payment_id'] ?: null)
                ->orderByDesc('payment_date')->limit(150)->get(['id', 'voucher_number', 'payment_date', 'payee_name', 'total_amount'])
                ->mapWithKeys(fn ($v) => [$v->id => $v->voucher_number.' · '.Labels::day($v->payment_date).' · '.$v->payee_name.' · '.Labels::money($v->total_amount)])->all()
            : [];

        return view('livewire.assets.form', [
            'categories' => $db->table('asset_categories')->where('is_active', true)->orWhere('id', $this->f['category_id'] ?: null)
                ->orderBy('name')->pluck('name', 'id')->all(),
            'groups' => $db->table('groups')->where('is_active', true)->orWhere('id', $this->f['group_id'] ?: null)
                ->orderBy('name')->pluck('name', 'id')->all(),
            'funds' => $db->table('funds')->where('fund_class', '<>', 'conference')->where('is_active', true)
                ->orWhere('id', $this->f['fund_id'] ?: null)->orderBy('name')->get(['id', 'name', 'name_local'])
                ->mapWithKeys(fn ($fund) => [$fund->id => Labels::local($fund->name, $fund->name_local)])->all(),
            'vouchers' => $vouchers,
            'canPickPerson' => $this->allowed('members.view'),
            'currency' => $this->currency(),
        ])->title($this->assetId === null ? 'Add an asset' : 'Change an asset');
    }
}
