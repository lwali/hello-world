<?php

namespace App\Livewire\People;

use App\Livewire\Concerns\StaffScreen;
use App\People\MemberSheet;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;
use Livewire\WithFileUploads;

/**
 * Load members from the spreadsheet template: choose the file, read what it
 * would do, then load. Nothing is loaded unless every row is right.
 */
#[Layout('layouts.app')]
#[Title('Load members from a spreadsheet')]
class Import extends Component
{
    use StaffScreen, WithFileUploads;

    public const PERMISSION = 'members.manage';

    public $file = null;

    /** What the last check found; null before a file is checked. */
    public ?array $result = null;

    /** What the load wrote; null until then. */
    public ?array $loaded = null;

    public function updatedFile(): void
    {
        $this->result = $this->loaded = null;
        $this->resetErrorBag();

        $this->validate(['file' => 'required|file|max:10240|extensions:xlsx,csv'], [
            'file.extensions' => __('Choose an Excel file (.xlsx) or a CSV file.'),
            'file.max' => __('The file is larger than 10 MB.'),
        ]);

        $checked = $this->read();

        if ($checked !== null) {
            $this->result = $this->summary($checked);
        }
    }

    public function load(): void
    {
        if ($this->file === null) {
            return;
        }

        $checked = $this->read();

        if ($checked === null) {
            return;
        }

        $this->result = $this->summary($checked);

        if ($checked['errors'] !== [] || $this->result['to_load'] === 0) {
            return;
        }

        $counts = null;
        $done = $this->attempt(function () use ($checked, &$counts) {
            $counts = (new MemberSheet($this->db(), $this->churchId()))->load($checked);
        });

        if ($done) {
            $this->loaded = $counts;
            $this->result = null;
            $this->file = null;
        }
    }

    private function read(): ?array
    {
        try {
            $read = MemberSheet::read($this->file->getRealPath(), $this->file->getClientOriginalExtension());
        } catch (\Throwable $e) {
            report($e);
            $this->addError('file', __('The file could not be read. Save it as an Excel workbook (.xlsx) and try again.'));

            return null;
        }

        if ($read['rows'] === []) {
            $this->addError('file', $read['problems'][0] ?? __('The sheet has no people in it.'));

            return null;
        }

        return (new MemberSheet($this->db(), $this->churchId()))->check($read['rows']) + ['problems' => $read['problems']];
    }

    /** Only what the screen shows travels with the page, not the people themselves. */
    private function summary(array $checked): array
    {
        $new = array_values(array_filter($checked['people'], fn ($p) => ! $p['skip']));

        return [
            'rows' => count($checked['people']),
            'to_load' => count($new),
            'members' => count(array_filter($new, fn ($p) => $p['membership_status'] === 'member')),
            'skipped' => $checked['skipped'],
            'links' => $checked['links'],
            'new_households' => $checked['new_households'],
            'new_groups' => $checked['new_groups'],
            'errors' => array_slice($checked['errors'], 0, 200),
            'error_count' => count($checked['errors']),
            'warnings' => array_slice($checked['warnings'], 0, 50),
            'problems' => $checked['problems'],
            'sample' => array_map(fn ($p) => [
                'line' => $p['line'],
                'name' => trim("{$p['first_name']} {$p['middle_name']} {$p['last_name']}"),
                'member_number' => $p['member_number'], 'date_of_birth' => $p['date_of_birth'],
                'phone_mobile' => $p['phone_mobile'], 'household' => $p['household'],
                'member' => $p['membership_status'] === 'member',
            ], array_slice($new, 0, 8)),
        ];
    }

    public function render()
    {
        return view('livewire.people.import', ['columns' => MemberSheet::COLUMNS]);
    }
}
