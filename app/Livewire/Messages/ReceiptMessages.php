<?php

namespace App\Livewire\Messages;

use App\Database\DatabaseFunction;
use App\Exceptions\DatabaseRefusal;
use App\Livewire\Concerns\StaffScreen;
use App\Messaging\Sender;
use App\Support\Labels;
use App\Support\ServerCheck;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

/**
 * Every message written for a receipt and what became of it: for answering a
 * giver who says no SMS came. The state of each is the database's
 * (v_receipt_messages, part 55). "Send waiting messages now" does the message
 * sender's work for this church when the sender is not running. "SMS for
 * receipts already issued" writes the SMS of receipts that never had one, from
 * a date on (part 63).
 */
#[Layout('layouts.app')]
#[Title('Receipt messages')]
class ReceiptMessages extends Component
{
    use StaffScreen, WithPagination;

    public const PERMISSION = 'receipts.view';

    private const MAY_SEND = 'receipts.create|tellers.supervise|notifications.manage';

    private const MAY_WRITE_MISSING = 'tellers.supervise|notifications.manage';

    /** Receipts issued on or after this day that have no SMS get one (write_missing_receipt_sms). */
    public string $missingFrom = '';

    #[Url(as: 'q')]
    public string $query = '';

    #[Url]
    public string $from = '';

    #[Url]
    public string $to = '';

    #[Url]
    public string $state = '';

    #[Url]
    public string $channel = '';

    public function mount(): void
    {
        $this->missingFrom = $this->today();

        if ($this->from === '' && $this->to === '' && $this->query === '') {
            $this->to = $this->today();
            $this->from = date('Y-m-d', strtotime($this->to.' -6 days'));
        }
    }

    public function updated(): void
    {
        $this->resetPage();
    }

    public function pick(string $state): void
    {
        $this->state = $this->state === $state ? '' : $state;
        $this->resetPage();
    }

    /** Whatever the date: the messages in line for the sender. */
    public function showWaiting(): void
    {
        $this->reset('query', 'from', 'to', 'channel');
        $this->state = 'waiting';
        $this->resetPage();
    }

    public function sendWaiting(Sender $sender): void
    {
        $this->notice = null;
        $this->resetErrorBag();

        try {
            $ids = array_map(fn ($row) => array_values((array) $row)[0], DatabaseFunction::call('messages_to_send_now'));
        } catch (DatabaseRefusal $e) {
            $this->addError('database', $e->getMessage());

            return;
        }

        $count = $sender->sendThese($ids);
        $left = $count['left'];

        $said = [trans_choice(':count message was sent.|:count messages were sent.', $count['sent'], ['count' => number_format($count['sent'])])];
        if ($count['failed']) {
            $said[] = trans_choice(':count could not be sent; the reason is in the list.|:count could not be sent; the reasons are in the list.', $count['failed'], ['count' => number_format($count['failed'])]);
        }
        if ($left > 0) {
            $said[] = trans_choice(':count is still waiting: press the button again.|:count are still waiting: press the button again.', $left, ['count' => number_format($left)]);
        }
        $this->notice = implode(' ', $said);
    }

    /** The SMS of receipts that never had one, from the chosen day on. Nothing is written twice. */
    public function writeMissing(): void
    {
        if (! $this->isDate($this->missingFrom)) {
            $this->notice = null;
            $this->addError('database', __('Choose the date to start from'));

            return;
        }

        $written = $this->step('write_missing_receipt_sms', [$this->missingFrom]);

        if ($written !== null) {
            $this->notice = trans_choice(':count SMS was written. It goes out with the waiting messages, or when the teller closes that day.|:count SMS were written. They go out with the waiting messages, or when the teller closes that day.', (int) $written, ['count' => number_format((int) $written)]);
        }
    }

    private function isDate(string $value): bool
    {
        return (bool) preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) && strtotime($value) !== false;
    }

    public function render()
    {
        $db = $this->db();
        $tz = $this->timezone();
        $q = trim($this->query);
        // 0784 670 370, 784670370 and +255784670370 are one phone: the last nine digits
        $digits = preg_match('/^[\d\s+().-]+$/', $q) ? substr(preg_replace('/\D/', '', $q), -9) : '';

        $base = $db->table('v_receipt_messages as m')
            ->when($this->isDate($this->from), fn ($x) => $x->whereRaw('m.created_at >= (?::date)::timestamp at time zone ?', [$this->from, $tz]))
            ->when($this->isDate($this->to), fn ($x) => $x->whereRaw('m.created_at < (?::date + 1)::timestamp at time zone ?', [$this->to, $tz]))
            ->when(isset(Labels::CHANNEL[$this->channel]), fn ($x) => $x->where('m.channel', $this->channel))
            ->when($q !== '', fn ($x) => $x->where(fn ($w) => $w
                ->where('m.receipt_number', 'ilike', "%{$q}%")
                ->orWhere('m.giver_name', 'ilike', "%{$q}%")
                ->orWhere('m.recipient_name', 'ilike', "%{$q}%")
                ->orWhere('m.recipient_address', 'ilike', "%{$q}%")
                ->when(strlen($digits) >= 4, fn ($y) => $y->orWhereRaw("regexp_replace(m.recipient_address, '[^0-9]', '', 'g') like ?", ["%{$digits}%"]))));

        $states = (clone $base)->selectRaw('m.state, count(*) as n')->groupBy('m.state')->pluck('n', 'state')->all();

        return view('livewire.messages.receipt-messages', [
            'messages' => $base->when(isset(Labels::RECEIPT_MESSAGE_STATE[$this->state]), fn ($x) => $x->where('m.state', $this->state))
                ->orderByDesc('m.created_at')->orderBy('m.id')->paginate(50),
            'states' => $states,
            'waiting' => (int) $db->table('v_receipt_messages')->where('state', 'waiting')->count(),
            'canSend' => $this->allowed(self::MAY_SEND),
            'missing' => $this->allowed(self::MAY_WRITE_MISSING) && $this->isDate($this->missingFrom)
                ? $db->selectOne('select * from missing_receipt_sms_preview(?)', [$this->missingFrom]) : null,
            'canWriteMissing' => $this->allowed(self::MAY_WRITE_MISSING),
            'canOpenPeople' => $this->allowed('members.view'),
            'senderRunning' => ServerCheck::senderRunning(),
            'tz' => $tz,
        ]);
    }
}
