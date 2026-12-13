<?php

namespace App\Billing;

use App\Reports\Document;
use App\Reports\Table;
use App\Support\Labels;
use Illuminate\Database\ConnectionInterface;

/**
 * Reading the platform's invoices to a church (part 40). Nothing is decided
 * here: the database gives a user only the invoices they may see (their own
 * church's with 'billing.view', every church's for a platform admin), and
 * every change is one of its steps.
 */
final class Invoices
{
    public static function find(ConnectionInterface $db, string $id): ?object
    {
        return $db->table('v_platform_invoices')->where('id', $id)->first();
    }

    /** @return list<object> */
    public static function lines(ConnectionInterface $db, string $invoiceId): array
    {
        return $db->table('v_platform_invoice_lines')->where('invoice_id', $invoiceId)->orderBy('line_no')->get()->all();
    }

    /** @return list<object> */
    public static function payments(ConnectionInterface $db, string $invoiceId): array
    {
        return $db->table('v_platform_payments')->where('invoice_id', $invoiceId)->orderBy('received_on')->orderBy('created_at')->get()->all();
    }

    /** Who invoices are from and how they are paid. @return array<string, ?string> */
    public static function details(ConnectionInterface $db): array
    {
        return json_decode((string) $db->scalar('select billing_details()'), true) ?: [];
    }

    /** What a line is for, in the user's language. */
    public static function line(object $line): string
    {
        $text = match ($line->kind) {
            'subscription' => __(':service, :from to :to', [
                'service' => __($line->service_name).($line->plan_name ? ' ('.__($line->plan_name).')' : ''),
                'from' => Labels::day($line->period_from), 'to' => Labels::day($line->period_to),
            ]),
            'sms_units' => trans_choice(':count SMS unit|:count SMS units', (int) $line->units, ['count' => number_format((int) $line->units)]),
            'whatsapp_units' => trans_choice(':count WhatsApp unit|:count WhatsApp units', (int) $line->units, ['count' => number_format((int) $line->units)]),
            default => '',
        };

        return trim($text.($line->description ? ($text === '' ? '' : '. ').$line->description : ''));
    }

    /** The state of an invoice in a word, with "overdue" where it is. */
    public static function state(object $invoice): string
    {
        $state = (string) Labels::of('INVOICE_STATUS', $invoice->effective_status);

        return $invoice->is_overdue ? __(':state, overdue', ['state' => $state]) : $state;
    }

    /** The invoice as a document, for the PDF. */
    public static function document(ConnectionInterface $db, object $invoice): Document
    {
        $details = self::details($db);
        $currency = trim($invoice->currency_code);

        $document = new Document(
            __('Invoice :number', ['number' => $invoice->invoice_number]),
            (string) ($details['seller_name'] ?? config('app.name')),
            __('Issued :issued, due :due', ['issued' => Labels::day($invoice->issued_on), 'due' => Labels::day($invoice->due_on)]),
            $currency,
        );
        foreach (array_filter([$details['seller_address'] ?? null,
            ($details['seller_tax_id'] ?? null) ? __('TIN: :number', ['number' => $details['seller_tax_id']]) : null]) as $line) {
            $document->line($line);
        }
        $document->line(__('To: :church', ['church' => $invoice->church_name]));
        $document->line(__('State: :state', ['state' => self::state($invoice)]));

        $table = $document->table()->column(__('For'))->column(__('Amount (:currency)', ['currency' => $currency]), Table::MONEY);
        foreach (self::lines($db, $invoice->id) as $line) {
            $table->row([self::line($line), $line->amount]);
        }
        $table->total([__('Total'), $invoice->total]);
        if ((float) $invoice->paid > 0) {
            $table->row([__('Paid'), $invoice->paid]);
            $table->total([__('Left to pay'), $invoice->balance]);
        }

        $payments = self::payments($db, $invoice->id);
        if ($payments !== []) {
            $paid = $document->table(__('Payments'))->column(__('Date'), Table::DATE)->column(__('How'))->column(__('Reference'))
                ->column(__('Amount (:currency)', ['currency' => $currency]), Table::MONEY);
            foreach ($payments as $payment) {
                $paid->row([$payment->received_on,
                    Labels::of('PLATFORM_PAYMENT_METHOD', $payment->method).($payment->reversed_at ? ' ('.__('reversed').')' : ''),
                    $payment->reference, $payment->amount]);
            }
        }

        if ($invoice->notes) {
            $document->note($invoice->notes);
        }
        if ($invoice->status === 'issued' && ($details['payment_instructions'] ?? null)) {
            $document->note(__('How to pay: :how', ['how' => $details['payment_instructions']]));
            $document->note(__('Give the invoice number :number as the reference of the payment.', ['number' => $invoice->invoice_number]));
        }

        return $document;
    }
}
