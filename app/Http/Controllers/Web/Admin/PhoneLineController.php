<?php

namespace App\Http\Controllers\Web\Admin;

use App\Enums\Role;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Models\VoiceCall;
use App\Services\Audit\AuditLogger;
use App\Services\Voice\AfricasTalkingVoice;
use App\Support\CommandScope;
use App\Support\NigerianPhone;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use RuntimeException;

/**
 * The command centre's phone line. Placing a call rings the operator's phone first and,
 * when they answer, connects the contact (so every call goes out from the campaign number,
 * is recorded and is logged). Calls into the line show up here as they ring.
 * Until the line is connected, calls from operators' own phones and calls into an
 * ordinary hotline are logged here by hand, so follow-ups are not lost.
 */
class PhoneLineController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        // A headset call the line never connected (closed tab, refused, no signal) stops showing as ringing.
        VoiceCall::query()->where('operator_phone', VoiceCall::BROWSER)->where('direction', VoiceCall::OUTBOUND)
            ->whereNull('session_id')->where('status', 'ringing')->where('created_at', '<', now()->subMinutes(2))
            ->update(['status' => 'failed', 'ended_at' => now()]);
        VoiceCall::closeStale();

        $tz = config('membership.timezone');
        $calls = $this->visible($request)->with('contact:id,name,role,lga_id,ward_id', 'contact.lga:id,name', 'contact.ward:id,name', 'operator:id,name')
            ->latest('id')->limit(25)->get();

        return response()->json([
            'calls' => $calls->map(fn (VoiceCall $c) => [
                'id' => $c->id,
                'direction' => $c->direction,
                'channel' => $c->channel,
                'note' => $c->note,
                'mood' => $c->mood,
                'answered' => $c->wasAnswered(),
                'status' => $c->status,
                'live' => $c->isLive(),
                // Could be the call this operator's computer is on: one they placed, or a call into the line.
                'mine' => $c->operator_id === $request->user()->id || ($c->direction === VoiceCall::INBOUND && $c->operator_id === null),
                'needs_call_back' => $c->needsCallBack(),
                'name' => $c->contact?->name,
                'area' => $c->contact ? collect([$c->contact->ward?->name, $c->contact->lga?->name])->filter()->implode(', ') : null,
                'phone' => $c->contact_phone,
                'phone_display' => NigerianPhone::format($c->contact_phone),
                'operator' => $c->operator?->name,
                'duration' => $c->duration_seconds,
                'recording' => $c->recording_url,
                'handled_by' => $c->handled_at ? 'Handled' : null,
                'time' => CarbonImmutable::parse($c->created_at)->setTimezone($tz)->format('H:i'),
                'day' => CarbonImmutable::parse($c->created_at)->setTimezone($tz)->isToday() ? null : CarbonImmutable::parse($c->created_at)->setTimezone($tz)->format('j M'),
            ])->values(),
            'waiting' => $this->visible($request)->whereIn('status', VoiceCall::FOLLOW_UP)->whereNull('handled_at')->count(),
            'summary' => $this->summary($request),
        ])->setPrivate();
    }

    /**
     * Today at a glance (WAT): how many calls, answered and missed, who is on the line now, how
     * people felt and the latest things they said. The command centre shows this.
     *
     * @return array<string, mixed>
     */
    private function summary(Request $request): array
    {
        $tz = config('membership.timezone');
        $today = $this->visible($request)->where('created_at', '>=', now($tz)->startOfDay()->utc());

        $counts = (clone $today)->toBase()->selectRaw("
            count(*) as total,
            count(*) filter (where direction = 'inbound') as inbound,
            count(*) filter (where direction = 'outbound') as outbound,
            count(*) filter (where status = 'completed') as answered,
            coalesce(sum(duration_seconds), 0) as seconds
        ")->first();

        $moods = (clone $today)->whereNotNull('mood')->toBase()->selectRaw('mood, count(*) as n')->groupBy('mood')->pluck('n', 'mood');

        $feedback = $this->visible($request)->whereNotNull('mood')->where('created_at', '>=', now()->subDays(3))
            ->with('contact:id,name,lga_id', 'contact.lga:id,name')->latest('id')->limit(5)->get()
            ->map(fn (VoiceCall $c) => [
                'id' => $c->id,
                'name' => $c->contact?->name ?? NigerianPhone::mask($c->contact_phone),
                'area' => $c->contact?->lga?->name,
                'mood' => $c->mood,
                'note' => $c->note,
                'time' => CarbonImmutable::parse($c->created_at)->setTimezone($tz)->format('H:i'),
            ]);

        return [
            'total' => (int) $counts->total,
            'inbound' => (int) $counts->inbound,
            'outbound' => (int) $counts->outbound,
            'answered' => (int) $counts->answered,
            'minutes' => (int) round($counts->seconds / 60),
            'live' => $this->visible($request)->whereIn('status', ['ringing', 'connected'])->where('created_at', '>=', now()->subHours(2))->count(),
            'moods' => collect(VoiceCall::MOODS)->map(fn ($label, $key) => (int) ($moods[$key] ?? 0)),
            'feedback' => $feedback->values(),
        ];
    }

    /** How the person on an answered call felt, and what they said. */
    public function feedback(Request $request, VoiceCall $call): JsonResponse
    {
        abort_unless($this->canSee($request, $call), 404);
        $data = $request->validate([
            'mood' => ['required', Rule::in(array_keys(VoiceCall::MOODS))],
            'note' => ['nullable', 'string', 'max:500'],
        ], ['mood.required' => 'Choose how they felt.']);

        $call->forceFill(['mood' => $data['mood'], 'note' => filled($data['note'] ?? null) ? $data['note'] : $call->note])->save();

        return response()->json(['ok' => true]);
    }

    /**
     * Calls from the last 24 hours on the map: at the person's pinned location, or near the middle of
     * their ward or LGA. Unknown callers (no member record) have nowhere to go and are left out.
     */
    public function map(Request $request): JsonResponse
    {
        $tz = config('membership.timezone');
        $rows = $this->visible($request)->from('voice_calls')
            ->join('users', 'users.id', '=', 'voice_calls.contact_user_id')
            ->leftJoin('member_profiles as mp', 'mp.user_id', '=', 'users.id')
            ->leftJoin('wards', 'wards.id', '=', 'users.ward_id')
            ->leftJoin('lgas', 'lgas.id', '=', 'users.lga_id')
            ->where('voice_calls.created_at', '>=', now()->subDay())
            ->latest('voice_calls.id')->limit(300)
            ->get([
                'voice_calls.id', 'voice_calls.direction', 'voice_calls.status', 'voice_calls.mood', 'voice_calls.note', 'voice_calls.created_at',
                'voice_calls.handled_at', 'users.id as person_id', 'users.name', 'wards.name as ward', 'lgas.name as lga',
                'mp.signup_lat', 'mp.signup_lng', 'users.pin_lat', 'users.pin_lng',
                DB::raw('ST_X(ST_PointOnSurface(wards.boundary)) AS ward_lng, ST_Y(ST_PointOnSurface(wards.boundary)) AS ward_lat'),
                DB::raw('ST_X(ST_PointOnSurface(lgas.boundary)) AS lga_lng, ST_Y(ST_PointOnSurface(lgas.boundary)) AS lga_lat'),
            ]);

        $features = $rows->map(function (VoiceCall $r) use ($tz) {
            [$lng, $lat, $exact] = match (true) {
                $r->pin_lat !== null => [(float) $r->pin_lng, (float) $r->pin_lat, true],
                $r->signup_lat !== null => [(float) $r->signup_lng, (float) $r->signup_lat, true],
                $r->ward_lat !== null => [(float) $r->ward_lng, (float) $r->ward_lat, false],
                $r->lga_lat !== null => [(float) $r->lga_lng, (float) $r->lga_lat, false],
                default => [null, null, false],
            };
            if ($lat === null) {
                return null;
            }
            if (! $exact) {
                $lng += (((crc32('x'.$r->person_id) % 1000) / 1000) - 0.5) * 0.04;
                $lat += (((crc32('y'.$r->person_id) % 1000) / 1000) - 0.5) * 0.04;
            }
            $live = in_array($r->status, ['ringing', 'connected'], true);
            $followUp = in_array($r->status, VoiceCall::FOLLOW_UP, true) && $r->handled_at === null;

            return [
                'type' => 'Feature',
                'geometry' => ['type' => 'Point', 'coordinates' => [round($lng, 5), round($lat, 5)]],
                'properties' => [
                    'id' => (int) $r->id,
                    'person' => (int) $r->person_id,
                    'name' => $r->name,
                    'area' => collect([$r->ward, $r->lga])->filter()->implode(', '),
                    'direction' => $r->direction,
                    'status' => $r->status,
                    // One colour per call: live, needs a call back, or how the person felt.
                    'state' => $live ? 'live' : ($followUp ? 'follow_up' : ($r->mood ?? 'done')),
                    'mood' => $r->mood ? VoiceCall::MOODS[$r->mood] ?? null : null,
                    'note' => $r->note,
                    'time' => CarbonImmutable::parse($r->created_at)->setTimezone($tz)->format('H:i'),
                ],
            ];
        })->filter()->values();

        return response()->json(['type' => 'FeatureCollection', 'features' => $features])->setPrivate();
    }

    /** A token that lets this staff member's browser make and take calls on the campaign line (headset calling). */
    public function token(Request $request, AfricasTalkingVoice $voice): JsonResponse
    {
        if (! $voice->isConfigured()) {
            return response()->json(['message' => 'The phone line is not set up yet.'], 503);
        }

        try {
            $token = $voice->capabilityToken($request->user());
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 502);
        }

        return response()->json(['token' => $token])->setPrivate();
    }

    /** The browser softphone checks in while it is ready, so calls into the line ring it (and stop when it closes). */
    public function presence(Request $request, AfricasTalkingVoice $voice): JsonResponse
    {
        $voice->markOnline($request->user()->id, $request->boolean('online', true), $request->boolean('busy'));

        return response()->json(['ok' => true]);
    }

    public function store(Request $request, AfricasTalkingVoice $voice, AuditLogger $audit): JsonResponse
    {
        if (! $voice->isConfigured()) {
            return response()->json(['message' => 'The phone line is not set up yet. Use your own phone for now.'], 503);
        }

        $data = $request->validate([
            'user_id' => ['required_without:call_id', 'nullable', 'integer'],
            'call_id' => ['required_without:user_id', 'nullable', 'integer'],
            'browser' => ['sometimes', 'boolean'],
        ]);

        [$phone, $contactId] = isset($data['user_id']) ? $this->contact($request, (int) $data['user_id']) : $this->caller($request, (int) $data['call_id']);

        // Headset calling: the browser dials the number itself; the line only connects it if this record exists.
        if ($request->boolean('browser')) {
            $call = VoiceCall::create([
                'direction' => VoiceCall::OUTBOUND,
                'status' => 'ringing',
                'contact_phone' => $phone,
                'contact_user_id' => $contactId,
                'operator_id' => $request->user()->id,
                'operator_phone' => VoiceCall::BROWSER,
            ]);
            $this->resolve($request, $data['call_id'] ?? null);
            $audit->record($request, AuditLogger::COMMAND_CALL_PLACED, $call, ['to' => NigerianPhone::mask($phone), 'channel' => VoiceCall::BROWSER]);

            return response()->json(['id' => $call->id, 'dial' => $phone]);
        }

        $desk = $voice->deskPhone();
        if ($desk === null) {
            return response()->json(['message' => 'No command centre phone is set up yet.'], 503);
        }

        try {
            $sessionId = $voice->call($desk);
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 502);
        }

        $call = VoiceCall::create([
            'session_id' => $sessionId,
            'direction' => VoiceCall::OUTBOUND,
            'status' => 'ringing',
            'contact_phone' => $phone,
            'contact_user_id' => $contactId,
            'operator_id' => $request->user()->id,
            'operator_phone' => $desk,
        ]);

        $this->resolve($request, $data['call_id'] ?? null);

        $audit->record($request, AuditLogger::COMMAND_CALL_PLACED, $call, ['to' => NigerianPhone::mask($phone)]);

        return response()->json(['message' => 'The command centre phone ('.NigerianPhone::format($desk).') is ringing — pick it up and you will be connected.', 'id' => $call->id]);
    }

    /** The operator is about to call from their own phone (the call desk's tel: link): log it. */
    public function direct(Request $request, AuditLogger $audit): JsonResponse
    {
        $data = $request->validate([
            'user_id' => ['required_without:call_id', 'nullable', 'integer'],
            'call_id' => ['required_without:user_id', 'nullable', 'integer'],
        ]);
        [$phone, $contactId] = isset($data['user_id']) ? $this->contact($request, (int) $data['user_id']) : $this->caller($request, (int) $data['call_id']);

        $call = VoiceCall::create([
            'direction' => VoiceCall::OUTBOUND,
            'channel' => VoiceCall::PHONE,
            'status' => 'dialled',
            'contact_phone' => $phone,
            'contact_user_id' => $contactId,
            'operator_id' => $request->user()->id,
        ]);
        $this->resolve($request, $data['call_id'] ?? null);
        $audit->record($request, AuditLogger::COMMAND_CALL_PLACED, $call, ['to' => NigerianPhone::mask($phone), 'channel' => VoiceCall::PHONE]);

        return response()->json(['id' => $call->id]);
    }

    /** How an own-phone call went. */
    public function outcome(Request $request, VoiceCall $call): JsonResponse
    {
        abort_unless($call->channel === VoiceCall::PHONE && $call->direction === VoiceCall::OUTBOUND && $this->canSee($request, $call), 404);
        $data = $request->validate([
            'outcome' => ['required', Rule::in(array_keys(VoiceCall::OUTCOMES))],
            'note' => ['nullable', 'string', 'max:255'],
        ]);

        $call->forceFill([
            'status' => VoiceCall::OUTCOMES[$data['outcome']],
            'note' => $data['note'] ?? $call->note,
            'ended_at' => $call->ended_at ?? now(),
        ])->save();

        return response()->json(['ok' => true]);
    }

    /** Someone answered (or missed) a call on an ordinary hotline phone and types it in. */
    public function incoming(Request $request): JsonResponse
    {
        $request->merge(['phone' => NigerianPhone::normalise($request->input('phone')) ?? $request->input('phone')]);
        $data = $request->validate([
            'phone' => ['required', 'regex:/^\+234[789][01]\d{8}$/'],
            'answered' => ['required', 'boolean'],
            'note' => ['nullable', 'string', 'max:255'],
        ], ['phone.regex' => 'Enter the caller\'s Nigerian mobile number.']);

        $call = VoiceCall::create([
            'direction' => VoiceCall::INBOUND,
            'channel' => VoiceCall::PHONE,
            'status' => $data['answered'] ? 'completed' : 'missed',
            'contact_phone' => $data['phone'],
            'contact_user_id' => User::where('phone', $data['phone'])->value('id'),
            'operator_id' => $request->user()->id,
            'note' => $data['note'] ?? null,
        ]);

        return response()->json(['id' => $call->id, 'name' => $call->contact?->name]);
    }

    public function handled(Request $request, VoiceCall $call): JsonResponse
    {
        abort_unless($this->canSee($request, $call), 404);
        $call->forceFill(['handled_at' => now(), 'handled_by' => $request->user()->id])->save();

        return response()->json(['ok' => true]);
    }

    /** Calling someone back deals with the call that needed it. */
    private function resolve(Request $request, ?int $callId): void
    {
        if ($callId) {
            $this->visible($request)->whereKey($callId)->whereNull('handled_at')->update(['handled_at' => now(), 'handled_by' => $request->user()->id]);
        }
    }

    /** @return array{0: string, 1: int} Someone the call desk lists (same scope as the contacts search). */
    private function contact(Request $request, int $id): array
    {
        $state = CommandScope::state($request->user());
        $user = User::query()->whereKey($id)->where('is_active', true)->whereNotNull('phone')
            ->whereIn('role', [Role::Coordinator->value, Role::Member->value])
            ->when($state, fn ($q) => $q->where('state_id', $state->id))
            ->first();

        if (! $user) {
            throw ValidationException::withMessages(['user_id' => 'That person cannot be called from here.']);
        }

        return [$user->phone, $user->id];
    }

    /** @return array{0: string, 1: ?int} The other person on an earlier call. */
    private function caller(Request $request, int $id): array
    {
        $call = $this->visible($request)->find($id);
        if (! $call || ! str_starts_with($call->contact_phone, '+')) {
            throw ValidationException::withMessages(['call_id' => 'That caller cannot be called back.']);
        }

        return [$call->contact_phone, $call->contact_user_id];
    }

    /**
     * The calls this viewer may see. Super admins: all of them. A state coordinator: calls they made or
     * logged, and calls with people from their state (unknown callers into the line stay with super admins).
     */
    private function visible(Request $request): Builder
    {
        $viewer = $request->user();
        if ($viewer->isSuperAdmin()) {
            return VoiceCall::query();
        }

        return VoiceCall::query()->where(fn (Builder $q) => $q
            ->where('operator_id', $viewer->id)
            ->orWhereIn('contact_user_id', User::select('id')->where('state_id', $viewer->state_id)));
    }

    private function canSee(Request $request, VoiceCall $call): bool
    {
        return $this->visible($request)->whereKey($call->id)->exists();
    }
}
