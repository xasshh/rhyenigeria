{{-- Report on one coordinator or polling unit agent. $r from PersonReportController::report(). --}}
<x-layouts.app :title="$r['name']">
    <a href="{{ url()->previous() !== url()->current() ? url()->previous() : staff_route('dashboard') }}" class="inline-flex items-center gap-1 text-sm font-medium text-brand"><x-icon name="arrow-left" class="h-4 w-4" /> Back</a>
    <p class="mt-2 text-sm text-neutral-500">{{ $r['role'] }}</p>
    <h1 class="font-display text-2xl font-bold tracking-tight sm:text-[28px]">{{ $r['name'] }}</h1>
    <p class="mt-1 text-sm text-neutral-600">{{ collect([$r['area'], $r['phone_display']])->filter()->implode(' · ') }} · joined {{ $r['joined'] }}</p>

    <div class="mt-4 flex flex-wrap gap-2">
        @if ($r['phone'])<a href="tel:{{ $r['phone'] }}" class="btn-primary btn-sm">Call</a>@endif
        <a href="{{ staff_route('command') }}?report={{ $r['id'] }}" class="btn-ghost btn-sm"><x-icon name="map" class="h-4 w-4" /> Show their route on the command centre map</a>
    </div>

    <div class="mt-5 grid grid-cols-2 gap-3 lg:grid-cols-4">
        <div class="panel p-4"><p class="text-xs font-semibold uppercase tracking-wide text-neutral-500">Last signed in</p><p class="mt-1 font-semibold">{{ $r['last_login'] ?? 'Not since this was added' }}</p>@if ($r['login_location'])<p class="mt-1 text-sm text-brand">📍 {{ $r['login_location']['place'] }}{{ $r['login_location']['latest'] ? '' : ' (an earlier sign-in)' }}</p>@elseif ($r['last_login'])<p class="mt-1 text-xs text-neutral-500">Location not shared</p>@endif</div>
        <div class="panel p-4"><p class="text-xs font-semibold uppercase tracking-wide text-neutral-500">Last seen on the map</p><p class="mt-1 font-semibold">{{ $r['tracking']['last_seen'] ? $r['tracking']['last_seen'].($r['tracking']['last_seen_ward'] ? ' · '.$r['tracking']['last_seen_ward'] : '') : 'Never shared location' }}</p></div>
        <div class="panel p-4"><p class="text-xs font-semibold uppercase tracking-wide text-neutral-500">People registered</p><p class="font-display mt-1 text-2xl font-bold">{{ number_format($r['registered']['total']) }}</p><p class="text-xs text-neutral-500">{{ $r['registered']['today'] }} today · {{ $r['registered']['last_7_days'] }} this week</p></div>
        <div class="panel p-4"><p class="text-xs font-semibold uppercase tracking-wide text-neutral-500">Engaged (30 days)</p><p class="font-display mt-1 text-2xl font-bold">{{ number_format($r['engaged']['activities']) }}</p><p class="text-xs text-neutral-500">{{ number_format($r['engaged']['households']) }} households</p></div>
    </div>

    <p class="mt-3 text-sm text-neutral-600">
        @if ($r['tracking']['on_shift'])<span class="font-semibold text-brand">● On shift now. </span>@endif
        {{ $r['tracking']['shifts'] }} {{ str('shift')->plural($r['tracking']['shifts']) }}, {{ $r['tracking']['hours'] }} hours in the last 30 days.
        @unless ($r['tracking']['consented']) They have not turned on location sharing in Field work yet. @endunless
    </p>

    <div class="mt-4 grid gap-4 lg:grid-cols-3">
        <section class="panel p-5">
            <h2 class="font-display font-bold">Places they have been (30 days)</h2>
            <ul class="mt-3 divide-y divide-neutral-100 text-sm">
                @forelse ($r['places'] as $p)
                    <li class="flex justify-between gap-3 py-2"><span>{{ $p['place'] }}</span><span class="shrink-0 text-xs text-neutral-500">{{ $p['days'] }} {{ str('day')->plural($p['days']) }} · last {{ $p['last'] }}</span></li>
                @empty
                    <li class="py-2 text-neutral-500">No movement recorded yet. This fills in once they start a shift in Field work.</li>
                @endforelse
            </ul>
            @if ($r['days'])
                <h3 class="mt-4 text-sm font-semibold">Days out</h3>
                <ul class="mt-1 text-sm text-neutral-600">
                    @foreach ($r['days'] as $d)<li>{{ $d['label'] }}: {{ $d['from'] }} – {{ $d['to'] }}</li>@endforeach
                </ul>
            @endif
        </section>
        <section class="panel p-5">
            <h2 class="font-display font-bold">People they registered</h2>
            <ul class="mt-3 divide-y divide-neutral-100 text-sm">
                @forelse ($r['registered']['recent'] as $m)
                    <li class="flex justify-between gap-3 py-2"><span>{{ $m['name'] }}{{ $m['ward'] ? ' · '.$m['ward'] : '' }}</span><span class="shrink-0 text-xs text-neutral-500">{{ $m['when'] }}</span></li>
                @empty
                    <li class="py-2 text-neutral-500">Nobody registered by them yet.</li>
                @endforelse
            </ul>
        </section>
        <section class="panel p-5">
            <h2 class="font-display font-bold">Engagement logged</h2>
            @if ($r['engaged']['by_kind']->isNotEmpty())
                <p class="mt-1 text-xs text-neutral-500">{{ $r['engaged']['by_kind']->map(fn ($k) => $k['label'].': '.$k['count'])->implode(' · ') }}</p>
            @endif
            <ul class="mt-3 divide-y divide-neutral-100 text-sm">
                @forelse ($r['engaged']['recent'] as $a)
                    <li class="py-2">
                        <p class="flex justify-between gap-3"><span>{{ $a['label'] }}{{ $a['households'] ? ' · '.$a['households'].' households' : '' }}</span><span class="shrink-0 text-xs text-neutral-500">{{ $a['when'] }}</span></p>
                        @if ($a['ward'] || $a['note'])<p class="text-xs text-neutral-500">{{ collect([$a['ward'], $a['note']])->filter()->implode(' · ') }}</p>@endif
                    </li>
                @empty
                    <li class="py-2 text-neutral-500">No door-to-door visits, events or reports logged yet.</li>
                @endforelse
            </ul>
        </section>
    </div>
</x-layouts.app>
