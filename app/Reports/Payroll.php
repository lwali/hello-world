<?php

namespace App\Reports;

use App\Support\Labels;
use Illuminate\Database\ConnectionInterface;

/**
 * The payroll's papers: a month's pay sheet, one worker's payslip, and the
 * summary of a period. The figures are the database's (payroll_run_sheet,
 * payroll_summary, part 46), which checks who asks.
 */
final class Payroll
{
    public static function sheet(ConnectionInterface $db, string $runId): Document
    {
        $data = self::json($db, 'payroll_run_sheet(?)', [$runId]);
        $run = $data['run'];
        $document = self::start($db, __('Pay sheet'), Labels::day($run['period_month'], 'F Y'));
        $document->line($run['run_number'].' · '.Labels::of('PAY_RUN_STATE', $run['state'])
            .($run['pay_date'] ? ' · '.__('Pay date :date', ['date' => Labels::date($run['pay_date'])]) : ''));
        $document->line(implode(' · ', array_filter([
            __('Prepared by :name', ['name' => $run['prepared_by_name']]),
            $run['approved_by_name'] ? __('Approved by :name', ['name' => $run['approved_by_name']]) : null,
        ])));

        $table = $document->table()->column(__('Worker'))->column(__('Job'))->column(__('Basic pay').' ('.$document->currency.')', Table::MONEY);
        foreach ($data['items'] as $item) {
            $table->column(__($item['name']), Table::MONEY);
        }
        $table->column(__('Gross pay'), Table::MONEY)->column(__('Deductions'), Table::MONEY)->column(__('Net pay'), Table::MONEY)->column(__('Signature'));
        foreach ($data['lines'] as $line) {
            $table->row([
                $line['name'], $line['job_title'], $line['basic'],
                ...array_map(fn ($item) => $line['items'][$item['item_id']] ?? null, $data['items']),
                $line['gross'], $line['deductions'], $line['net'], '',
            ]);
        }
        $table->total([
            __('Total'), '', $run['basic'], ...array_column($data['items'], 'total'), $run['gross'], $run['deductions'], $run['net'], '',
        ]);

        $table = $document->table(__('Where the money goes'))->column('')->column(__('Paid to'))->column($document->currency, Table::MONEY);
        $table->row([__('Net pay'), __('The workers'), $run['net']]);
        foreach ($data['items'] as $item) {
            if ($item['kind'] !== 'allowance') {
                $table->row([__($item['name']), $item['kept_by_church'] ? __('Kept by the church') : ($item['payee'] ?? ''), $item['total']]);
            }
        }
        $table->total([__('Cost to the church'), '', $run['cost']]);

        if ($run['status'] !== 'approved') {
            $document->note(__('This pay run is not approved: the figures may still change.'));
        }
        $document->note(__('Gross pay is the basic pay and the allowances. Net pay is the gross pay less the deductions. What the church pays on top is not taken from the workers.'));

        return $document;
    }

    public static function payslip(ConnectionInterface $db, string $runId, string $lineId): ?Document
    {
        $data = self::json($db, 'payroll_run_sheet(?)', [$runId]);
        $run = $data['run'];
        $line = collect($data['lines'])->firstWhere('line_id', $lineId);
        if ($line === null) {
            return null;
        }
        $document = self::start($db, __('Payslip'), Labels::day($run['period_month'], 'F Y'));
        $document->line($line['name'].($line['job_title'] ? ' · '.$line['job_title'] : ''));
        $document->line($run['run_number'].($run['pay_date'] ? ' · '.__('Pay date :date', ['date' => Labels::date($run['pay_date'])]) : ''));
        $numbers = array_filter([
            $line['tax_number'] ? 'TIN '.$line['tax_number'] : null,
            $line['pension_number'] ? __('Pension fund number :number', ['number' => $line['pension_number']]) : null,
        ]);
        if ($numbers !== []) {
            $document->line(implode(' · ', $numbers));
        }

        $of = fn (string $kind) => array_values(array_filter($data['items'], fn ($i) => $i['kind'] === $kind && isset($line['items'][$i['item_id']])));

        $table = $document->table(__('Pay'))->column('')->column($document->currency, Table::MONEY);
        $table->row([__('Basic pay'), $line['basic']]);
        foreach ($of('allowance') as $item) {
            $table->row([__($item['name']), $line['items'][$item['item_id']]]);
        }
        $table->total([__('Gross pay'), $line['gross']]);

        $table = $document->table(__('Deductions'))->column('')->column($document->currency, Table::MONEY);
        foreach ($of('deduction') as $item) {
            $table->row([__($item['name']), $line['items'][$item['item_id']]]);
        }
        $table->total([__('Total deductions'), $line['deductions']]);

        $table = $document->table(__('Net pay'))->column('')->column($document->currency, Table::MONEY);
        $table->total([__('Net pay'), $line['net']]);
        $how = array_filter([Labels::of('WORKER_PAY_METHOD', $line['pay_method']), $line['bank_name'], $line['pay_account']]);
        if ($how !== []) {
            $table->row([__('Paid by').': '.implode(', ', $how), null]);
        }

        if ($of('employer') !== []) {
            $table = $document->table(__('Paid by the church on top'))->column('')->column($document->currency, Table::MONEY);
            foreach ($of('employer') as $item) {
                $table->row([__($item['name']), $line['items'][$item['item_id']]]);
            }
        }
        if ($line['note']) {
            $document->note($line['note']);
        }
        if ($run['status'] !== 'approved') {
            $document->note(__('This pay run is not approved: the figures may still change.'));
        }

        return $document;
    }

    public static function summary(ConnectionInterface $db, string $from, string $to): Document
    {
        return self::buildSummary($db, self::json($db, 'payroll_summary(?, ?)', [$from, $to]));
    }

    public static function buildSummary(ConnectionInterface $db, array $data): Document
    {
        $document = self::start($db, __('Payroll summary'), __(':from to :to', [
            'from' => Labels::day($data['from'], 'F Y'), 'to' => Labels::day($data['to'], 'F Y'),
        ]));

        $table = $document->table(__('By month'))->column(__('Month'))->column(__('Pay run'))->column(__('Workers'), Table::NUMBER)
            ->column(__('Gross pay').' ('.$document->currency.')', Table::MONEY)->column(__('Deductions'), Table::MONEY)->column(__('Net pay'), Table::MONEY)
            ->column(__('Paid by the church on top'), Table::MONEY)->column(__('Cost to the church'), Table::MONEY)->column(__('Paid'), Table::MONEY);
        foreach ($data['months'] as $m) {
            $table->row([Labels::day($m['month'], 'F Y'), $m['run_number'], $m['workers'], $m['gross'], $m['deductions'], $m['net'], $m['employer'], $m['cost'], $m['paid']]);
        }
        $sum = fn (string $key) => array_sum(array_column($data['months'], $key));
        $table->total([__('Total'), '', '', $sum('gross'), $sum('deductions'), $sum('net'), $sum('employer'), $sum('cost'), $sum('paid')]);

        $table = $document->table(__('By worker'))->column(__('Worker'))->column(__('Job'))->column(__('Months'), Table::NUMBER)->column(__('Basic pay'), Table::MONEY);
        foreach ($data['items'] as $item) {
            $table->column(__($item['name']), Table::MONEY);
        }
        $table->column(__('Gross pay'), Table::MONEY)->column(__('Deductions'), Table::MONEY)->column(__('Net pay'), Table::MONEY);
        foreach ($data['workers'] as $w) {
            $table->row([
                $w['name'], $w['job_title'], $w['months'], $w['basic'],
                ...array_map(fn ($item) => $w['items'][$item['item_id']] ?? null, $data['items']),
                $w['gross'], $w['deductions'], $w['net'],
            ]);
        }
        $table->total([
            __('Total'), '', '', array_sum(array_column($data['workers'], 'basic')), ...array_column($data['items'], 'total'),
            $sum('gross'), $sum('deductions'), $sum('net'),
        ]);

        $table = $document->table(__('By pay item'))->column(__('Pay item'))->column(__('Kind'))->column(__('Paid to'))->column($document->currency, Table::MONEY);
        foreach ($data['items'] as $item) {
            $table->row([
                __($item['name']), Labels::of('PAY_ITEM_KIND', $item['kind']),
                $item['kind'] === 'allowance' ? __('The workers') : ($item['kept_by_church'] ? __('Kept by the church') : ($item['payee'] ?? '')), $item['total'],
            ]);
        }
        $document->note(__('Approved pay runs only. "Paid" is what payment vouchers have paid of a run so far.'));

        return $document;
    }

    public static function json(ConnectionInterface $db, string $call, array $arguments): array
    {
        return json_decode((string) $db->scalar("select {$call}", $arguments), true) ?? [];
    }

    private static function start(ConnectionInterface $db, string $title, string $period): Document
    {
        $church = $db->table('churches')->where('id', $db->scalar('select current_church_id()'))->first(['name', 'currency_code']);

        return new Document($title, (string) $church?->name, $period, (string) $church?->currency_code);
    }
}
