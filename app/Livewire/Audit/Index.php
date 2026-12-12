<?php

namespace App\Livewire\Audit;

use App\Livewire\Concerns\PicksPeriod;
use App\Livewire\Concerns\StaffScreen;
use App\Reports\AuditTrail;
use App\Support\Labels;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * The audit log: every record added, changed or deleted in the church, with
 * who did it, when, from which address, and for a change what it was before
 * and after. The database has kept it since the first day (part 2); this
 * screen reads it through audit_trail (part 39), which asks for 'audit.view'
 * and never shows a password or a secret. Nothing here can be changed.
 */
#[Layout('layouts.app')]
#[Title('Audit log')]
class Index extends Component
{
    use PicksPeriod, StaffScreen;

    public const PERMISSION = 'audit.view';

    public const STEP = 100;

    #[Url]
    public string $table = '';

    #[Url]
    public string $user = '';

    #[Url]
    public string $action = '';

    #[Url]
    public string $search = '';

    /** How many lines are shown; "Show older lines" adds a step. */
    public int $shown = self::STEP;

    /** The line whose whole record is open. */
    public ?int $openId = null;

    public function updated(string $name): void
    {
        if ($name !== 'openId') {
            $this->shown = self::STEP;
            $this->openId = null;
        }
        if (! in_array($this->action, ['', 'INSERT', 'UPDATE', 'DELETE'], true)) {
            $this->action = '';
        }
        if ($this->user !== '' && ! preg_match('/^[0-9a-f-]{36}$/i', $this->user)) {
            $this->user = '';
        }
    }

    public function older(): void
    {
        $this->shown = min($this->shown + self::STEP, 2000);
    }

    public function toggle(int $id): void
    {
        $this->openId = $this->openId === $id ? null : $id;
    }

    public function render()
    {
        $db = $this->db();
        $lines = AuditTrail::lines($db, $this->from, $this->to, $this->table, $this->user, $this->action, $this->search, null, $this->shown + 1);
        $more = count($lines) > $this->shown;
        $lines = array_slice($lines, 0, $this->shown);

        $tables = [];
        foreach ($db->select('select * from audit_trail_tables(?, ?)', [$this->from, $this->to]) as $row) {
            $tables[$row->table_name] = AuditTrail::table($row->table_name).' ('.number_format($row->lines).')';
        }
        asort($tables);

        return view('livewire.audit.index', [
            'lines' => $lines,
            'more' => $more,
            'months' => $this->monthChoices(),
            'tables' => $tables,
            'users' => collect($db->select('select * from audit_trail_users(?, ?)', [$this->from, $this->to]))
                ->mapWithKeys(fn ($u) => [$u->user_id => $u->user_name.' ('.number_format($u->lines).')'])->all(),
            'actions' => Labels::all('AUDIT_ACTION'),
            'tz' => $this->timezone(),
            'query' => array_filter(['from' => $this->from, 'to' => $this->to, 'table' => $this->table, 'user' => $this->user,
                'action' => $this->action, 'search' => trim($this->search)], fn ($v) => $v !== ''),
        ]);
    }
}
