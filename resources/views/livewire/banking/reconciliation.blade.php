@use('App\Support\Labels')
<div>
    <div class="mb-4">
        <h1 class="h1">{{ __('Reconciliation') }}</h1>
        <p class="hint">{{ __('Load the statement the bank or M-Pesa gave you. Ghala matches each line to what is recorded: receipts paid straight into the account, deposits and other transfers, and vouchers paid from it. What is left is for you to look at.') }}</p>
    </div>

    <x-notice :notice="$notice" />

    @if (! $accounts)
        <div class="card"><p class="text-slate-600">{{ __('The church has no bank or mobile money account yet. The Administrator adds it under Money accounts.') }}</p></div>
    @else
        <div class="mb-4 grid gap-4 lg:grid-cols-2">
            <div class="card">
                <x-input label="Account" name="account" :options="$accounts" live />
                <p class="hint mt-1">{{ Labels::of('MONEY_ACCOUNT_KIND', $detail->kind) }}@if ($detail->institution_name), {{ $detail->institution_name }}@endif @if ($detail->account_number) {{ $detail->account_number }}@endif</p>

                <form wire:submit="load" class="mt-4">
                    <label for="f-file" class="label">{{ __('The statement file') }}</label>
                    <p class="hint">{{ __('The Excel or CSV file as the bank or M-Pesa gave it. Ghala knows these layouts by itself:') }} {{ collect(\App\Banking\Statements\StatementReader::formats())->map(fn ($name) => __($name))->implode(', ') }}. {{ __('For any other bank you say once which column is which.') }}
                        @if ($keptColumns && ! $statement) <button type="button" class="link" wire:click="forgetColumns" wire:confirm="{{ __('Forget the columns chosen for this account? The next statement asks again.') }}">{{ __('Forget the columns chosen for this account') }}</button> @endif</p>
                    <input id="f-file" type="file" wire:model="file" accept=".xlsx,.xls,.csv" class="mt-2 block text-sm">
                    <p wire:loading wire:target="file" class="hint mt-1">{{ __('Reading the file…') }}</p>
                    @if ($statement && $statement->needsColumns)
                        <div class="mt-3 rounded-md border border-slate-200 p-3" data-test="columns">
                            <p class="text-sm font-medium">{{ __('Which column is which?') }}</p>
                            <p class="hint">{{ __('Ghala does not know this layout by itself. Choose the heading of each column as it stands in the file. The date and the amounts are needed; the reference is what a line is matched by. Ghala keeps your choice for this account.') }}</p>
                            <div class="mt-2 grid gap-3 sm:grid-cols-2">
                                <x-input label="The headings are on row" name="headingRow" type="number" min="1" max="60" live />
                                @foreach (\App\Banking\Statements\MappedStatement::COLUMNS as $column => $label)
                                    <x-input label="{{ $label }}" name="columns.{{ $column }}" :options="$headings" empty="Not in the file" live wire:key="col-{{ $column }}-{{ $headingRow }}" />
                                @endforeach
                            </div>
                        </div>
                    @endif
                    @error('file') <p class="error mt-2" role="alert" data-test="file-problem">{{ $message }}</p> @enderror

                    @if ($statement && $statement->problem === null)
                        <div class="mt-3 rounded-md border border-slate-200 p-3 text-sm" data-test="read">
                            <p class="font-medium">{{ __($statement->formatName) }}</p>
                            <p>{{ __(':from to :to', ['from' => Labels::date($statement->periodFrom), 'to' => Labels::date($statement->periodTo)]) }},
                                {{ trans_choice(':count line|:count lines', count($statement->lines), ['count' => number_format(count($statement->lines))]) }}</p>
                            <p>{{ __('Money in') }} {{ $currency }} {{ Labels::money($statement->moneyIn()) }}, {{ __('money out') }} {{ Labels::money($statement->moneyOut()) }}</p>
                            @if ($statement->closingBalance !== null)
                                <p>{{ __('Opens with :opening and closes with :closing', ['opening' => Labels::money($statement->openingBalance), 'closing' => Labels::money($statement->closingBalance)]) }}</p>
                            @endif
                            @if ($statement->needsColumns)
                                <p class="mt-2 font-medium">{{ __('The first lines, as Ghala reads them:') }}</p>
                                <div class="overflow-x-auto" data-test="first-lines"><table class="tbl mt-1 text-xs">
                                    <thead><tr><th>{{ __('Date') }}</th><th>{{ __('Description') }}</th><th>{{ __('Reference') }}</th><th class="text-right">{{ __('In') }}</th><th class="text-right">{{ __('Out') }}</th><th class="text-right">{{ __('Balance') }}</th></tr></thead>
                                    <tbody>
                                        @foreach (array_slice($statement->lines, 0, 4) as $first)
                                            <tr><td>{{ Labels::day($first['date'], 'j M Y') }}</td><td>{{ $first['description'] }}</td><td class="break-all">{{ $first['reference'] }}</td>
                                                <td class="text-right tabular-nums">{{ $first['amount'] > 0 ? Labels::money($first['amount']) : '' }}</td>
                                                <td class="text-right tabular-nums">{{ $first['amount'] < 0 ? Labels::money(-$first['amount']) : '' }}</td>
                                                <td class="text-right tabular-nums">{{ $first['balance'] !== null ? Labels::money($first['balance']) : '' }}</td></tr>
                                        @endforeach
                                    </tbody>
                                </table></div>
                            @endif
                            <div class="mt-3 flex flex-wrap items-center gap-3">
                                <button type="submit" class="btn" wire:loading.attr="disabled">{{ __('Load into :account', ['account' => $detail->name]) }}</button>
                                <button type="button" class="btn-light" wire:click="removeFile">{{ __('Not this file') }}</button>
                            </div>
                        </div>
                    @endif
                </form>
            </div>

            <div class="card" data-test="summary">
                <h2 class="h2">{{ __('Does the bank agree with the books?') }}</h2>
                @if (! $summary)
                    <p class="mt-2 text-slate-600">{{ __('No statement is loaded for this account yet.') }}</p>
                @else
                    <p class="hint">{{ __('On :date, the last line loaded.', ['date' => Labels::date($summary->as_of)]) }}</p>
                    <table class="tbl mt-2">
                        <tbody>
                            @if ($summary->statement_balance !== null)
                                <tr><td>{{ __('The statement shows') }}</td><td class="text-right tabular-nums" data-test="statement-balance">{{ Labels::money($summary->statement_balance) }}</td></tr>
                                <tr><td>{{ __('The books show') }}</td><td class="text-right tabular-nums" data-test="book-balance">{{ Labels::money($summary->book_balance) }}</td></tr>
                                <tr class="font-medium"><td>{{ __('Difference') }}</td><td class="text-right tabular-nums" data-test="difference">{{ Labels::money($summary->difference) }}</td></tr>
                            @endif
                            <tr><td>{{ __('On the statement, not matched to the books') }} ({{ number_format($summary->not_in_books->count) }})</td>
                                <td class="text-right tabular-nums">{{ __('in') }} {{ Labels::money($summary->not_in_books->money_in) }}, {{ __('out') }} {{ Labels::money($summary->not_in_books->money_out) }}</td></tr>
                            @if ($summary->set_aside->count > 0)
                                <tr><td class="pl-6 text-slate-600">{{ __('of which set aside') }} ({{ number_format($summary->set_aside->count) }})</td>
                                    <td class="text-right tabular-nums text-slate-600">{{ Labels::money($summary->set_aside->net) }}</td></tr>
                            @endif
                            <tr><td>{{ __('In the books, not on the statement') }} ({{ number_format($summary->not_on_statement->count) }})</td>
                                <td class="text-right tabular-nums">{{ __('in') }} {{ Labels::money($summary->not_on_statement->money_in) }}, {{ __('out') }} {{ Labels::money($summary->not_on_statement->money_out) }}</td></tr>
                            @if ($summary->statement_balance !== null && (float) $summary->start_difference != 0)
                                <tr><td>{{ __('Difference before the first line loaded (:date)', ['date' => Labels::date($summary->first_date)]) }}</td>
                                    <td class="text-right tabular-nums">{{ Labels::money($summary->start_difference) }}</td></tr>
                            @endif
                            @if ($summary->statement_balance !== null && (float) $summary->unexplained != 0)
                                <tr class="text-amber-900"><td>{{ __('Not explained by the above') }}</td><td class="text-right tabular-nums">{{ Labels::money($summary->unexplained) }}</td></tr>
                            @endif
                        </tbody>
                    </table>
                    <p class="mt-2 text-sm">{{ trans_choice(':count line is matched.|:count lines are matched.', $summary->matched, ['count' => number_format($summary->matched)]) }}
                        <button type="button" class="link" wire:click="matchAgain">{{ __('Match again') }}</button></p>
                    <p class="hint">{{ __('Match again after recording a receipt, a deposit or a voucher that the statement shows.') }}</p>
                @endif
            </div>
        </div>

        @if ($summary)
            <div class="card mb-4 overflow-x-auto">
                <div class="flex flex-wrap items-end gap-3">
                    <x-input label="Show" name="show" :options="['unmatched' => 'Not matched', 'matched' => 'Matched', 'set_aside' => 'Lines set aside', 'all' => 'All lines']" live />
                    <x-input label="From date" name="from" type="date" live />
                    <x-input label="To date" name="to" type="date" live />
                    <x-input label="Find" name="query" live placeholder="Reference, description or amount" class="min-w-56 flex-1" />
                    @if ($canPost)
                        <x-input label="A charge is borne by" name="chargeFund" :options="$funds" empty="The local church budget" />
                    @endif
                </div>

                <table class="tbl mt-3">
                    <thead><tr><th>{{ __('Date') }}</th><th>{{ __('Description') }}</th><th>{{ __('Reference') }}</th>
                        <th class="text-right">{{ __('In') }} ({{ $currency }})</th><th class="text-right">{{ __('Out') }}</th><th class="text-right">{{ __('Balance') }}</th>
                        <th>{{ __('In the books') }}</th></tr></thead>
                    <tbody>
                        @forelse ($lines as $line)
                            <tr wire:key="l-{{ $line->id }}" data-test="line-{{ $line->status }}" class="align-top">
                                <td class="whitespace-nowrap">{{ Labels::date($line->statement_date) }}</td>
                                <td class="max-w-72 break-words">{{ $line->description }}</td>
                                <td class="min-w-28 max-w-40 break-all">{{ $line->reference }}</td>
                                <td class="text-right tabular-nums">{{ $line->amount > 0 ? Labels::money($line->amount) : '' }}</td>
                                <td class="text-right tabular-nums">{{ $line->amount < 0 ? Labels::money(-$line->amount) : '' }}</td>
                                <td class="text-right tabular-nums text-slate-500">{{ $line->balance_after !== null ? Labels::money($line->balance_after) : '' }}</td>
                                <td class="min-w-56">
                                    @if ($line->status === 'matched')
                                        <span class="font-medium">{{ Labels::of('STATEMENT_SOURCE', $line->matched_what) }}
                                            @if ($line->matched_what === 'receipt')
                                                <a class="link" href="{{ route('receipts.show', $line->matched_source_id) }}">{{ $line->matched_number }}</a>
                                            @elseif ($line->matched_what === 'payment')
                                                <a class="link" href="{{ route('payments.show', $line->matched_source_id) }}">{{ $line->matched_number }}</a>
                                            @else
                                                {{ $line->matched_number ?: $line->entry_number }}
                                            @endif
                                        </span>
                                        <div class="text-xs text-slate-500">{{ Labels::date($line->matched_date) }}, {{ Labels::of('MATCHED_HOW', $line->matched_how) }}@if ($line->reconciled_by_name), {{ $line->reconciled_by_name }}@endif</div>
                                        @if ($line->matched_how !== 'charge')
                                            <button type="button" class="text-xs text-red-700 underline" wire:click="form('undo', '{{ $line->id }}')">{{ __('undo the match') }}</button>
                                        @endif
                                    @elseif ($line->status === 'set_aside')
                                        <span class="text-slate-600">{{ __('Set aside:') }} {{ $line->set_aside_reason }}</span>
                                        <div class="text-xs text-slate-500">{{ $line->set_aside_by_name }}, {{ Labels::time($line->set_aside_at, $tz) }}</div>
                                        <button type="button" class="link text-xs" wire:click="restore('{{ $line->id }}')">{{ __('bring it back') }}</button>
                                    @else
                                        @forelse ($candidates[$line->id] ?? [] as $candidate)
                                            <div class="mb-1 flex flex-wrap items-center gap-x-2" wire:key="c-{{ $line->id }}-{{ $candidate->journal_entry_id }}" data-test="candidate">
                                                <span>{{ Labels::of('BANK_RECORD', $candidate->record_type) }} {{ $candidate->record_number }}, {{ Labels::date($candidate->record_date) }}@if ($candidate->description), {{ $candidate->description }}@endif
                                                    @if ($candidate->reference) <span class="text-slate-500">({{ $candidate->reference }})</span> @endif</span>
                                                <button type="button" class="link" wire:click="match('{{ $line->id }}', '{{ $candidate->journal_entry_id }}')">{{ __('This is it') }}</button>
                                            </div>
                                        @empty
                                            <span class="text-slate-600">{{ $line->amount > 0 ? __('Nothing recorded for this amount. Issue the receipt or record the deposit, then match again.') : __('Nothing recorded for this amount. Record the voucher or the withdrawal, or record it as a charge.') }}</span>
                                        @endforelse
                                        @if ($line->note) <div class="text-xs text-slate-500">{{ __('A match was undone: :reason', ['reason' => $line->note]) }}</div> @endif
                                        <div class="mt-1 flex flex-wrap gap-x-3 text-xs">
                                            @if ($line->amount < 0 && $canPost)
                                                <button type="button" class="link" wire:click="charge('{{ $line->id }}')"
                                                        wire:confirm="{{ __('Record :amount as a charge the bank took? It is posted to the ledger as an expense.', ['amount' => $currency.' '.Labels::money(-$line->amount)]) }}">{{ __('Record as a charge') }}</button>
                                            @endif
                                            <button type="button" class="link" wire:click="form('aside', '{{ $line->id }}')">{{ __('Set aside') }}</button>
                                        </div>
                                    @endif
                                </td>
                            </tr>
                            @if ($open === 'aside:'.$line->id)
                                <tr wire:key="la-{{ $line->id }}" class="bg-slate-50"><td colspan="7">
                                    <form wire:submit="setAside('{{ $line->id }}')" class="flex flex-wrap items-end gap-3 py-2">
                                        <x-input label="Why it is set aside" name="reason" class="min-w-72 flex-1" />
                                        <button type="submit" class="btn">{{ __('Set aside') }}</button>
                                        <button type="button" class="btn-light" wire:click="form('aside', '{{ $line->id }}')">{{ __('Not now') }}</button>
                                    </form>
                                </td></tr>
                            @elseif ($open === 'undo:'.$line->id)
                                <tr wire:key="lu-{{ $line->id }}" class="bg-slate-50"><td colspan="7">
                                    <form wire:submit="undo('{{ $line->id }}')" class="flex flex-wrap items-end gap-3 py-2">
                                        <x-input label="Why the match is undone" name="reason" class="min-w-72 flex-1" />
                                        <button type="submit" class="btn">{{ __('Undo the match') }}</button>
                                        <button type="button" class="btn-light" wire:click="form('undo', '{{ $line->id }}')">{{ __('Not now') }}</button>
                                    </form>
                                </td></tr>
                            @endif
                        @empty
                            <tr><td colspan="7" class="text-slate-600">{{ $show === 'unmatched' ? __('Every line is matched or set aside.') : __('No lines to show.') }}</td></tr>
                        @endforelse
                    </tbody>
                </table>
                <div class="mt-4">{{ $lines->links() }}</div>
            </div>

            <div class="card mb-4 overflow-x-auto">
                <h2 class="h2">{{ __('In the books, not on the statement') }}</h2>
                <p class="hint">{{ __('What the ledger shows for this account, from the first statement line loaded to the last, that no statement line is matched to. A cheque not yet presented is here until the bank pays it.') }}</p>
                <table class="tbl mt-2">
                    <thead><tr><th>{{ __('Date') }}</th><th>{{ __('What') }}</th><th>{{ __('Number') }}</th><th>{{ __('Details') }}</th><th>{{ __('Reference') }}</th>
                        <th class="text-right">{{ __('In') }} ({{ $currency }})</th><th class="text-right">{{ __('Out') }}</th></tr></thead>
                    <tbody>
                        @forelse ($notOnStatement as $record)
                            <tr wire:key="r-{{ $record->journal_entry_id }}" data-test="not-on-statement">
                                <td class="whitespace-nowrap">{{ Labels::date($record->entry_date) }}</td>
                                <td>{{ Labels::statementWhat($record) }}</td>
                                <td class="whitespace-nowrap">
                                    @if ($record->what === 'receipt') <a class="link" href="{{ route('receipts.show', $record->source_id) }}">{{ $record->document_number }}</a>
                                    @elseif ($record->what === 'payment') <a class="link" href="{{ route('payments.show', $record->source_id) }}">{{ $record->document_number }}</a>
                                    @else {{ $record->document_number ?: $record->entry_number }} @endif
                                </td>
                                <td>@if ($record->other_account) {{ $record->money_in !== null ? __('From') : __('To') }} {{ $record->other_account }}@if ($record->detail). {{ $record->detail }}@endif @else {{ $record->detail }} @endif</td>
                                <td class="break-words">{{ $record->reference }}</td>
                                <td class="text-right tabular-nums">{{ $record->money_in !== null ? Labels::money($record->money_in) : '' }}</td>
                                <td class="text-right tabular-nums">{{ $record->money_out !== null ? Labels::money($record->money_out) : '' }}</td>
                            </tr>
                        @empty
                            <tr><td colspan="7" class="text-slate-600">{{ __('Everything recorded for this account in the period is on the statement.') }}</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>

            <div class="grid gap-4 lg:grid-cols-3">
                <div class="card overflow-x-auto lg:col-span-2">
                    <h2 class="h2">{{ __('Statements loaded') }}</h2>
                    <table class="tbl mt-2">
                        <thead><tr><th>{{ __('Loaded') }}</th><th>{{ __('File') }}</th><th>{{ __('Period') }}</th><th class="text-right">{{ __('New lines') }}</th><th class="text-right">{{ __('Matched') }}</th><th class="text-right">{{ __('Not matched') }}</th><th></th></tr></thead>
                        <tbody>
                            @forelse ($loads as $load)
                                <tr wire:key="i-{{ $load->id }}" data-test="load">
                                    <td>{{ Labels::time($load->loaded_at, $tz) }}<div class="text-xs text-slate-500">{{ $load->loaded_by_name }}</div></td>
                                    <td class="max-w-56 break-words">{{ $load->file_name }}</td>
                                    <td class="whitespace-nowrap">{{ __(':from to :to', ['from' => Labels::date($load->period_from), 'to' => Labels::date($load->period_to)]) }}</td>
                                    <td class="text-right tabular-nums">{{ number_format($load->new_line_count) }}</td>
                                    <td class="text-right tabular-nums">{{ number_format($load->matched_now) }}</td>
                                    <td class="text-right tabular-nums">{{ number_format($load->unmatched_now) }}</td>
                                    <td class="text-right">
                                        @if ($load->matched_now == 0)
                                            <button type="button" class="text-xs text-red-700 underline" wire:click="removeLoad('{{ $load->id }}')"
                                                    wire:confirm="{{ __('Remove this statement and its lines? Use this when it was loaded into the wrong account.') }}">{{ __('remove') }}</button>
                                        @endif
                                    </td>
                                </tr>
                            @empty
                                <tr><td colspan="7" class="text-slate-600">{{ __('No statement is loaded for this account yet.') }}</td></tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>

                <form wire:submit="setAsideBefore" class="card space-y-3">
                    <h2 class="h2">{{ __('Lines from before the church started here') }}</h2>
                    <p class="hint">{{ __('A statement often begins before the date of the opening balances. Set aside every unmatched line before a date in one go; each can be brought back.') }}</p>
                    <x-input label="Set aside the lines before" name="asideBefore" type="date" />
                    <x-input label="Reason" name="asideReason" />
                    <button type="submit" class="btn-light">{{ __('Set them aside') }}</button>
                </form>
            </div>
        @endif
    @endif
</div>
