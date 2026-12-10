@use('App\Support\Labels')
{{-- What an expense request is for: its description, its lines, the department and who is to be paid. --}}
{{ $r->description }}
<div class="text-xs text-slate-500">
    @foreach ($linesOf[$r->request_id] ?? [] as $line)
        {{ __($line->category) }}@if ($line->description) ({{ $line->description }})@endif {{ Labels::money($line->amount) }}@if (! $loop->last); @endif
    @endforeach
</div>
@if ($r->department || $r->payee_name || $r->needed_by)
    <div class="text-xs text-slate-500">
        @if ($r->department) {{ $r->department }}. @endif
        @if ($r->payee_name) {{ __('To be paid to :name.', ['name' => $r->payee_name]) }} @endif
        @if ($r->needed_by) {{ __('Needed by :date.', ['date' => Labels::day($r->needed_by)]) }} @endif
    </div>
@endif
