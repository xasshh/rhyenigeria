<x-layouts.app title="Home">
    <p class="text-sm text-neutral-500">{{ $user->state?->name ? $user->state->name.' State' : '' }}</p>
    <h1 class="font-display text-2xl font-bold tracking-tight sm:text-[28px]">Hello, {{ $user->firstName() }}</h1>

    <div class="mt-5 grid gap-4 lg:grid-cols-2">
        {{-- Election countdown --}}
        <section class="overflow-hidden rounded-2xl bg-gradient-to-br from-brand-dark to-brand p-5 text-white">
            <p class="text-xs font-semibold tracking-[0.14em] text-white/75 uppercase">{{ $electionLabel }}</p>
            @php($left = \App\Support\Countdown::parts($electionDate))
            <div x-data="countdown(@js($electionDate->toIso8601String()), @js($left))" class="mt-3">
                <div class="grid grid-cols-4 gap-2 text-center" x-show="!done" @if ($left['done']) hidden @endif>
                    @foreach (['totalDays' => 'Days', 'hours' => 'Hours', 'minutes' => 'Mins', 'seconds' => 'Secs'] as $unit => $label)
                        <div class="rounded-xl bg-white/12 py-2.5">
                            <p class="text-2xl font-bold tabular-nums sm:text-3xl" x-text="{{ $unit === 'totalDays' ? 'totalDays' : 'pad('.$unit.')' }}">{{ $unit === 'totalDays' ? $left[$unit] : str_pad((string) $left[$unit], 2, '0', STR_PAD_LEFT) }}</p>
                            <p class="text-[11px] text-white/75">{{ $label }}</p>
                        </div>
                    @endforeach
                </div>
                <p class="text-xl font-bold" x-show="done" @unless ($left['done']) x-cloak @endunless>Today is Election Day: go and vote.</p>
                <p class="mt-3 text-sm text-white/85">{{ $electionDate->setTimezone(config('membership.timezone'))->format('l j F Y') }}</p>
            </div>
        </section>

        {{-- Next event --}}
        <section class="panel p-5">
            <p class="text-xs font-semibold tracking-[0.14em] text-neutral-500 uppercase">Next event</p>
            @if ($nextEvent)
                <h2 class="mt-2 font-display text-lg font-bold">{{ $nextEvent->title }}</h2>
                <p class="mt-1 flex items-center gap-1.5 text-sm text-neutral-600"><x-icon name="calendar" class="h-4 w-4" /> {{ $nextEvent->starts_at->setTimezone(config('membership.timezone'))->format('D j M, g:ia') }}</p>
                @if ($nextEvent->venue)<p class="mt-0.5 flex items-center gap-1.5 text-sm text-neutral-600"><x-icon name="pin" class="h-4 w-4" /> {{ $nextEvent->venue }}</p>@endif
                <div x-data="countdown(@js($nextEvent->starts_at->toIso8601String()))" class="mt-3 inline-flex rounded-lg bg-accent/15 px-3 py-1.5 text-sm font-semibold text-[#7a5b00]">
                    <span x-show="!done">Starts in <span x-text="days ? days + 'd ' + hours + 'h' : hours + 'h ' + pad(minutes) + 'm'"></span></span>
                    <span x-show="done">Happening now</span>
                </div>
            @else
                <p class="mt-2 text-neutral-600">No upcoming events yet. We'll post them here.</p>
            @endif
            <a href="{{ route('membership.events') }}" class="mt-4 inline-flex items-center gap-1 text-sm font-semibold text-brand">Calendar, events & news <x-icon name="arrow-right" class="h-4 w-4" /></a>
        </section>
    </div>

    {{-- State WhatsApp group (the link is only ever shown to signed-in members). --}}
    <section id="whatsapp" class="mt-4 scroll-mt-24 rounded-2xl border border-[#25d366]/40 bg-[#25d366]/10 p-5">
        <div class="flex flex-wrap items-center gap-4">
            @if ($user->state?->coordinatorPhotoUrl())
                <img src="{{ $user->state->coordinatorPhotoUrl() }}" alt="" class="h-14 w-14 shrink-0 rounded-xl object-cover object-top">
            @else
                <span class="flex h-14 w-14 shrink-0 items-center justify-center rounded-xl bg-white text-[#128c4a]"><x-icon name="whatsapp" class="h-7 w-7" /></span>
            @endif
            <div class="min-w-0 flex-1">
                <h2 class="font-display font-bold">{{ $user->state?->name }} WhatsApp group</h2>
                <p class="text-sm text-neutral-700">
                    @if ($user->state?->whatsapp_group_url)
                        Chat with members in your state{{ $user->state->coordinator_name ? ' and your coordinator, '.$user->state->coordinator_name : '' }}.
                    @else
                        Your state's group is being set up. The link will appear here when it is ready.
                    @endif
                </p>
            </div>
            @if ($user->state?->whatsapp_group_url)
                <a href="{{ $user->state->whatsapp_group_url }}" target="_blank" rel="noopener" class="btn w-full bg-[#25d366] font-bold text-white hover:bg-[#1fb457] sm:w-auto"><x-icon name="whatsapp" class="h-5 w-5" /> Join the group</a>
            @endif
        </div>
    </section>

    @unless ($profile->hasPinnedLocation())
        <div class="mt-4">@include('membership.partials.location-pin', ['profile' => $profile, 'prompt' => true])</div>
    @endunless

    @if ($profile->needsVin())
        <a href="{{ route('membership.card') }}#voter" class="mt-4 flex items-center gap-3 rounded-2xl border border-accent/40 bg-accent/10 p-4 text-sm text-[#7a5b00]">
            <x-icon name="alert" /> <span class="flex-1">Add your VIN under <strong>My card</strong> so it counts.</span> <x-icon name="arrow-right" class="h-4 w-4" />
        </a>
    @endif

    {{-- Canvassing. Where members cannot apply (agents are added by coordinators), only approved or pending agents see this. --}}
    @if (site_feature('agent_signup') || in_array($profile->canvasser_status?->value, ['approved', 'pending'], true))
    <section id="canvass" class="panel mt-4 scroll-mt-24 p-5">
        @switch($profile->canvasser_status?->value)
            @case('approved')
                <div class="flex items-center gap-3"><span class="badge bg-brand text-white">{{ site_term('Canvasser') }}</span><h2 class="font-display font-bold">You're an approved {{ site_term('canvasser') }}</h2></div>
                <p class="mt-2 text-sm text-neutral-600">When you go out, open <strong>Field work</strong> and press <strong>Start shift</strong>. Keep that page open while you work: log your door-to-door visits and events, and register people you meet. Press <strong>End shift</strong> when you finish.</p>
                <a href="{{ route('membership.field.show') }}" class="btn-primary btn-sm mt-3"><x-icon name="pin" class="h-4 w-4" /> Go to Field work</a>
                @break
            @case('pending')
                <div class="flex items-center gap-3"><span class="badge bg-accent/20 text-[#7a5b00]">Pending</span><h2 class="font-display font-bold">{{ site_term('Canvasser') }} application received</h2></div>
                <p class="mt-2 text-sm text-neutral-600">Your state coordinator is reviewing it.</p>
                @break
            @default
                <div x-data="{ open: {{ $errors->has('canvasser_roles') || $errors->has('whatsapp_phone') ? 'true' : 'false' }} }">
                    <h2 class="font-display font-bold">Want to do more? Become a {{ site_term('canvasser') }}</h2>
                    @if ($profile->canvasser_status?->value === 'rejected')
                        <p class="mt-1 text-sm text-neutral-600">Your last application was not approved{{ $profile->canvasser_review_note ? ': “'.$profile->canvasser_review_note.'”' : '.' }} You can apply again.</p>
                    @else
                        <p class="mt-1 text-sm text-neutral-600">Work with your ward team. Your state coordinator reviews every application.</p>
                    @endif
                    <button type="button" class="btn-secondary btn-sm mt-3" x-show="!open" x-on:click="open = true">Apply now</button>
                    <form method="POST" action="{{ route('membership.canvasser.apply') }}" class="mt-4 space-y-4" x-show="open" x-cloak>
                        @csrf
                        @unless (config('site.canvasser_roles'))
                        <fieldset>
                            <legend class="label">How would you like to help?</legend>
                            <div class="flex flex-wrap gap-2">
                                @foreach ($canvasserRoles as $role)
                                    <label class="chip group"><input type="checkbox" name="canvasser_roles[]" value="{{ $role->value }}" class="sr-only" @checked(in_array($role->value, old('canvasser_roles', [])))> <x-icon name="check" class="hidden h-4 w-4 group-has-[:checked]:block" /> {{ $role->label() }}</label>
                                @endforeach
                            </div>
                            @error('canvasser_roles')<p class="error">{{ $message }}</p>@enderror
                        </fieldset>
                        @endunless
                        <div class="max-w-sm">
                            <label class="label" for="whatsapp_phone">WhatsApp number</label>
                            <input id="whatsapp_phone" name="whatsapp_phone" type="tel" class="field" value="{{ old('whatsapp_phone') }}" placeholder="Leave blank to use {{ \App\Support\NigerianPhone::format($user->phone) }}">
                            @error('whatsapp_phone')<p class="error">{{ $message }}</p>@enderror
                        </div>
                        <button class="btn-primary">Send application</button>
                    </form>
                </div>
        @endswitch
    </section>
    @endif

    {{-- Updates --}}
    <section class="mt-6">
        <div class="flex items-baseline justify-between">
            <h2 class="font-display text-lg font-bold">Latest updates</h2>
            <a href="{{ route('membership.events') }}" class="text-sm font-semibold text-brand">See all</a>
        </div>
        <div class="mt-3 space-y-3">
            @forelse ($news as $post)
                @include('partials.news-item', ['post' => $post])
            @empty
                <p class="panel p-5 text-sm text-neutral-600">No updates yet.</p>
            @endforelse
        </div>
    </section>
</x-layouts.app>
