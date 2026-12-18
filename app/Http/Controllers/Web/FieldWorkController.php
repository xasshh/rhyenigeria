<?php

namespace App\Http\Controllers\Web;

use App\Enums\AgeRange;
use App\Enums\DoorOutcome;
use App\Enums\FieldActivityKind;
use App\Enums\Gender;
use App\Http\Controllers\Api\ShiftController;
use App\Http\Controllers\Controller;
use App\Models\Event;
use App\Models\FieldActivity;
use App\Models\Lga;
use App\Models\MemberProfile;
use App\Models\Shift;
use App\Models\User;
use App\Models\Ward;
use App\Services\Membership\JoinForm;
use App\Services\Membership\MemberRegistrar;
use App\Services\Tracking\LocationIngestor;
use App\Support\NigerianPhone;
use App\Support\TrackerCode;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Enum;
use Illuminate\View\View;

/**
 * /membership/field: location sharing and activity logging for approved canvassers.
 *
 * Location is only ever recorded between a Start shift and End shift that the
 * canvasser presses themselves, after they have accepted the location notice.
 * Nobody else can switch it on.
 */
class FieldWorkController extends Controller
{
    public function show(Request $request): View
    {
        $user = $request->user()->load('memberProfile', 'state');
        abort_unless($user->canShareLocation(), 403, 'Field work is for approved canvassers and coordinators.');

        $shift = $user->activeShift()->first();

        return view('membership.field', [
            'user' => $user,
            'consented' => $user->hasAcceptedTrackingConsent() && $user->tracking_consent_version === (string) config('tracking.consent_version'),
            'shift' => $shift,
            'events' => Event::query()->forState($user->state_id)->where('starts_at', '>=', now()->subHours(12))->orderBy('starts_at')->limit(20)->get(['id', 'title', 'starts_at', 'venue']),
            'today' => FieldActivity::query()->where('user_id', $user->id)->where('recorded_at', '>=', now()->startOfDay())
                ->with('event:id,title')->latest('recorded_at')->limit(30)->get(),
            'outcomes' => DoorOutcome::cases(),
            'lgas' => $user->state_id ? Lga::where('state_id', $user->state_id)->orderBy('name')->get(['id', 'name']) : collect(),
            'genders' => Gender::cases(),
            'ageRanges' => AgeRange::cases(),
            'registeredToday' => MemberProfile::where('registered_by_user_id', $user->id)->where('created_at', '>=', now(config('membership.timezone'))->startOfDay())->count(),
        ]);
    }

    public function acceptConsent(Request $request): RedirectResponse
    {
        $user = $this->canvasser($request);
        $request->validate(['accepted' => ['accepted']], ['accepted.accepted' => 'Tick the box to agree before you start.']);

        $user->tracking_consent_accepted_at = now();
        $user->tracking_consent_version = (string) config('tracking.consent_version');
        $user->save();

        return back()->with('status', 'Thank you. You can start a shift whenever you begin work.');
    }

    /** Withdrawing also ends a shift in progress, so tracking stops at once. */
    public function withdrawConsent(Request $request): RedirectResponse
    {
        $user = $request->user();
        $user->shifts()->whereNull('ended_at')->update(['ended_at' => now()]);
        $user->tracker_code_hash = null; // the phone app stops being accepted too
        $user->tracker_code_created_at = null;
        $user->tracking_consent_accepted_at = null;
        $user->tracking_consent_version = null;
        $user->save();

        return back()->with('status', 'Location sharing is off and your consent has been withdrawn.');
    }

    /** A new code for a phone tracking app (shown once), or for the campaign app (returned to it). Any older code stops working. */
    public function trackerCode(Request $request): RedirectResponse|JsonResponse
    {
        $user = $this->canvasser($request);
        abort_unless($user->hasAcceptedTrackingConsent(), 403, 'Agree to the location notice first.');

        $code = TrackerCode::issue($user);

        // The campaign's phone app asks for its code directly and never shows it.
        if ($request->wantsJson()) {
            return response()->json(['code' => $code, 'url' => route('tracking.phone')]);
        }

        return back()->with('tracker_code', $code);
    }

    public function startShift(Request $request): JsonResponse
    {
        $user = $this->canvasser($request);
        abort_unless($user->hasAcceptedTrackingConsent(), 403, 'Agree to the location notice before starting a shift.');

        if ($existing = $user->activeShift()->first()) {
            return response()->json(['shift' => ShiftController::present($existing)]);
        }

        try {
            $shift = DB::transaction(fn () => $user->shifts()->create(['started_at' => now()]));
        } catch (UniqueConstraintViolationException) {
            $shift = $user->activeShift()->first();
        }

        return response()->json(['shift' => ShiftController::present($shift)], 201);
    }

    public function endShift(Request $request): JsonResponse
    {
        $shift = $request->user()->activeShift()->first();
        $shift?->update(['ended_at' => now()]);

        return response()->json(['shift' => $shift ? ShiftController::present($shift) : null]);
    }

    /** A batch of GPS points from the canvasser's own phone. Same rules as the field-agent API. */
    public function locations(Request $request, LocationIngestor $ingestor): JsonResponse
    {
        $user = $this->canvasser($request);
        abort_unless($user->hasAcceptedTrackingConsent(), 403, 'Location sharing is off.');

        $data = $request->validate([
            'points' => ['required', 'array', 'min:1', 'max:'.(int) config('tracking.max_batch_size')],
            'points.*.uuid' => ['required', 'uuid'],
            'points.*.latitude' => ['required', 'numeric', 'between:-90,90'],
            'points.*.longitude' => ['required', 'numeric', 'between:-180,180'],
            'points.*.accuracy' => ['nullable', 'numeric', 'min:0', 'max:100000'],
            'points.*.recorded_at' => ['required', 'date'],
        ]);

        $result = $ingestor->ingest($user, $data['points']);

        return response()->json($result + ['shift_active' => $user->activeShift()->exists()]);
    }

    public function storeActivity(Request $request): JsonResponse
    {
        $user = $this->canvasser($request);
        $at = $this->happenedAt($request);
        $shift = $this->shiftAt($user, $at);
        abort_if($shift === null, 409, 'Start a shift before logging activities.');

        $data = $request->validate([
            'uuid' => ['required', 'uuid'],
            'kind' => ['required', new Enum(FieldActivityKind::class)],
            'latitude' => ['required', 'numeric', 'between:-90,90'],
            'longitude' => ['required', 'numeric', 'between:-180,180'],
            'accuracy' => ['nullable', 'numeric', 'min:0', 'max:100000'],
            'households' => ['nullable', 'required_if:kind,door_to_door', 'integer', 'min:1', 'max:500'],
            'outcome' => ['nullable', 'required_if:kind,door_to_door', new Enum(DoorOutcome::class)],
            'event_id' => ['nullable', 'required_if:kind,event_check_in', 'integer',
                Rule::exists('events', 'id')->where(fn ($q) => $q->whereNull('state_id')->orWhere('state_id', $user->state_id))],
            'note' => ['nullable', 'required_if:kind,report', 'string', 'max:2000'],
            'photo' => ['nullable', 'file', 'mimes:jpg,jpeg,png,webp,heic,heif', 'max:'.config('membership.empowerment_photo_max_kb')],
        ], [
            'latitude.required' => 'We could not get your location. Turn on location and try again.',
            'households.required_if' => 'How many households did you reach?',
            'outcome.required_if' => 'Choose how the visit went.',
            'event_id.required_if' => 'Choose the event you are at.',
            'note.required_if' => 'Write a short note about what you did.',
        ]);

        if ($existing = FieldActivity::where('uuid', strtolower($data['uuid']))->where('user_id', $user->id)->first()) {
            return response()->json(['activity' => $this->present($existing), 'duplicate' => true]);
        }

        $activity = new FieldActivity([
            'uuid' => strtolower($data['uuid']),
            'kind' => $data['kind'],
            'households' => $data['kind'] === FieldActivityKind::DoorToDoor->value ? $data['households'] : null,
            'outcome' => $data['kind'] === FieldActivityKind::DoorToDoor->value ? $data['outcome'] : null,
            'event_id' => $data['kind'] === FieldActivityKind::EventCheckIn->value ? $data['event_id'] : null,
            'note' => $data['note'] ?? null,
            'accuracy' => $data['accuracy'] ?? null,
            'recorded_at' => $at,
        ]);
        $activity->user_id = $user->id;
        $activity->shift_id = $shift->id;
        $activity->state_id = $user->state_id;
        $activity->location = FieldActivity::pointExpression((float) $data['latitude'], (float) $data['longitude']);
        if ($request->hasFile('photo')) {
            $activity->photo_path = $request->file('photo')->store('field/'.$user->id, 'local');
        }
        $activity->save();

        // The ward the activity happened in, when ward boundaries are loaded.
        DB::update('UPDATE field_activities fa SET ward_id = (SELECT w.id FROM wards w WHERE ST_Covers(w.boundary, fa.location) ORDER BY w.id LIMIT 1) WHERE fa.id = ?', [$activity->id]);

        return response()->json(['activity' => $this->present($activity->fresh('event:id,title'))], 201);
    }

    /**
     * Sign up someone the canvasser meets in the field (often without a smartphone) without leaving the page.
     * Only during a shift, inside the canvasser's own state, stamped with where it happened.
     */
    public function registerMember(Request $request, MemberRegistrar $registrar): JsonResponse
    {
        $user = $this->canvasser($request);
        abort_if($this->shiftAt($user, $this->happenedAt($request)) === null, 409, 'Start a shift before registering people.');

        // Saved on the phone without signal and sent again later: never register the same person twice.
        $replayKey = $request->filled('uuid') && Str::isUuid((string) $request->input('uuid'))
            ? 'field-register:'.$user->id.':'.strtolower((string) $request->input('uuid'))
            : null;
        if ($replayKey && ($done = Cache::get($replayKey)) && ($member = User::with('memberProfile')->find($done))) {
            return response()->json(['member' => [
                'name' => $member->name,
                'member_number' => $member->memberProfile->member_number,
                'phone' => NigerianPhone::format($member->phone),
            ], 'duplicate' => true], 201);
        }

        $request->merge([
            'phone' => NigerianPhone::normalise((string) $request->input('phone')) ?? $request->input('phone'),
            'ward_id' => in_array($request->input('ward_id'), ['', null], true) ? null : $request->input('ward_id'),
            'polling_unit_id' => in_array($request->input('polling_unit_id'), ['', 'other', null], true) ? null : $request->input('polling_unit_id'),
            'polling_unit_name' => trim((string) preg_replace('/\s+/', ' ', (string) $request->input('polling_unit_name'))) ?: null,
            'nin' => preg_replace('/[\s-]+/', '', (string) $request->input('nin')) ?: null,
        ]);
        $lgaId = (int) $request->input('lga_id');

        $data = $request->validate([
            'name' => ['required', 'string', 'min:3', 'max:120', 'regex:/\S+\s+\S+/u'],
            'phone' => ['required', 'string', JoinForm::nigerianPhone(), Rule::unique('users', 'phone')],
            'gender' => ['required', new Enum(Gender::class)],
            'age_range' => ['required', new Enum(AgeRange::class)],
            'lga_id' => ['required', 'integer', Rule::exists('lgas', 'id')->where('state_id', (int) $user->state_id)],
            'ward_id' => [
                Rule::requiredIf(fn () => Ward::where('lga_id', $lgaId)->exists()),
                'nullable', 'integer', Rule::exists('wards', 'id')->where('lga_id', $lgaId),
            ],
            'polling_unit_id' => ['nullable', 'integer', Rule::exists('polling_units', 'id')->where('ward_id', (int) $request->input('ward_id'))],
            'polling_unit_name' => ['nullable', 'string', 'max:120'],
            'has_pvc' => ['required', 'boolean'],
            'nin' => [site_feature('nin_required') ? 'required' : 'nullable', 'string', 'regex:/^\d{11}$/'],
            'consent' => ['accepted'],
            'latitude' => ['required', 'numeric', 'between:-90,90'],
            'longitude' => ['required', 'numeric', 'between:-180,180'],
        ], [
            'name.regex' => 'Enter their first name and surname.',
            'phone.unique' => 'This phone number is already registered.',
            'lga_id.exists' => 'Choose an LGA in your state.',
            'ward_id.required' => 'Choose their ward.',
            'nin.required' => 'Enter their NIN: the 11 digits on their NIN slip or ID card.',
            'nin.regex' => 'A NIN is 11 digits.',
            'consent.accepted' => 'Read them the notice and tick the box once they agree.',
            'latitude.required' => 'We could not get your location. Turn on location and try again.',
        ]);

        $member = $registrar->registerInField($user, $data);
        if ($replayKey) {
            Cache::put($replayKey, $member->id, now()->addDays(14));
        }

        return response()->json(['member' => [
            'name' => $member->name,
            'member_number' => $member->memberProfile->member_number,
            'phone' => NigerianPhone::format($member->phone),
        ]], 201);
    }

    /** An activity photo: the canvasser themselves, or staff who may see that member. */
    public function photo(Request $request, FieldActivity $activity)
    {
        $viewer = $request->user();
        abort_unless($activity->photo_path && ($viewer->id === $activity->user_id || $viewer->canSeeMember($activity->user)), 404);

        return response()->file(storage_path('app/private/'.$activity->photo_path), ['Cache-Control' => 'private, max-age=3600']);
    }

    /**
     * When the visit or registration happened: now, or for something saved on the phone without signal
     * and sent later, the time it was saved (up to three days back).
     */
    private function happenedAt(Request $request): CarbonImmutable
    {
        $sent = $request->input('recorded_at');
        if (! is_string($sent) || $sent === '') {
            return CarbonImmutable::now();
        }
        try {
            $at = CarbonImmutable::parse($sent);
        } catch (\Throwable) {
            return CarbonImmutable::now();
        }

        return $at->isFuture() || $at->lessThan(now()->subDays(3)) ? CarbonImmutable::now() : $at;
    }

    /**
     * The shift running at that moment, if any. Sent live: the running shift. Saved on the phone and sent
     * later: the shift it happened in, with two minutes' slack either side for phone clocks.
     */
    private function shiftAt(User $user, CarbonImmutable $at): ?Shift
    {
        if (! request()->filled('recorded_at')) {
            return $user->activeShift()->first();
        }

        return $user->shifts()
            ->where('started_at', '<=', $at->addMinutes(2))
            ->where(fn ($q) => $q->whereNull('ended_at')->orWhere('ended_at', '>=', $at->subMinutes(2)))
            ->latest('started_at')->first();
    }

    private function canvasser(Request $request)
    {
        $user = $request->user()->loadMissing('memberProfile');
        abort_unless($user->canShareLocation(), 403, 'Field work is for approved canvassers and coordinators.');

        return $user;
    }

    /** @return array<string, mixed> */
    private function present(FieldActivity $activity): array
    {
        return [
            'uuid' => $activity->uuid,
            'kind' => $activity->kind->value,
            'label' => $activity->kind->label(),
            'summary' => match ($activity->kind) {
                FieldActivityKind::DoorToDoor => $activity->households.' '.str('household')->plural($activity->households).' · '.$activity->outcome?->label(),
                FieldActivityKind::EventCheckIn => $activity->event?->title ?? 'Event',
                FieldActivityKind::Report => str((string) $activity->note)->limit(60)->toString(),
            },
            'time' => $activity->recorded_at->setTimezone(config('membership.timezone'))->format('g:ia'),
        ];
    }
}
