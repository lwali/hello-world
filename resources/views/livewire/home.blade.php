<div class="rounded-lg bg-white p-6 shadow">
    <h1 class="text-xl font-semibold">Welcome, {{ auth()->user()->full_name }}</h1>

    @if ($hasChurch)
        <p class="mt-3 text-slate-700">
            @if ($roles)
                Your {{ count($roles) === 1 ? 'role' : 'roles' }} in this church: <strong>{{ implode(', ', $roles) }}</strong>.
            @else
                You have no role in this church yet. Ask its Administrator to give you one.
            @endif
        </p>
        <p class="mt-3 text-slate-700">The menu shows what your role allows. Screens marked with a phase are not built yet.</p>
    @else
        <p class="mt-3 text-slate-700">You are signed in as a platform admin and are not working in a church.</p>
        <p class="mt-3"><a class="link" href="{{ route('platform.churches') }}">Churches and subscriptions</a></p>
    @endif
</div>
