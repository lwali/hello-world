@use('App\Support\Labels')
@use('App\Reports\AuditTrail')
<div>
    <div class="mb-4">
        <h1 class="h1">{{ __('Audit log') }}</h1>
        <p class="hint">{{ __('Every record added, changed or deleted in this church: who did it, when, and for a change what it was before and after. The log is kept by the database itself and nothing in it can be changed.') }}</p>
    </div>

    <div class="card mb-4 grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
        <x-input label="Month" name="month" :options="$months" empty="Choose" live />
        <x-input label="From date" name="from" type="date" live />
        <x-input label="To date" name="to" type="date" live />
        <x-input label="What was done" name="action" :options="$actions" empty="Everything" live />
        <x-input label="Record" name="table" :options="$tables" empty="Every kind of record" live />
        <x-input label="Who" name="user" :options="$users" empty="Everyone" live />
        <x-input label="Find in the record" name="search" placeholder="A name, a number, an amount" live />
        <div class="flex items-end gap-2">
            <a class="btn" href="{{ route('audit.download', ['format' => 'xlsx'] + $query) }}" data-test="excel">{{ __('Download Excel') }}</a>
            <a class="btn-light" href="{{ route('audit.download', ['format' => 'pdf'] + $query) }}" data-test="pdf">{{ __('Download PDF') }}</a>
        </div>
    </div>

    <div class="card overflow-x-auto">
        <table class="tbl">
            <thead>
                <tr><th>{{ __('When') }}</th><th>{{ __('Who') }}</th><th>{{ __('Record') }}</th><th>{{ __('What was done') }}</th><th>{{ __('What changed') }}</th><th></th></tr>
            </thead>
            <tbody>
                @forelse ($lines as $line)
                    @php $what = AuditTrail::what($line); @endphp
                    <tr wire:key="a-{{ $line->id }}" data-test="line">
                        <td class="whitespace-nowrap">{{ Labels::time($line->occurred_at, $tz, 'j M Y H:i:s') }}</td>
                        <td>{{ $line->user_name ?? __('The system') }}</td>
                        <td>{{ AuditTrail::table($line->table_name) }}</td>
                        <td><span class="{{ ['INSERT' => 'badge-green', 'UPDATE' => 'badge-amber', 'DELETE' => 'badge-red'][$line->action] }}">{{ Labels::of('AUDIT_ACTION', $line->action) }}</span></td>
                        <td class="max-w-xl break-words">
                            @foreach (array_slice($what, 0, 6) as $piece) <div>{{ $piece }}</div> @endforeach
                            @if (count($what) > 6) <div class="text-slate-500">{{ __('and :count more', ['count' => count($what) - 6]) }}</div> @endif
                        </td>
                        <td class="text-right"><button type="button" class="link" wire:click="toggle({{ $line->id }})">{{ $openId === $line->id ? __('Close') : __('Whole record') }}</button></td>
                    </tr>
                    @if ($openId === $line->id)
                        @php
                            $old = json_decode((string) $line->old_data, true) ?: [];
                            $new = json_decode((string) $line->new_data, true) ?: [];
                            $changed = array_keys(json_decode((string) $line->changed, true) ?: []);
                        @endphp
                        <tr wire:key="open-{{ $line->id }}" class="bg-slate-50" data-test="whole">
                            <td colspan="6">
                                <p class="mb-2 text-xs text-slate-600">{{ __('Line :id of the log. Record key :key.', ['id' => $line->id, 'key' => $line->row_id ?? '—']) }}
                                    @if ($line->client_ip) {{ __('From address :address.', ['address' => $line->client_ip]) }} @endif</p>
                                <table class="w-full text-xs">
                                    <thead><tr class="text-left text-slate-600"><th class="py-1 pr-3">{{ __('Field') }}</th>
                                        @if ($line->action !== 'INSERT') <th class="py-1 pr-3">{{ __('Before') }}</th> @endif
                                        @if ($line->action !== 'DELETE') <th class="py-1">{{ __('After') }}</th> @endif</tr></thead>
                                    <tbody>
                                        @foreach (array_keys($new + $old) as $field)
                                            <tr @class(['font-semibold' => in_array($field, $changed, true)])>
                                                <td class="py-0.5 pr-3 align-top">{{ $field }}</td>
                                                @if ($line->action !== 'INSERT') <td class="break-all py-0.5 pr-3 align-top">{{ AuditTrail::value($old[$field] ?? null, 300) }}</td> @endif
                                                @if ($line->action !== 'DELETE') <td class="break-all py-0.5 align-top">{{ AuditTrail::value($new[$field] ?? null, 300) }}</td> @endif
                                            </tr>
                                        @endforeach
                                    </tbody>
                                </table>
                            </td>
                        </tr>
                    @endif
                @empty
                    <tr><td colspan="6" class="text-slate-600">{{ __('Nothing in the log for this choice.') }}</td></tr>
                @endforelse
            </tbody>
        </table>
        @if ($more)
            <p class="mt-3"><button type="button" class="btn-light" wire:click="older">{{ __('Show older lines') }}</button></p>
        @endif
    </div>
    <p class="hint mt-2">{{ __('Field names are the database\'s own. A password or a secret is never shown, only that it changed.') }}</p>
</div>
