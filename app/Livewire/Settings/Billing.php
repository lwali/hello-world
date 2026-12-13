<?php

namespace App\Livewire\Settings;

use App\Billing\Invoices;
use App\Livewire\Concerns\StaffScreen;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;

/**
 * The church's side of platform billing: its subscriptions, the invoices the
 * platform sent it, what it has paid and how to pay. Read only: invoices and
 * payments are recorded by the platform. The database gives these records to
 * a user with 'billing.view' only (part 40).
 */
#[Layout('layouts.app')]
#[Title('Subscription and invoices')]
class Billing extends Component
{
    use StaffScreen;

    public const PERMISSION = 'billing.view';

    /** The invoice whose lines and payments are open. */
    public ?string $openId = null;

    public function open(string $id): void
    {
        $this->openId = $this->openId === $id ? null : $id;
    }

    public function render()
    {
        $db = $this->db();
        $church = $this->churchId();

        return view('livewire.settings.billing', [
            'subscriptions' => $db->table('v_church_subscriptions')->where('church_id', $church)
                ->whereNotIn('status', ['cancelled', 'expired'])->orderBy('service_code')->get(),
            'credit' => $db->selectOne('select * from sms_credit_status()'),
            'whatsappCredit' => $db->selectOne('select * from whatsapp_credit_status()'),
            'invoices' => $db->table('v_platform_invoices')->where('church_id', $church)
                ->orderByRaw("status = 'issued' desc, issued_on desc, invoice_number desc")->limit(200)->get(),
            'lines' => $this->openId ? Invoices::lines($db, $this->openId) : [],
            'payments' => $this->openId ? Invoices::payments($db, $this->openId) : [],
            'details' => Invoices::details($db),
        ]);
    }
}
