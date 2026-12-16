<?php

namespace App\Livewire\Collections;

use App\Livewire\Concerns\StaffScreen;
use App\Support\Language;
use Illuminate\Support\Str;
use Livewire\Attributes\Layout;
use Livewire\Component;

/**
 * The page the browser prints for one print run: one paper receipt per
 * receipt, in the order the database put them (envelope order), narrow enough
 * for a thermal printer. The copies were recorded when the run was made; a
 * second copy prints as COPY / NAKALA.
 */
#[Layout('layouts.print')]
class PrintRun extends Component
{
    use StaffScreen;

    public const PERMISSION = 'receipts.print';

    public string $runId;

    public function mount(string $run): void
    {
        abort_unless(Str::isUuid($run), 404);
        $this->runId = $run;
    }

    public function render()
    {
        $db = $this->db();
        $run = $db->table('receipt_print_runs')->where('id', $this->runId)->first();
        abort_if($run === null, 404);

        // a teller prints their own receipts; anything wider is a supervisor's
        abort_unless($run->requested_by === $this->userId() || $run->teller_user_id === $this->userId() || $this->allowed('tellers.supervise'), 403);

        $church = $db->table('churches as c')->leftJoin('organizations as o', 'o.id', '=', 'c.conference_id')
            ->where('c.id', $this->churchId())->first(['c.name', 'c.timezone', 'o.name as conference']);

        $items = $db->table('v_receipt_print_items')->where('run_id', $run->id)->orderBy('seq')->get();

        return view('livewire.collections.print-run', [
            'run' => $run,
            'items' => $items,
            // each share of a split offering is a line of its own
            'shares' => $db->table('v_receipt_line_shares')->whereIn('receipt_id', $items->pluck('receipt_id'))
                ->orderBy('line_no')->orderBy('share_no')->get()->groupBy('receipt_id'),
            'church' => $church,
            'footer' => json_decode((string) $db->table('church_settings')->where('key', 'receipt.footer')->value('value'), true),
            // the slips are for the givers, so they are in the church's language, not the teller's
            'language' => Language::ofChurch(),
        ])->title(__('Receipts :number', ['number' => $run->run_number]));
    }
}
