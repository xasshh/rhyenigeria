@php
    $electionYear = \App\Models\Setting::electionDate()->setTimezone(config('membership.timezone'))->format('Y');
    $messages = config('site.dp_messages');
    $place = collect([$user->lga?->name, $user->state?->name])->filter()->implode(', ');
@endphp
<x-layouts.app title="Make your campaign DP">
    <section class="-mx-4 -mt-5 bg-gradient-to-br from-brand-dark to-brand px-4 py-8 text-white sm:-mx-6 sm:px-6 lg:-mx-10 lg:-mt-9 lg:px-10 lg:py-10">
        <p class="text-xs font-semibold tracking-[0.16em] text-accent uppercase">Show your support</p>
        <h1 class="mt-2 font-display text-[28px] leading-tight font-bold tracking-tight sm:text-4xl">Make your campaign DP</h1>
        <p class="mt-2 max-w-xl text-white/85">Put your photo in an official {{ config('site.name') }} frame, ready for your WhatsApp profile picture and status.</p>
    </section>

    <div class="mt-6 grid gap-6 lg:grid-cols-[1fr_minmax(0,460px)]"
        x-data="dpMaker(@js(['messages' => $messages, 'name' => trim($user->name.($place ? ' · '.$place : '')), 'logos' => [asset(config('site.logo.0')), ...(site_feature('dp_partner_logos') ? array_map(fn ($l) => asset($l[0]), config('site.partner_logos', [])) : [])], 'flyer' => config('site.dp_flyer'), 'placeholders' => array_map(fn ($p) => asset($p), config('site.dp_placeholders', [])), 'fileSlug' => strtolower(config('site.short')), 'year' => $electionYear, 'shareText' => config('site.slogan').' Join me in the '.config('site.name').': '.route('join', ['ref' => $user->memberProfile->referral_code])]))">
        <div class="order-2 space-y-4 lg:order-1">
            <section class="panel p-5">
                <h2 class="font-display font-bold">1. Add your photo</h2>
                <p class="mt-1 text-sm text-neutral-600">A clear, smiling photo of your face and shoulders works best.</p>
                <label class="btn-primary mt-4 cursor-pointer">
                    <x-icon name="image" /> <span x-text="photo ? 'Change photo' : 'Choose photo'">Choose photo</span>
                    <input type="file" accept="image/*" class="sr-only" x-on:change="pick">
                </label>
            </section>
            <section class="panel p-5">
                <h2 class="font-display font-bold">{{ count($messages) > 1 ? "2. Choose your message" : "2. Your message" }}</h2>
                <div class="mt-3 space-y-2">
                    <template x-for="(m, i) in messages" :key="i">
                        <label class="block cursor-pointer rounded-xl border px-4 py-3 transition" :class="choice === i ? 'border-brand bg-brand/5 ring-1 ring-brand' : 'border-line hover:border-brand/50'">
                            <input type="radio" class="sr-only" :value="i" x-model.number="choice">
                            <span class="block text-[11px] font-semibold tracking-[0.14em] text-brand uppercase" x-text="m.kicker"></span>
                            <span class="block font-bold uppercase" x-text="m.headline"></span>
                        </label>
                    </template>
                </div>
                <label class="label mt-4" for="dp-name">Your name (optional)</label>
                <input id="dp-name" class="field" x-model="name" placeholder="e.g. Zainab Abdullahi · Gwale, Kano" maxlength="60">
            </section>
            <p class="flex items-center gap-2 text-sm text-neutral-500"><x-icon name="lock" class="h-4 w-4" /> Your photo stays on your phone. It is never uploaded to our servers.</p>
        </div>

        <div class="order-1 lg:sticky lg:top-6 lg:order-2 lg:self-start">
            @if (config('site.dp_flyer'))
                <div class="mb-3 grid grid-cols-2 gap-1 rounded-xl bg-surface p-1 text-sm font-semibold" role="tablist" aria-label="Picture type">
                    <button type="button" x-on:click="format = 'flyer'" :class="format === 'flyer' ? 'bg-white text-brand-dark shadow-sm' : 'text-neutral-600'" class="rounded-lg py-2" role="tab" :aria-selected="format === 'flyer'">Flyer (status)</button>
                    <button type="button" x-on:click="format = 'square'" :class="format === 'square' ? 'bg-white text-brand-dark shadow-sm' : 'text-neutral-600'" class="rounded-lg py-2" role="tab" :aria-selected="format === 'square'">Profile picture</button>
                </div>
            @endif
            @if (config('site.dp_flyer'))
                <div x-show="format === 'flyer'" class="mb-3 flex gap-2 text-sm font-semibold" role="radiogroup" aria-label="Flyer design">
                    @foreach (['classic' => 'Classic', 'green' => 'Green', 'photo' => 'Big photo'] as $key => $label)
                        <button type="button" x-on:click="design = '{{ $key }}'" :class="design === '{{ $key }}' ? 'border-brand bg-brand/10 text-brand-dark' : 'border-line text-neutral-600 hover:border-brand/50'" class="flex-1 rounded-lg border py-2" role="radio" :aria-checked="design === '{{ $key }}'">{{ $label }}</button>
                    @endforeach
                </div>
            @endif
            <canvas x-ref="canvas" width="1080" height="{{ config('site.dp_flyer') ? 1350 : 1080 }}" class="w-full rounded-2xl shadow-xl shadow-brand/20" :class="format === 'flyer' ? 'aspect-[4/5]' : 'aspect-square'" aria-label="Preview of your campaign picture"></canvas>
            <div class="mt-3 grid grid-cols-2 gap-2">
                <button type="button" class="btn-secondary" x-on:click="download" :disabled="busy"><x-icon name="download" /> Download</button>
                <button type="button" class="btn-primary" x-on:click="share" :disabled="busy"><x-icon name="share" /> Share</button>
            </div>
        </div>
    </div>
</x-layouts.app>
