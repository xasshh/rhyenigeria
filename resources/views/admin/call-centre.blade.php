@php
    $scopeLabel = $scope;
@endphp
<x-layouts.base title="Call Centre" noindex>
    <x-slot:head>
        <meta name="theme-color" content="#030b07">
        @include('admin.partials.cc-styles')
    </x-slot:head>

    <div id="cc-root" class="cc fixed inset-0 overflow-x-hidden overflow-y-auto">
        <div class="cc-grid pointer-events-none fixed inset-0" aria-hidden="true"></div>

        <div class="relative z-10 mx-auto max-w-[1500px] px-4 pb-16 sm:px-6">
            <header class="flex flex-wrap items-center justify-between gap-4 border-b border-[var(--line)] py-4">
                <div class="flex items-center gap-4">
                    <span class="shrink-0 rounded-lg bg-white p-1.5 shadow-[0_0_24px_rgba(46,229,157,.35)]"><img src="{{ asset(config('site.logo.0')) }}" alt="" class="h-9 w-auto sm:h-11" width="{{ config('site.logo.1') }}" height="{{ config('site.logo.2') }}"></span>
                    <div>
                        <p class="cc-label">{{ config('site.name') }} · {{ $scopeLabel }}</p>
                        <h1 class="font-headline text-lg leading-tight font-extrabold tracking-[0.06em] text-white uppercase sm:text-2xl sm:tracking-[0.08em]">Call Centre</h1>
                    </div>
                </div>
                <div class="cc-mono flex flex-wrap items-center gap-2 text-xs sm:text-sm">
                    <a href="{{ staff_route('command') }}" class="rounded-full border border-[var(--glow)] bg-[var(--glow)]/15 px-3 py-1 font-bold text-white hover:bg-[var(--glow)]/25">← Command centre</a>
                    <a href="{{ auth()->user()->homeRoute() }}" class="rounded-full border border-[var(--line)] px-3 py-1 text-[var(--dim)] hover:text-white">Exit</a>
                </div>
            </header>

            {{-- Phone line (Africa's Talking) --}}
            <section id="phone-line" class="cc-panel mt-3 scroll-mt-4 p-5" aria-label="Phone line" x-data="phoneLine(@js($line))" @cc-ring.window="ring($event.detail.payload, $event.detail.name)" @cc-dial.window="dialled($event.detail.payload)">
                {{-- Someone is ringing the line right now --}}
                <template x-teleport="#cc-root">
                    <div x-show="live.length" x-cloak x-transition class="fixed inset-x-3 top-3 z-50 mx-auto max-w-xl rounded-xl border border-[var(--red)] bg-[#1a0507]/95 p-4 shadow-[0_0_40px_rgba(255,77,94,.45)] backdrop-blur" role="alert">
                    <template x-for="c in live" :key="c.id">
                        <div class="flex items-center gap-3">
                            <span class="relative flex h-10 w-10 shrink-0 items-center justify-center rounded-full bg-[var(--red)] text-lg text-white"><span class="absolute inset-0 animate-ping rounded-full bg-[var(--red)]/60"></span>☎</span>
                            <div class="min-w-0">
                                <p class="cc-mono text-[11px] font-bold tracking-[0.2em] text-[var(--red)] uppercase" x-text="c.status === 'connected' ? 'On the line now' : 'Incoming call'"></p>
                                <p class="truncate font-semibold text-white" x-text="c.name || 'Unknown caller'"></p>
                                <p class="cc-mono truncate text-xs text-[var(--text)]" x-text="c.phone_display + (c.area ? ' · ' + c.area : '')"></p>
                            </div>
                        </div>
                    </template>
                </div>
                </template>

                <div x-show="pending" x-cloak x-transition class="mb-4 flex flex-wrap items-center justify-between gap-3 rounded-xl border border-[var(--glow)] bg-[var(--glow)]/10 p-4">
                    <p class="text-sm text-white">Ready to call <span class="font-bold" x-text="pending?.name"></span><span class="text-[var(--dim)]" x-show="enabled && soft === 'off'"> · start headset calling first to ring from this computer, or call now to ring the command centre phone</span></p>
                    <div class="flex w-full gap-2 sm:w-auto">
                        <button type="button" @click="callPending()" :disabled="busy" class="cc-mono flex-1 rounded-lg bg-[var(--glow)] px-4 py-2 text-sm font-bold text-[#04140c] hover:brightness-110 disabled:opacity-50 sm:flex-none">☎ Call now</button>
                        <button type="button" @click="pending = null" class="cc-mono rounded-lg border border-[var(--line)] px-3 py-2 text-xs text-[var(--dim)] hover:text-white">Cancel</button>
                    </div>
                </div>

                <div class="flex flex-wrap items-start justify-between gap-3">
                    <div>
                        <p class="cc-label">☏ Phone line <span x-show="waiting" x-cloak class="ml-2 rounded bg-[var(--amber)]/20 px-1.5 py-0.5 text-[var(--amber)]" x-text="waiting + ' to follow up'"></span></p>
                        @if ($line['enabled'])
                            <p class="mt-1 text-xs text-[var(--dim)]">Campaign number <span class="cc-mono text-[var(--glow)]">{{ $line['number'] }}</span>. With headset calling on, Call rings the person straight from this computer. Otherwise the command centre phone <span class="cc-mono text-[var(--glow)]">{{ $line['deskPhone'] ?? '' }}</span> rings first — pick it up and you are connected. Calls to the campaign number ring here and on that phone. Every call is recorded.</p>
                        @else
                            <p class="mt-1 text-xs text-[var(--amber)]">The campaign phone line is not connected yet. Until it is, Call uses your own phone and the call is logged here, so mark how it went when you hang up. When the hotline phone rings, log the call with <span class="text-[var(--glow)]">+ Log incoming call</span>.</p>
                        @endif
                    </div>
                    @unless ($line['enabled'])<button type="button" @click="logOpen = !logOpen" class="cc-mono w-full shrink-0 rounded-lg border border-[var(--glow)]/50 px-3 py-2 text-xs font-bold text-[var(--glow)] hover:bg-[var(--glow)]/10 sm:w-auto" :aria-expanded="logOpen">+ Log incoming call</button>@endunless
                </div>

                @if ($line['enabled'])
                    {{-- Headset calling: this computer makes and takes calls on the campaign number --}}
                    <div class="mt-4 rounded-xl border p-4" :class="soft === 'off' ? 'border-[var(--line)] bg-black/25' : 'border-[var(--glow)]/60 bg-[var(--glow)]/5'">
                        <div x-show="soft === 'off'" class="flex flex-wrap items-center justify-between gap-3">
                            <p class="text-sm text-[var(--text)]">🎧 <span class="font-semibold text-white">Call from this computer.</span> Plug in a headset, press Start, then press <span class="text-[var(--glow)]">Call</span> next to anyone. Calls to the campaign number will ring here too.</p>
                            <button type="button" @click="startSoftphone()" class="cc-mono w-full shrink-0 rounded-lg bg-[var(--glow)] px-4 py-2.5 text-sm font-bold text-[#04140c] hover:brightness-110 sm:w-auto">▶ Start taking calls</button>
                        </div>
                        <p x-show="soft === 'starting'" x-cloak class="cc-mono text-sm text-[var(--glow)]">Connecting… if the browser asks to use the microphone, press Allow.</p>
                        <div x-show="soft === 'ready'" x-cloak class="flex flex-wrap items-center justify-between gap-3">
                            <p class="flex items-center gap-2 text-sm text-white"><span class="relative flex h-3 w-3"><span class="absolute inline-flex h-full w-full animate-ping rounded-full bg-[var(--glow)] opacity-60"></span><span class="relative inline-flex h-3 w-3 rounded-full bg-[var(--glow)]"></span></span> <span><span class="font-semibold">Ready.</span> Press Call next to anyone. Keep this page open so incoming calls ring here.</span></p>
                            <button type="button" @click="stopSoftphone()" class="cc-mono shrink-0 rounded-lg border border-[var(--line)] px-3 py-1.5 text-xs text-[var(--dim)] hover:text-white">Stop</button>
                        </div>
                        <div x-show="soft === 'calling' || soft === 'oncall'" x-cloak class="flex flex-wrap items-center justify-between gap-3">
                            <div class="min-w-0">
                                <p class="cc-mono text-[11px] font-bold tracking-[0.2em] uppercase" :class="soft === 'oncall' ? 'text-[var(--glow)]' : 'text-[var(--amber)]'" x-text="soft === 'oncall' ? 'On call · ' + duration(talkSeconds || 1) : 'Ringing…'"></p>
                                <p class="truncate font-semibold text-white" x-text="softWho || incomingName"></p>
                            </div>
                            <div class="flex w-full gap-2 sm:w-auto">
                                <button type="button" x-show="soft === 'oncall'" @click="toggleMute()" class="cc-mono flex-1 rounded-lg border px-4 py-2.5 text-sm font-bold sm:flex-none" :class="muted ? 'border-[var(--amber)] bg-[var(--amber)]/20 text-[var(--amber)]' : 'border-[var(--line)] text-white'" x-text="muted ? '🔇 Unmute' : '🎙 Mute'"></button>
                                <button type="button" @click="hangUp()" class="cc-mono flex-1 rounded-lg bg-[var(--red)] px-5 py-2.5 text-sm font-bold text-white hover:brightness-110 sm:flex-none">✕ Hang up</button>
                            </div>
                        </div>
                        <p x-show="softError" x-cloak x-text="softError" class="cc-mono mt-2 text-sm text-[var(--red)]"></p>
                    </div>

                    {{-- A call is ringing on this computer --}}
                    <template x-teleport="#cc-root">
                        <div x-show="soft === 'incoming'" x-cloak x-transition class="fixed inset-x-3 bottom-4 z-50 mx-auto max-w-md rounded-2xl border border-[var(--glow)] bg-[#03140c]/95 p-5 shadow-[0_0_50px_rgba(0,255,156,.35)] backdrop-blur" role="alertdialog" aria-label="Incoming call">
                            <p class="cc-mono text-[11px] font-bold tracking-[0.2em] text-[var(--glow)] uppercase">☎ Incoming call</p>
                            <p class="mt-1 truncate text-lg font-semibold text-white" x-text="incomingName"></p>
                            <div class="mt-4 grid grid-cols-2 gap-3">
                                <button type="button" @click="answer()" class="cc-mono rounded-xl bg-[var(--glow)] py-3 text-base font-bold text-[#04140c] hover:brightness-110">✓ Answer</button>
                                <button type="button" @click="hangUp()" class="cc-mono rounded-xl bg-[var(--red)] py-3 text-base font-bold text-white hover:brightness-110">✕ Decline</button>
                            </div>
                        </div>
                    </template>
                @endif

                <form x-show="logOpen" x-cloak x-transition @submit.prevent="logIncoming()" class="mt-4 grid gap-3 rounded-xl border border-[var(--line)] bg-black/25 p-4 sm:grid-cols-[12rem_auto_1fr_auto] sm:items-end">
                    <label class="cc-mono flex flex-col gap-1 text-[11px] tracking-wider text-[var(--dim)] uppercase">
                        Caller's number
                        <input type="tel" x-model="log.phone" required placeholder="0803 000 0000" class="rounded-lg border border-[var(--line)] bg-black/40 px-3 py-2 text-sm tracking-normal text-[var(--text)] normal-case placeholder:text-[var(--dim)] focus:border-[var(--glow)] focus:outline-none">
                    </label>
                    <div class="cc-mono flex gap-1 text-xs" role="radiogroup" aria-label="Was the call answered?">
                        <button type="button" @click="log.answered = true" :class="log.answered ? 'border-[var(--glow)] bg-[var(--glow)]/15 text-white' : 'border-[var(--line)] text-[var(--dim)]'" class="flex-1 rounded-lg border px-3 py-2" :aria-checked="log.answered" role="radio">Answered</button>
                        <button type="button" @click="log.answered = false" :class="!log.answered ? 'border-[var(--amber)] bg-[var(--amber)]/15 text-white' : 'border-[var(--line)] text-[var(--dim)]'" class="flex-1 rounded-lg border px-3 py-2" :aria-checked="!log.answered" role="radio">Missed</button>
                    </div>
                    <label class="cc-mono flex flex-col gap-1 text-[11px] tracking-wider text-[var(--dim)] uppercase">
                        What it was about (optional)
                        <input type="text" x-model="log.note" maxlength="255" placeholder="e.g. Agents in Zaria need materials" class="rounded-lg border border-[var(--line)] bg-black/40 px-3 py-2 text-sm tracking-normal text-[var(--text)] normal-case placeholder:text-[var(--dim)] focus:border-[var(--glow)] focus:outline-none">
                    </label>
                    <button type="submit" class="cc-mono rounded-lg bg-[var(--glow)] px-4 py-2 text-xs font-bold text-[#04140c] hover:brightness-110">Save</button>
                    <p x-show="logError" x-text="logError" class="cc-mono text-sm text-[var(--red)] sm:col-span-4"></p>
                </form>

                <p x-show="notice" x-cloak x-transition class="cc-mono mt-3 rounded-lg border px-3 py-2 text-sm" :class="noticeError ? 'border-[var(--red)]/60 text-[var(--red)]' : 'border-[var(--glow)]/50 text-[var(--glow)]'" x-text="notice" role="status"></p>

                <ul class="mt-4 divide-y divide-[var(--line)] text-sm">
                    <template x-for="c in calls" :key="c.id">
                        <li class="flex flex-wrap items-center gap-x-3 gap-y-2 py-2.5">
                            <span class="cc-mono w-5 shrink-0 text-center text-base" :class="c.direction === 'inbound' ? 'text-[var(--amber)]' : 'text-[var(--glow)]'" :title="c.direction === 'inbound' ? 'Called us' : 'We called'" x-text="c.direction === 'inbound' ? '↙' : '↗'"></span>
                            <div class="min-w-0 flex-1">
                                <p class="truncate"><span class="font-semibold text-white" x-text="c.name || c.phone_display"></span> <span class="text-[var(--dim)]" x-show="c.name" x-text="'· ' + c.phone_display"></span></p>
                                <p class="cc-mono truncate text-[11px] text-[var(--dim)]">
                                    <span x-text="(c.day ? c.day + ' ' : '') + c.time"></span><span x-show="c.area" x-text="' · ' + c.area"></span><span x-show="c.operator" x-text="' · by ' + c.operator"></span><span x-show="c.duration" x-text="' · ' + duration(c.duration)"></span><span x-show="c.channel === 'phone'"> · own phone</span>
                                </p>
                                <p x-show="c.note" class="mt-0.5 text-xs text-[var(--text)]" x-text="c.note"></p>
                            </div>
                            <span class="cc-mono shrink-0 rounded px-2 py-0.5 text-[10px] font-bold tracking-wider uppercase" :class="statusClass(c)" x-text="statusLabel(c)"></span>
                            {{-- An own-phone call: how did it go? --}}
                            <div class="cc-mono grid w-full grid-cols-2 gap-1.5 text-[11px] sm:flex sm:w-auto" x-show="c.status === 'dialled'">
                                <button type="button" @click="setOutcome(c, 'reached')" class="rounded-lg bg-[var(--glow)] px-2.5 py-1.5 font-bold text-[#04140c] hover:brightness-110">Reached</button>
                                <button type="button" @click="setOutcome(c, 'no_answer')" class="rounded-lg border border-[var(--line)] px-2.5 py-1.5 text-[var(--text)] hover:border-[var(--amber)]">No answer</button>
                                <button type="button" @click="setOutcome(c, 'wrong_number')" class="rounded-lg border border-[var(--line)] px-2.5 py-1.5 text-[var(--text)] hover:border-[var(--red)]">Wrong number</button>
                                <button type="button" @click="setOutcome(c, 'call_later')" class="rounded-lg border border-[var(--line)] px-2.5 py-1.5 text-[var(--text)] hover:border-[var(--amber)]">Call later</button>
                            </div>
                            {{-- An answered call: how did the person feel, and what did they say? --}}
                            <span x-show="c.mood" class="cc-mono shrink-0 rounded px-2 py-0.5 text-[10px] font-bold tracking-wider uppercase" :class="moodClass(c.mood)" x-text="moodLabel(c.mood)"></span>
                            <div class="w-full" x-show="c.answered && !c.mood">
                                <div x-show="feedbackFor !== c.id" class="cc-mono flex flex-wrap items-center gap-1.5 text-[11px]">
                                    <span class="text-[var(--dim)]">How did they feel?</span>
                                    <button type="button" @click="openFeedback(c, 'supportive')" class="rounded-lg border border-[var(--glow)]/60 px-2.5 py-1.5 text-[var(--glow)] hover:bg-[var(--glow)]/10">😊 Supportive</button>
                                    <button type="button" @click="openFeedback(c, 'undecided')" class="rounded-lg border border-[var(--amber)]/60 px-2.5 py-1.5 text-[var(--amber)] hover:bg-[var(--amber)]/10">🤔 Undecided</button>
                                    <button type="button" @click="openFeedback(c, 'unhappy')" class="rounded-lg border border-[var(--red)]/60 px-2.5 py-1.5 text-[var(--red)] hover:bg-[var(--red)]/10">😠 Unhappy</button>
                                </div>
                                <form x-show="feedbackFor === c.id" x-cloak @submit.prevent="saveFeedback(c)" class="mt-1 flex flex-col gap-2 sm:flex-row sm:items-center">
                                    <span class="cc-mono shrink-0 rounded px-2 py-1 text-[10px] font-bold tracking-wider uppercase" :class="moodClass(feedback.mood)" x-text="moodLabel(feedback.mood)"></span>
                                    <input type="text" :id="`feedback-note-${c.id}`" x-model="feedback.note" maxlength="500" placeholder="What did they say? (optional)" class="min-w-0 flex-1 rounded-lg border border-[var(--line)] bg-black/40 px-3 py-2 text-sm text-[var(--text)] placeholder:text-[var(--dim)] focus:border-[var(--glow)] focus:outline-none">
                                    <div class="flex gap-2">
                                        <button type="submit" class="cc-mono flex-1 rounded-lg bg-[var(--glow)] px-4 py-2 text-xs font-bold text-[#04140c] hover:brightness-110 sm:flex-none">Save</button>
                                        <button type="button" @click="feedbackFor = null" class="cc-mono rounded-lg border border-[var(--line)] px-3 py-2 text-xs text-[var(--dim)] hover:text-white">Cancel</button>
                                    </div>
                                </form>
                            </div>
                            <div class="flex w-full items-center gap-2 sm:w-auto" x-show="c.recording || c.needs_call_back">
                                <template x-if="c.recording">
                                    <div class="flex w-full items-center gap-2 sm:w-auto">
                                        <span class="cc-mono shrink-0 text-[11px] font-bold tracking-wider text-[var(--amber)] uppercase" x-text="c.direction === 'inbound' && c.status !== 'completed' ? '🎙 Voice message' : '● Recording'"></span>
                                        <audio :src="c.recording" controls preload="none" class="h-9 w-full min-w-[200px] sm:w-[260px]"></audio>
                                    </div>
                                </template>
                                <button type="button" x-show="enabled && c.needs_call_back" @click="callBack(c)" :disabled="busy" class="cc-mono shrink-0 rounded-lg bg-[var(--glow)] px-3 py-1.5 text-xs font-bold text-[#04140c] hover:brightness-110 disabled:opacity-50">☎ Call back</button>
                                <a x-show="!enabled && c.needs_call_back && c.phone.startsWith('+')" :href="`tel:${c.phone}`" @click="dialled({ call_id: c.id })" class="cc-mono shrink-0 rounded-lg bg-[var(--glow)] px-3 py-1.5 text-xs font-bold text-[#04140c] hover:brightness-110">☎ Call back</a>
                                <button type="button" x-show="c.needs_call_back" @click="markHandled(c)" class="cc-mono shrink-0 rounded-lg border border-[var(--line)] px-2.5 py-1.5 text-[11px] text-[var(--dim)] hover:text-white">Done</button>
                            </div>
                        </li>
                    </template>
                </ul>
                <p x-show="!calls.length" class="cc-mono mt-2 text-sm text-[var(--dim)]">No calls yet.</p>
            </section>

            {{-- Call desk --}}
            <section id="call-desk" class="cc-panel mt-3 scroll-mt-4 p-5" aria-label="Call desk" x-data="callDesk(@js(['url' => $contactsUrl, 'kinds' => $contactKinds]))" @cc-lga.window="pickLga($event.detail)">
                <div class="flex flex-wrap items-center justify-between gap-3">
                    <div>
                        <p class="cc-label">☎ Call desk · direct line to the field</p>
                        <p class="mt-1 hidden text-xs text-[var(--dim)] sm:block">@if ($line['enabled'])Press <span class="text-[var(--glow)]">Call</span> — with headset calling on it rings from this computer, otherwise the command centre phone rings first. @else Tap <span class="text-[var(--glow)]">Call</span> to ring from this device. @endif<span class="text-[var(--glow)]">WhatsApp</span> opens a chat.</p>
                    </div>
                    <div class="cc-mono flex w-full flex-col gap-2 text-sm sm:w-auto sm:flex-row sm:items-center">
                        @if ($state)
                            <select x-model="lga" x-init="$nextTick(() => { const l = sessionStorage.getItem('cc-call-lga'); if (l) { sessionStorage.removeItem('cc-call-lga'); lga = l; search(); } })" @change="search()" class="w-full rounded-lg sm:w-auto border border-[var(--line)] bg-black/40 px-3 py-2 text-[var(--text)] focus:border-[var(--glow)] focus:outline-none" aria-label="LGA">
                                <option value="">All LGAs</option>
                                @foreach ($areas as $area)
                                    <option value="{{ $area['id'] }}">{{ $area['name'] }}</option>
                                @endforeach
                            </select>
                        @endif
                        <input type="search" x-model="q" @input.debounce.350ms="search()" placeholder="Name, phone or member no." class="w-full rounded-lg sm:w-64 border border-[var(--line)] bg-black/40 px-3 py-2 text-[var(--text)] placeholder:text-[var(--dim)] focus:border-[var(--glow)] focus:outline-none" aria-label="Search contacts">
                    </div>
                </div>

                <div class="cc-mono -mx-5 mt-4 flex gap-2 overflow-x-auto px-5 pb-1 text-xs sm:mx-0 sm:flex-wrap sm:overflow-visible sm:px-0" role="tablist">
                    <button type="button" @click="setKind('')" :class="kind === '' ? 'border-[var(--glow)] bg-[var(--glow)]/15 text-white' : 'border-[var(--line)] text-[var(--dim)] hover:text-white'" class="shrink-0 rounded-full border px-3 py-1.5 tracking-wider whitespace-nowrap uppercase">All <span class="text-[var(--glow)]" x-text="fmt(total)"></span></button>
                    <template x-for="[key, label] in Object.entries(kinds)" :key="key">
                        <button type="button" @click="setKind(key)" :class="kind === key ? 'border-[var(--glow)] bg-[var(--glow)]/15 text-white' : 'border-[var(--line)] text-[var(--dim)] hover:text-white'" class="shrink-0 rounded-full border px-3 py-1.5 tracking-wider whitespace-nowrap uppercase">
                            <span x-text="label + 's'"></span> <span class="text-[var(--glow)]" x-text="fmt(counts[key] ?? 0)"></span>
                        </button>
                    </template>
                </div>

                <ul class="mt-4 grid gap-2 md:grid-cols-2 2xl:grid-cols-3">
                    <template x-for="c in contacts" :key="c.id">
                        <li class="flex flex-wrap items-center gap-3 rounded-xl border border-[var(--line)] bg-black/25 p-3 transition-colors hover:border-[var(--glow)]/60 sm:flex-nowrap">
                            <div class="min-w-0 basis-full sm:basis-auto sm:flex-1">
                                <p class="flex items-center gap-2">
                                    <a :href="c.profile ?? '#'" :class="c.profile ? 'hover:underline' : 'pointer-events-none'" class="truncate font-semibold text-white" x-text="c.name"></a>
                                    <span x-show="c.on_shift" class="cc-mono inline-flex shrink-0 items-center gap-1 rounded bg-[var(--glow)]/15 px-1.5 py-0.5 text-[10px] font-bold text-[var(--glow)]"><span class="h-1.5 w-1.5 animate-pulse rounded-full bg-[var(--glow)]"></span>ON SHIFT</span>
                                </p>
                                <p class="cc-mono mt-0.5 truncate text-[11px] tracking-wider uppercase" :class="c.kind === 'member' ? 'text-[var(--dim)]' : 'text-[var(--amber)]'" x-text="c.label + (c.area ? ' · ' + c.area : '')"></p>
                                <p class="cc-mono mt-1 text-sm text-[var(--text)]" x-text="c.phone_display"></p>
                            </div>
                            @if ($line['enabled'])
                                <button type="button" @click="$dispatch('cc-ring', { payload: { user_id: c.id }, name: c.name })" class="cc-mono inline-flex flex-1 shrink-0 items-center justify-center gap-1.5 rounded-lg bg-[var(--glow)] px-3 py-2.5 sm:flex-none sm:py-2 text-xs font-bold text-[#04140c] shadow-[0_0_14px_rgba(46,229,157,.45)] hover:brightness-110" :aria-label="`Call ${c.name} on the campaign line`">☎ Call</button>
                            @else
                                <a :href="`tel:${c.phone}`" @click="$dispatch('cc-dial', { payload: { user_id: c.id } })" class="cc-mono inline-flex flex-1 shrink-0 items-center justify-center gap-1.5 rounded-lg bg-[var(--glow)] px-3 py-2.5 sm:flex-none sm:py-2 text-xs font-bold text-[#04140c] shadow-[0_0_14px_rgba(46,229,157,.45)] hover:brightness-110" :aria-label="`Call ${c.name}`">☎ Call</a>
                            @endif
                            <a :href="`https://wa.me/${c.whatsapp}`" target="_blank" rel="noopener" class="cc-mono inline-flex flex-1 shrink-0 items-center justify-center rounded-lg border border-[var(--glow)]/50 px-3 py-2.5 sm:flex-none sm:py-2 text-xs font-bold text-[var(--glow)] hover:bg-[var(--glow)]/10" :aria-label="`WhatsApp ${c.name}`">WhatsApp</a>
                        </li>
                    </template>
                </ul>
                <p x-show="!loading && !contacts.length" class="cc-mono mt-4 text-sm text-[var(--dim)]">No one matches.</p>
                <p x-show="error" x-cloak class="cc-mono mt-4 text-sm text-[var(--red)]">Could not load contacts. Try again.</p>
                <div class="mt-4 flex justify-center" x-show="hasMore">
                    <button type="button" @click="more()" :disabled="loading" class="cc-mono rounded-full border border-[var(--line)] px-4 py-2 text-xs tracking-wider text-[var(--text)] uppercase hover:border-[var(--glow)]">Load more</button>
                </div>
            </section>
        </div>
    </div>
</x-layouts.base>
