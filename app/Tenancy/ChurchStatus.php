<?php

namespace App\Tenancy;

use Illuminate\Support\Facades\DB;

/**
 * What the frame's banners show, asked of the database for the current church:
 * whether its subscription lets it work (church_access) and whether its SMS
 * credit is low (sms_credit_status).
 */
class ChurchStatus
{
    /** "full", "finish_only" (grace after a lapse) or "read_only". */
    public function access(): string
    {
        return (string) DB::connection('staff')->scalar('select church_access()');
    }

    /** @return object{balance: int, threshold: int, is_low: bool, used_this_month: ?int}|null */
    public function smsCredit(): ?object
    {
        return DB::connection('staff')->selectOne('select * from sms_credit_status()');
    }

    /** @return object{balance: int, threshold: int, is_low: bool, used_this_month: ?int, has_service: bool}|null */
    public function whatsappCredit(): ?object
    {
        return DB::connection('staff')->selectOne('select * from whatsapp_credit_status()');
    }

    /**
     * What the church owes the platform (billing_status, part 40). Null when it
     * owes nothing or the user may not see the church's billing.
     *
     * @return object{open_invoices: int, amount_due: string, currency_code: string, next_due_on: string, overdue: bool}|null
     */
    public function billing(): ?object
    {
        return DB::connection('staff')->selectOne('select * from billing_status()');
    }

    /** How many membership transfers wait for this church's part (part 42); 0 for a user who does not keep the roll. */
    public function transfersWaiting(): int
    {
        return (int) DB::connection('staff')->scalar('select transfers_waiting()');
    }

    public function churchName(string $churchId): ?string
    {
        return DB::connection('staff')->table('churches')->where('id', $churchId)->value('name');
    }
}
