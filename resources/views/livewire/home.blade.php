<div class="rounded-lg bg-white p-6 shadow">
    <h1 class="text-xl font-semibold">{{ __('Welcome, :name', ['name' => auth()->user()->full_name]) }}</h1>

    @if ($hasChurch)
        <p class="mt-3 text-slate-700">
            @if ($roles)
                {{ trans_choice('Your role in this church:|Your roles in this church:', count($roles)) }} <strong>{{ implode(', ', array_map('__', $roles)) }}</strong>.
            @else
                {{ __('You have no role in this church yet. Ask its Administrator to give you one.') }}
            @endif
        </p>
        <p class="mt-3 text-slate-700">{{ __('The menu shows what your role allows. Screens marked with a phase are not built yet.') }}</p>
    @elseif (auth()->user()->is_platform_admin)
        <p class="mt-3 text-slate-700">{{ __('You are signed in as a platform admin and are not working in a church.') }}</p>
        <p class="mt-3"><a class="link" href="{{ route('platform.churches') }}">{{ __('Churches and subscriptions') }}</a></p>
    @else
        <p class="mt-3 text-slate-700">{{ __('You are signed in as a conference user. You read the conference\'s reports across its churches and are not working in a church.') }}</p>
    @endif
    @if ($conferences)
        <p class="mt-3" data-test="home-conference"><a class="link" href="{{ route('conference.index') }}">{{ __('Conference reports') }}</a>: {{ implode(', ', $conferences) }}</p>
    @endif
</div>
