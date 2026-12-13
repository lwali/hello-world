<?php

namespace App\Livewire\Assets;

use App\Livewire\Concerns\StaffScreen;
use App\Support\Labels;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * One asset: its details and book value, the checks made of it, and what
 * happens to it over the years: a check, a repair, lost, disposed of. Each is
 * a plain write the database's guard accepts or refuses in its own words
 * (part 44). Nothing here posts to the ledger: money from a sale is received
 * at the desk like any other income.
 */
#[Layout('layouts.app')]
class Show extends Component
{
    use StaffScreen;

    public const PERMISSION = 'assets.view|assets.manage';

    #[Locked]
    public string $assetId = '';

    /** null, or the form that is open: 'check', 'repair', 'lost', 'dispose'. */
    public ?string $panel = null;

    public string $day = '';

    /** '1' found, '0' not found (a radio button's value). */
    public string $found = '1';

    public string $condition = 'good';

    public string $place = '';

    public string $note = '';

    public string $method = 'sold';

    public string $soldFor = '';

    public function mount(string $asset): void
    {
        abort_unless(Str::isUuid($asset), 404);
        abort_unless($this->db()->table('fixed_assets')->where('id', $asset)->exists(), 404);
        $this->assetId = $asset;
    }

    public function openPanel(string $which): void
    {
        abort_unless(in_array($which, ['check', 'repair', 'lost', 'dispose'], true), 404);
        $this->resetErrorBag();
        $this->notice = null;
        $this->reset('found', 'place', 'note', 'method', 'soldFor');

        if ($this->panel === $which) {
            $this->panel = null;

            return;
        }
        $this->panel = $which;
        $this->day = $this->today();
        $row = $this->db()->table('fixed_assets')->where('id', $this->assetId)->first();
        $this->condition = $row->condition;
        $this->place = (string) $row->location;
    }

    private function change(array $values, string $done): void
    {
        if ($this->attempt(fn () => $this->db()->table('fixed_assets')->where('id', $this->assetId)->update($values), $done)) {
            $this->panel = null;
        }
    }

    private function noteText(): ?string
    {
        return trim($this->note) === '' ? null : trim($this->note);
    }

    public function saveCheck(): void
    {
        $this->validate([
            'day' => 'required|date_format:Y-m-d|before_or_equal:today', 'found' => 'in:0,1',
            'condition' => [Rule::in(array_keys(Labels::ASSET_CONDITION))],
            'place' => 'nullable|string|max:120', 'note' => 'nullable|string|max:500',
        ], attributes: ['day' => 'date']);

        if ($this->attempt(fn () => $this->db()->table('asset_checks')->insert([
            'church_id' => $this->churchId(), 'asset_id' => $this->assetId, 'checked_on' => $this->day, 'found' => $this->found === '1',
            'condition' => $this->found === '1' ? $this->condition : null, 'location' => $this->found === '1' ? $this->place : null,
            'notes' => $this->noteText(), 'checked_by' => $this->userId(),
        ]), $this->found === '1' ? __('The check was recorded.') : __('The check was recorded: not found. If the asset is truly gone, record it as lost.'))) {
            $this->panel = null;
        }
    }

    public function saveRepair(): void
    {
        $this->validate(['note' => 'nullable|string|max:500']);
        $this->change(['status' => 'in_repair', 'status_note' => $this->noteText()], __('The asset is marked as in repair.'));
    }

    public function backInUse(): void
    {
        $this->change(['status' => 'in_use', 'status_note' => null], __('The asset is back in use.'));
    }

    public function saveLost(): void
    {
        $this->validate(['day' => 'required|date_format:Y-m-d|before_or_equal:today', 'note' => 'required|string|max:500'],
            ['note.required' => __('Say what happened, for the record.')], ['day' => 'date']);
        $this->change(['status' => 'lost', 'disposed_date' => $this->day, 'status_note' => $this->noteText()], __('The asset is recorded as lost. It stays in the register with its history.'));
    }

    public function saveDisposal(): void
    {
        $this->validate([
            'day' => 'required|date_format:Y-m-d|before_or_equal:today',
            'method' => [Rule::in(array_keys(Labels::ASSET_DISPOSAL))],
            'soldFor' => 'nullable|numeric|min:0|max:999999999999',
            'note' => 'nullable|string|max:500',
        ], attributes: ['day' => 'date', 'soldFor' => 'amount']);

        $this->change([
            'status' => 'disposed', 'disposed_date' => $this->day, 'disposal_method' => $this->method,
            'disposal_value' => $this->method === 'sold' && $this->soldFor !== '' ? $this->soldFor : null,
            'status_note' => $this->noteText(),
        ], $this->method === 'sold'
            ? __('The asset is recorded as sold. Receive the money at the desk like any other income: nothing was posted here.')
            : __('The asset is recorded as disposed of. It stays in the register with its history.'));
    }

    /** A mistake put right: an asset recorded as lost or disposed of is back. */
    public function restore(): void
    {
        $this->change(['status' => 'in_use', 'status_note' => null], __('The asset is back in the register as in use.'));
    }

    public function remove()
    {
        if ($this->attempt(fn () => $this->db()->table('fixed_assets')->where('id', $this->assetId)->delete())) {
            session()->flash('status', __('The asset was deleted.'));

            return $this->redirectRoute('assets.index');
        }
    }

    public function render()
    {
        $db = $this->db();
        $asset = collect($db->select('select * from asset_register()'))->firstWhere('id', $this->assetId);
        abort_if($asset === null, 404);
        $timezone = $this->timezone();

        return view('livewire.assets.show', [
            'a' => $asset,
            'gone' => in_array($asset->status, ['lost', 'disposed'], true),
            'canManage' => $this->allowed('assets.manage'),
            'canDelete' => $this->allowed('assets.manage') && Labels::time($asset->created_at, $timezone, 'Y-m-d') === $this->today(),
            'checks' => $db->table('asset_checks as c')->leftJoin('users as u', 'u.id', '=', 'c.checked_by')
                ->where('c.asset_id', $this->assetId)->orderByDesc('c.checked_on')->orderByDesc('c.created_at')
                ->get(['c.*', 'u.full_name as checked_by_name']),
            'currency' => $this->currency(),
        ])->title($asset->name);
    }
}
