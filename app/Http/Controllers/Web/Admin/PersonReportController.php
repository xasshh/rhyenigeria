<?php

namespace App\Http\Controllers\Web\Admin;

use App\Enums\CanvasserStatus;
use App\Enums\Role;
use App\Http\Controllers\Controller;
use App\Models\FieldActivity;
use App\Models\MemberProfile;
use App\Models\User;
use App\Services\Audit\AuditLogger;
use App\Services\Tracking\LiveOperations;
use App\Support\CommandScope;
use App\Support\NigerianPhone;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

/**
 * The command centre's report on one coordinator or polling unit agent: when they last signed in,
 * where they have been, and the people they registered and engaged. Opened from the live map.
 */
class PersonReportController extends Controller
{
    /** How far back the report looks. */
    private const DAYS = 30;

    public function show(Request $request, User $person, AuditLogger $audit): JsonResponse
    {
        $this->authorizeView($request, $person);
        $audit->record($request, AuditLogger::COMMAND_PERSON_VIEWED, $person);

        return response()->json($this->report($person))->setPrivate();
    }

    /** The same report as a page, opened from the coordinators and field team lists. */
    public function page(Request $request, User $person, AuditLogger $audit): View
    {
        $this->authorizeView($request, $person);
        $audit->record($request, AuditLogger::COMMAND_PERSON_VIEWED, $person);

        return view('staff.person-report', ['r' => $this->report($person), 'person' => $person]);
    }

    /** @return array<string, mixed> */
    private function report(User $person): array
    {
        $person->load('state:id,name', 'lga:id,name', 'ward:id,name', 'memberProfile');
        $tz = config('membership.timezone');
        $since = now()->subDays(self::DAYS);
        $today = CarbonImmutable::now($tz)->startOfDay()->utc();
        $when = fn ($t) => $t ? CarbonImmutable::parse($t, 'UTC')->setTimezone($tz)->format('D j M, g:ia') : null;

        // Where they have been: the LGAs (and wards, where boundaries exist) their location fixes fall in.
        $places = DB::select(<<<'SQL'
            SELECT l.name AS lga, w.name AS ward, count(*) AS fixes, min(lp.recorded_at) AS first_at, max(lp.recorded_at) AS last_at,
                   count(DISTINCT (lp.recorded_at AT TIME ZONE 'Africa/Lagos')::date) AS days
            FROM location_points lp
            LEFT JOIN lgas l ON ST_Contains(l.boundary, lp.location)
            LEFT JOIN wards w ON w.boundary IS NOT NULL AND ST_Contains(w.boundary, lp.location)
            WHERE lp.user_id = ? AND lp.recorded_at >= ?
            GROUP BY l.name, w.name
            ORDER BY max(lp.recorded_at) DESC
            LIMIT 15
            SQL, [$person->id, $since]);

        $days = DB::select(<<<'SQL'
            SELECT (recorded_at AT TIME ZONE 'Africa/Lagos')::date AS day, count(*) AS fixes, min(recorded_at) AS first_at, max(recorded_at) AS last_at
            FROM location_points WHERE user_id = ? AND recorded_at >= ?
            GROUP BY 1 ORDER BY 1 DESC LIMIT 14
            SQL, [$person->id, $since]);

        $shifts = DB::table('shifts')->where('user_id', $person->id)->where('started_at', '>=', $since)
            ->selectRaw('count(*) AS n, coalesce(sum(extract(epoch FROM coalesce(ended_at, now()) - started_at)), 0) AS seconds, bool_or(ended_at IS NULL) AS open')
            ->first();
        $position = DB::table('agent_positions')->leftJoin('wards', 'wards.id', '=', 'agent_positions.ward_id')
            ->where('user_id', $person->id)->first(['agent_positions.recorded_at', 'wards.name as ward']);

        // Where they signed in from: the LGA and ward the sign-in position falls in.
        $loginPlace = $person->login_lat === null ? null : DB::selectOne(<<<'SQL'
            SELECT l.name AS lga, w.name AS ward
            FROM (SELECT ST_SetSRID(ST_MakePoint(?, ?), 4326) AS p) pt
            LEFT JOIN lgas l ON ST_Contains(l.boundary, pt.p)
            LEFT JOIN wards w ON w.boundary IS NOT NULL AND ST_Contains(w.boundary, pt.p)
            LIMIT 1
            SQL, [(float) $person->login_lng, (float) $person->login_lat]);

        $registered = MemberProfile::query()->where('registered_by_user_id', $person->id);
        $recentRegistered = (clone $registered)->join('users', 'users.id', '=', 'member_profiles.user_id')
            ->leftJoin('wards', 'wards.id', '=', 'users.ward_id')
            ->latest('member_profiles.created_at')->limit(8)
            ->get(['users.name', 'wards.name as ward', 'member_profiles.created_at']);

        $activities = FieldActivity::query()->where('user_id', $person->id)->where('recorded_at', '>=', $since);
        $byKind = (clone $activities)->selectRaw('kind, count(*) AS n, coalesce(sum(households), 0) AS households')->groupBy('kind')->get();
        $recentActivities = (clone $activities)->with('ward:id,name')->latest('recorded_at')->limit(8)->get();

        return [
            'id' => $person->id,
            'name' => $person->name,
            'role' => self::roleLabel($person),
            'area' => collect([$person->ward?->name, $person->lga?->name, $person->state?->name])->filter()->implode(', '),
            'phone' => $person->phone,
            'phone_display' => NigerianPhone::format($person->phone),
            'last_login' => $when($person->last_login_at),
            'login_location' => $person->login_lat === null ? null : [
                'place' => collect([$loginPlace?->ward, $loginPlace?->lga])->filter()->implode(', ') ?: 'Outside the mapped areas',
                'when' => $when($person->login_located_at),
                'lat' => (float) $person->login_lat,
                'lng' => (float) $person->login_lng,
                'accuracy' => $person->login_accuracy === null ? null : (int) $person->login_accuracy,
                // Only meaningful when it belongs to the latest sign-in.
                'latest' => $person->last_login_at === null || $person->login_located_at?->greaterThanOrEqualTo($person->last_login_at->copy()->subMinute()),
            ],
            'joined' => $person->created_at?->setTimezone($tz)->format('j M Y'),
            'tracking' => [
                'consented' => $person->hasAcceptedTrackingConsent(),
                'on_shift' => (bool) ($shifts->open ?? false),
                'last_seen' => $when($position?->recorded_at),
                'last_seen_ward' => $position?->ward,
                'shifts' => (int) ($shifts->n ?? 0),
                'hours' => round(((float) ($shifts->seconds ?? 0)) / 3600, 1),
            ],
            'places' => array_map(fn ($p) => [
                'place' => collect([$p->ward, $p->lga])->filter()->implode(', ') ?: 'Outside the mapped areas',
                'days' => (int) $p->days,
                'last' => $when($p->last_at),
            ], $places),
            'days' => array_map(fn ($d) => [
                'day' => (string) $d->day,
                'label' => CarbonImmutable::parse($d->day)->format('D j M'),
                'from' => CarbonImmutable::parse($d->first_at, 'UTC')->setTimezone($tz)->format('g:ia'),
                'to' => CarbonImmutable::parse($d->last_at, 'UTC')->setTimezone($tz)->format('g:ia'),
            ], $days),
            'registered' => [
                'total' => (clone $registered)->count(),
                'today' => (clone $registered)->where('member_profiles.created_at', '>=', $today)->count(),
                'last_7_days' => (clone $registered)->where('member_profiles.created_at', '>=', now()->subDays(7))->count(),
                'recent' => $recentRegistered->map(fn ($m) => [
                    'name' => $m->name,
                    'ward' => $m->ward,
                    'when' => $when($m->created_at),
                ]),
            ],
            'engaged' => [
                'activities' => (int) $byKind->sum('n'),
                'households' => (int) $byKind->sum('households'),
                'by_kind' => $byKind->map(fn ($k) => ['label' => LiveOperations::kindLabels()[$k->kind] ?? $k->kind, 'count' => (int) $k->n])->values(),
                'recent' => $recentActivities->map(fn (FieldActivity $a) => [
                    'label' => $a->kind->label(),
                    'households' => $a->households,
                    'note' => $a->note ? mb_strimwidth($a->note, 0, 90, '…') : null,
                    'ward' => $a->ward?->name,
                    'when' => $when($a->recorded_at),
                ]),
            ],
        ];
    }

    /** Their route on one day (?day=YYYY-MM-DD, Nigeria time), footprints at each fix, plus that day's activities, for the map. */
    public function trail(Request $request, User $person, LiveOperations $live): JsonResponse
    {
        $this->authorizeView($request, $person);
        $tz = config('membership.timezone');
        $day = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $request->query('day'))
            ? CarbonImmutable::parse((string) $request->query('day'), $tz)
            : CarbonImmutable::now($tz);

        $trail = $live->trail($person, $day);
        array_push($trail['features'], ...$live->footprints($person, $day));
        $from = $day->startOfDay()->utc();
        $acts = FieldActivity::query()->withCoordinates()->where('user_id', $person->id)
            ->where('recorded_at', '>=', $from)->where('recorded_at', '<', $from->addDay())->get();
        foreach ($acts as $a) {
            $trail['features'][] = [
                'type' => 'Feature',
                'geometry' => ['type' => 'Point', 'coordinates' => [(float) $a->longitude, (float) $a->latitude]],
                'properties' => ['kind' => 'activity', 'label' => $a->kind->label(), 'time' => $a->recorded_at->setTimezone($tz)->format('g:ia')],
            ];
        }

        return response()->json($trail)->setPrivate();
    }

    public static function roleLabel(User $person): string
    {
        if ($person->role === Role::Coordinator) {
            return $person->ward_id ? 'Ward coordinator' : ($person->lga_id ? 'LGA coordinator' : 'State coordinator');
        }

        return ucfirst(site_term('canvasser'));
    }

    /** Coordinators and approved canvassers: any of them for a super admin, their own state's for a state coordinator. */
    private function authorizeView(Request $request, User $person): void
    {
        $viewer = $request->user();
        $isTeam = $person->role === Role::Coordinator
            || ($person->role === Role::Member && $person->memberProfile?->canvasser_status === CanvasserStatus::Approved);
        $inScope = $viewer->isSuperAdmin() || $person->state_id === CommandScope::state($viewer)?->id;

        abort_unless($isTeam && $person->id !== $viewer->id && $inScope, 404);
    }
}
