@use('App\Reports\Table')
{{-- The tables of a report (App\Reports\Document), as the Excel file and the PDF also hold them. --}}
@foreach ($document->tables as $index => $table)
    <div class="card mb-4 overflow-x-auto" data-test="table-{{ $index }}">
        @if ($table->heading !== '') <h2 class="h2 mb-2">{{ $table->heading }}</h2> @endif
        <table class="tbl">
            <thead>
                <tr>
                    @foreach ($table->columns as $column)
                        <th @class(['text-right' => in_array($column['type'], [Table::MONEY, Table::NUMBER], true), 'whitespace-nowrap' => $column['type'] !== Table::TEXT])>{{ $column['label'] }}</th>
                    @endforeach
                </tr>
            </thead>
            <tbody>
                @php
                    $limit = $shown ?? PHP_INT_MAX;
                    $plain = 0;
                @endphp
                @foreach ($table->rows as $row)
                    @if ($row['style'] === 'section')
                        <tr class="bg-slate-50"><td colspan="{{ count($table->columns) }}" class="font-semibold">{{ $row['cells'][0] ?? '' }}</td></tr>
                    @elseif ($row['style'] === 'total' || $plain++ < $limit)
                        <tr @class(['font-semibold' => $row['style'] === 'total'])>
                            @foreach ($table->columns as $at => $column)
                                <td @class(['text-right tabular-nums whitespace-nowrap' => in_array($column['type'], [Table::MONEY, Table::NUMBER], true), 'whitespace-nowrap' => $column['type'] === Table::DATE])>{{ Table::show($row['cells'][$at] ?? '', $column['type']) }}</td>
                            @endforeach
                        </tr>
                    @endif
                @endforeach
                @if ($plain === 0 && collect($table->rows)->where('style', null)->isEmpty())
                    <tr><td colspan="{{ count($table->columns) }}" class="text-slate-600">{{ __('Nothing in this period.') }}</td></tr>
                @endif
            </tbody>
        </table>
        @if ($plain > $limit)
            <p class="hint mt-2" data-test="more">{{ __('The first :shown of :count lines are shown here. The Excel file and the PDF hold all of them.', ['shown' => number_format($limit), 'count' => number_format($plain)]) }}</p>
        @endif
        @if ($table->note) <p class="hint mt-2">{{ $table->note }}</p> @endif
    </div>
@endforeach
@foreach ($document->notes as $note)
    <p class="hint mb-1">{{ $note }}</p>
@endforeach
