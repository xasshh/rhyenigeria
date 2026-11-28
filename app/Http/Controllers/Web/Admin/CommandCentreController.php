<?php

namespace App\Http\Controllers\Web\Admin;

use App\Enums\CanvasserRole;
use App\Enums\CanvasserStatus;
use App\Enums\Role;
use App\Http\Controllers\Controller;
use App\Models\Setting;
use App\Models\State;
use App\Models\User;
use App\Models\Ward;
use App\Services\Audit\AuditLogger;
use App\Services\Geo\AreaMap;
use App\Services\Membership\MemberDirectory;
use App\Services\News\NewsWire;
use App\Services\Tracking\LiveOperations;
use App\Services\Voice\AfricasTalkingVoice;
use App\Support\CommandScope;
use App\Support\NigerianPhone;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/**
 * The election command centre: one full-screen, live view of the campaign for the
 * leadership and each state coordinator. Super admins see the whole site; a state coordinator
 * sees only their own state. Every opening is audit-logged.
 * A single-state site watches its LGAs; the national site watches the states.
 */
class CommandCentreController extends Controller
{
    public function index(Request $request, AreaMap $map, AuditLogger $audit, AfricasTalkingVoice $voice): View
    {
        $state = $this->state($request);
        $shapes = $state ? $map->lgas($state) : $map->states();
        $audit->record($request, AuditLogger::COMMAND_CENTRE_OPENED);

        return view('admin.command', [
            'state' => $state,
            'map' => $shapes,
            'areaNoun' => $state ? 'LGA' : 'state',
            'electionDate' => Setting::electionDate(),
            'electionLabel' => Setting::electionLabel(),
            'contactKinds' => self::contactKinds(),
            'line' => [
                'enabled' => $voice->isConfigured(),
                'number' => $voice->number() ? NigerianPhone::format(NigerianPhone::normalise($voice->number()) ?? $voice->number()) : null,
                'deskPhone' => $voice->deskPhone() ? NigerianPhone::format($voice->deskPhone()) : null,
                'url' => staff_route('command.calls'),
                'store' => staff_route('command.calls.store'),
                'handledUrl' => staff_route('command.calls.handled', '__ID__'),
                'outcomeUrl' => staff_route('command.calls.outcome', '__ID__'),
                'directUrl' => staff_route('command.calls.direct'),
                'tokenUrl' => staff_route('command.calls.token'),
                'presenceUrl' => staff_route('command.calls.presence'),
                'incomingUrl' => staff_route('command.calls.incoming'),
                'csrf' => csrf_token(),
                'operatorPhone' => $request->user()->phone,
            ],
            'config' => [
                'feed' => staff_route('command.feed'),
                'contacts' => staff_route('command.contacts'),
                'geo' => staff_route('command.geo'),
                'live' => staff_route('command.live'),
                'team' => staff_route('command.team'),
                'person' => staff_route('command.people.show', '__ID__'),
                'personTrail' => staff_route('command.people.trail', '__ID__'),
                'lineEnabled' => $voice->isConfigured(),
                'area' => staff_route('command.area', '__ID__'),
                'news' => staff_route('command.news'),
                'incidents' => staff_route('command.incidents'),
                'incidentShow' => staff_route('command.incidents.show', '__ID__'),
                'pins' => staff_route('members.map.pins', array_filter(['state_id' => $request->user()->isSuperAdmin() ? $state?->id : null])),
                'style' => config('tracking.command_map_style_url'),
                'areaNoun' => $state ? 'LGA' : 'state',
                'areaList' => collect($shapes['areas'])->map(fn ($a) => ['id' => $a['id'], 'name' => $a['name']])->values(),
                'refreshSeconds' => 30,
                'operator' => $request->user()->name,
                'clearance' => $request->user()->isSuperAdmin() ? 'Super admin' : 'State coordinator',
                'scope' => $state ? $state->name.' State' : 'Nigeria',
                'areasTotal' => count($shapes['areas']),
            ],
        ]);
    }

    public function feed(Request $request, MemberDirectory $directory, LiveOperations $live): JsonResponse
    {
        $viewer = $request->user();
        $state = $this->state($request);
        $members = $directory->query($viewer)->when($state, fn ($q) => $q->where('users.state_id', $state->id));

        $areas = $directory->byArea($members, $state ? 'lga' : 'state')->filter(fn ($a) => $a->id !== null)->values();
        $field = $live->feed($viewer, $state?->id);
        $tz = config('membership.timezone');

        $wardsCovered = (clone $members)->toBase()->whereNotNull('users.ward_id')->distinct()->count('users.ward_id');
        $wardsTotal = $state
            ? Ward::whereHas('lga', fn ($q) => $q->where('state_id', $state->id))->count()
            : Ward::count();

        $recent = (clone $members)->with('lga:id,name', 'ward:id,name')
            ->select('users.id', 'users.name', 'users.lga_id', 'users.ward_id', 'mp.created_at as joined_at', 'mp.registered_by_user_id', 'mp.import_source')
            ->whereNull('mp.import_source')
            ->latest('mp.created_at')->limit(12)->get()
            ->map(fn (User $u) => [
                'name' => $u->publicName(),
                'place' => collect([$u->ward?->name, $u->lga?->name])->filter()->implode(', '),
                'via' => $u->registered_by_user_id ? 'field' : 'web',
                'time' => CarbonImmutable::parse($u->joined_at, 'UTC')->setTimezone($tz)->format('H:i'),
            ]);

        return response()->json([
            'summary' => $directory->summary($members),
            'areas' => $areas->map(fn ($a) => [
                'id' => (int) $a->id, 'name' => $a->name, 'total' => (int) $a->total,
                'today' => (int) $a->today, 'agents' => (int) $a->canvassers,
            ]),
            'coverage' => [
                'wards' => $wardsCovered, 'wards_total' => $wardsTotal,
                'areas' => $areas->where('total', '>', 0)->count(),
            ],
            // Bulk-imported lists would swamp the day they were loaded; the trend shows people signing up.
            'trend' => $directory->perDay((clone $members)->whereNull('mp.import_source'), 30),
            'field' => $field['totals'],
            'activities' => collect($field['activities'])->take(10)->map(fn ($a) => [
                'who' => $a['canvasser'], 'label' => $a['label'], 'ward' => $a['ward'], 'time' => $a['time'],
            ])->values(),
            'recent' => $recent,
            'generated_at' => now()->toIso8601ZuluString(),
        ])->setPrivate();
    }

    /** The live map's shapes: one feature per {$areaNoun}, plus label points. */
    public function geo(Request $request, AreaMap $map): JsonResponse
    {
        return response()->json($map->geojson($this->state($request)))->setPrivate()->setMaxAge(3600);
    }

    /** Where the field team is right now, and what they reported today, for the live map. */
    public function live(Request $request, LiveOperations $live): JsonResponse
    {
        $feed = $live->feed($request->user(), $this->state($request)?->id);
        $placed = array_values(array_filter($feed['canvassers'], fn ($c) => $c['position'] !== null));
        $phones = User::whereIn('id', array_column($placed, 'id'))->pluck('phone', 'id');

        return response()->json([
            'agents' => array_map(fn ($c) => [
                'id' => $c['id'], 'name' => $c['name'], 'role' => $c['role'], 'area' => $c['seen_ward'] ?? $c['area'], 'status' => $c['status'],
                'lat' => $c['position']['latitude'], 'lng' => $c['position']['longitude'],
                'seen' => $c['seen_minutes_ago'], 'households' => $c['households'], 'activities' => $c['activities'],
                'phone' => $phones[$c['id']] ?? null,
            ], $placed),
            'activities' => array_map(fn ($a) => [
                'id' => $a['id'], 'who' => $a['canvasser'], 'kind' => $a['kind'], 'label' => $a['label'], 'ward' => $a['ward'],
                'households' => $a['households'], 'time' => $a['time'], 'lat' => $a['latitude'], 'lng' => $a['longitude'],
            ], $feed['activities']),
            'totals' => $feed['totals'],
        ])->setPrivate();
    }

    /**
     * The campaign team on the live map: state, LGA and ward coordinators and polling unit agents. An agent
     * who pinned their spot shows there; everyone else shows at the middle of their ward (when the ward has a
     * boundary) or their LGA, nudged apart so people in the same place do not sit on top of each other.
     */
    public function team(Request $request): JsonResponse
    {
        $state = $this->state($request);

        $rows = DB::table('users')
            ->leftJoin('member_profiles as mp', 'mp.user_id', '=', 'users.id')
            ->leftJoin('wards', 'wards.id', '=', 'users.ward_id')
            ->leftJoin('lgas', 'lgas.id', '=', 'users.lga_id')
            ->leftJoin('states', 'states.id', '=', 'users.state_id')
            ->where('users.is_active', true)
            ->when($state, fn ($q) => $q->where('users.state_id', $state->id))
            ->where(fn ($q) => $q
                ->where('users.role', Role::Coordinator->value)
                ->orWhere(fn ($agent) => $agent->where('users.role', Role::Member->value)
                    ->where('mp.canvasser_status', CanvasserStatus::Approved->value)
                    ->whereJsonContains('mp.canvasser_roles', CanvasserRole::PollingUnitAgent->value)))
            ->limit(5000)
            ->get([
                'users.id', 'users.name', 'users.role', 'users.phone', 'users.state_id', 'users.lga_id', 'users.ward_id',
                'wards.name as ward', 'lgas.name as lga', 'states.name as state', 'mp.signup_lat', 'mp.signup_lng', 'users.pin_lat', 'users.pin_lng',
                DB::raw('ST_X(ST_PointOnSurface(wards.boundary)) AS ward_lng, ST_Y(ST_PointOnSurface(wards.boundary)) AS ward_lat'),
                DB::raw('ST_X(ST_PointOnSurface(lgas.boundary)) AS lga_lng, ST_Y(ST_PointOnSurface(lgas.boundary)) AS lga_lat'),
                DB::raw('ST_X(ST_PointOnSurface(states.boundary)) AS state_lng, ST_Y(ST_PointOnSurface(states.boundary)) AS state_lat'),
            ]);

        $features = $rows->map(function (object $r) {
            $kind = $r->role === Role::Coordinator->value
                ? ($r->ward_id ? 'ward' : ($r->lga_id ? 'lga' : 'state'))
                : 'agent';

            [$lng, $lat, $exact] = match (true) {
                $kind === 'agent' && $r->signup_lat !== null && $r->signup_lng !== null => [(float) $r->signup_lng, (float) $r->signup_lat, true],
                $kind !== 'agent' && $r->pin_lat !== null && $r->pin_lng !== null => [(float) $r->pin_lng, (float) $r->pin_lat, true],
                $r->ward_lat !== null => [(float) $r->ward_lng, (float) $r->ward_lat, false],
                $r->lga_lat !== null => [(float) $r->lga_lng, (float) $r->lga_lat, false],
                $r->state_lat !== null => [(float) $r->state_lng, (float) $r->state_lat, false],
                default => [null, null, false],
            };
            if ($lat === null) {
                return null;
            }
            if (! $exact && $kind !== 'state') {
                // A steady nudge per person (same spot every load), wider for agents than for coordinators.
                $spread = ['agent' => 0.05, 'ward' => 0.03, 'lga' => 0.015][$kind];
                $lng += (((crc32('x'.$r->id) % 1000) / 1000) - 0.5) * $spread;
                $lat += (((crc32('y'.$r->id) % 1000) / 1000) - 0.5) * $spread;
            }

            return [
                'type' => 'Feature',
                'geometry' => ['type' => 'Point', 'coordinates' => [round($lng, 5), round($lat, 5)]],
                'properties' => [
                    'id' => (int) $r->id,
                    'name' => $r->name,
                    'kind' => $kind,
                    'role' => ['state' => 'State coordinator', 'lga' => 'LGA coordinator', 'ward' => 'Ward coordinator', 'agent' => 'Polling unit agent'][$kind],
                    'area' => collect([$r->ward, $r->lga, $kind === 'state' ? $r->state : null])->filter()->implode(', '),
                    'exact' => $exact,
                    'phone' => $r->phone,
                ],
            ];
        })->filter()->values();

        return response()->json([
            'type' => 'FeatureCollection',
            'features' => $features,
            'counts' => $features->countBy(fn ($f) => $f['properties']['kind']),
        ])->setPrivate();
    }

    /** One {$areaNoun} up close: its wards (or, nationally, a state's LGAs) by members. */
    public function area(Request $request, int $id, MemberDirectory $directory): JsonResponse
    {
        $state = $this->state($request);
        $members = $directory->query($request->user());
        if ($state) {
            abort_unless(DB::table('lgas')->where('id', $id)->where('state_id', $state->id)->exists(), 404);
            $parts = $directory->byArea((clone $members)->where('users.lga_id', $id), 'ward');
        } else {
            abort_unless(State::whereKey($id)->exists(), 404);
            $parts = $directory->byArea((clone $members)->where('users.state_id', $id), 'lga');
        }

        return response()->json([
            'noun' => $state ? 'ward' : 'LGA',
            'parts' => $parts->filter(fn ($p) => $p->id !== null)->take(12)->map(fn ($p) => [
                'name' => $p->name, 'total' => (int) $p->total, 'today' => (int) $p->today, 'agents' => (int) $p->canvassers,
            ])->values(),
            'unplaced' => (int) ($parts->firstWhere('id', null)?->total ?? 0),
        ])->setPrivate();
    }

    public function news(Request $request, NewsWire $wire): JsonResponse
    {
        // A state coordinator on the national site gets news about their own state.
        $state = $this->state($request);
        $topics = $state && ! site_state_code() ? [
            $state->name => "\"{$state->name} State\" when:3d",
            'Elections' => "{$state->name} (INEC OR election OR PVC OR \"voter registration\") when:7d",
            'National' => 'INEC OR "2027 election" when:3d',
        ] : null;

        return response()->json($wire->headlines($topics))->setPrivate();
    }

    /** Who each kind of contact is; the SQL decides the kind once so filters, counts and labels agree. */
    private const KIND_SQL = <<<'SQL'
        CASE
            WHEN users.role = 'coordinator' AND users.ward_id IS NOT NULL THEN 'ward_coordinator'
            WHEN users.role = 'coordinator' AND users.lga_id IS NOT NULL THEN 'lga_coordinator'
            WHEN users.role = 'coordinator' THEN 'state_coordinator'
            WHEN mp.canvasser_status = 'approved' THEN 'agent'
            ELSE 'member'
        END
        SQL;

    /** @return array<string, string> */
    public static function contactKinds(): array
    {
        return [
            'state_coordinator' => 'State coordinator',
            'lga_coordinator' => 'LGA coordinator',
            'ward_coordinator' => 'Ward coordinator',
            'agent' => site_term('Canvasser'),
            'member' => 'Member',
        ];
    }

    /**
     * The call desk: coordinators, agents and members with their phone numbers, to call or
     * WhatsApp from the command centre. Every search is audit-logged.
     */
    public function contacts(Request $request, AuditLogger $audit): JsonResponse
    {
        $data = $request->validate([
            'kind' => ['nullable', Rule::in(array_keys(self::contactKinds()))],
            'lga_id' => ['nullable', 'integer'],
            'q' => ['nullable', 'string', 'max:80'],
            'page' => ['nullable', 'integer', 'min:1', 'max:500'],
        ]);
        $state = $this->state($request);
        $perPage = 30;
        $page = (int) ($data['page'] ?? 1);

        $base = User::query()
            ->leftJoin('member_profiles as mp', 'mp.user_id', '=', 'users.id')
            ->where('users.is_active', true)
            ->whereNotNull('users.phone')
            ->whereIn('users.role', [Role::Coordinator->value, Role::Member->value])
            ->when($state, fn (Builder $q) => $q->where('users.state_id', $state->id))
            ->when($data['lga_id'] ?? null, fn (Builder $q, $id) => $q->where('users.lga_id', $id))
            ->when(filled($data['q'] ?? null), function (Builder $q) use ($data) {
                $term = trim($data['q']);
                $digits = ltrim(preg_replace('/\D+/', '', $term), '0');
                $q->where(function (Builder $w) use ($term, $digits) {
                    $w->where('users.name', 'ilike', '%'.addcslashes($term, '%_\\').'%')
                        ->orWhere('mp.member_number', 'ilike', '%'.addcslashes($term, '%_\\').'%');
                    if (strlen($digits) >= 4) {
                        $w->orWhere('users.phone', 'like', '%'.$digits.'%');
                    }
                });
            });

        $counts = (clone $base)->toBase()->selectRaw(self::KIND_SQL.' AS kind, count(*) AS n')->groupBy(DB::raw('1'))->pluck('n', 'kind')->map(fn ($n) => (int) $n);

        $kinds = array_keys(self::contactKinds());
        $rows = (clone $base)
            ->when($data['kind'] ?? null, fn (Builder $q, $kind) => $q->whereRaw(self::KIND_SQL.' = ?', [$kind]))
            ->leftJoin('lgas', 'lgas.id', '=', 'users.lga_id')
            ->leftJoin('wards', 'wards.id', '=', 'users.ward_id')
            ->select('users.id', 'users.name', 'users.phone', 'users.role', 'mp.whatsapp_phone', 'mp.member_number', 'lgas.name as lga', 'wards.name as ward')
            ->selectRaw(self::KIND_SQL.' AS kind')
            ->selectRaw('EXISTS (SELECT 1 FROM shifts s WHERE s.user_id = users.id AND s.ended_at IS NULL) AS on_shift')
            // Leaders first, agents on shift before the rest, then by name.
            ->orderByRaw('array_position(?::text[], '.self::KIND_SQL.')', ['{'.implode(',', $kinds).'}'])
            ->orderByRaw('on_shift DESC')
            ->orderBy('users.name')
            ->offset(($page - 1) * $perPage)->limit($perPage + 1)
            ->get();

        if ($page === 1) {
            $audit->record($request, AuditLogger::COMMAND_CONTACTS_SEARCHED, null, array_filter([
                'kind' => $data['kind'] ?? null, 'lga_id' => $data['lga_id'] ?? null, 'q' => $data['q'] ?? null,
            ]));
        }

        $labels = self::contactKinds();

        return response()->json([
            'counts' => $counts,
            'total' => $counts->sum(),
            'has_more' => $rows->count() > $perPage,
            'contacts' => $rows->take($perPage)->map(fn ($r) => [
                'id' => (int) $r->id,
                'name' => $r->name,
                'kind' => $r->kind,
                'label' => $labels[$r->kind] ?? 'Member',
                'area' => collect([$r->ward, $r->lga])->filter()->implode(', ') ?: null,
                'phone' => $r->phone,
                'phone_display' => NigerianPhone::format($r->phone),
                'whatsapp' => ltrim($r->whatsapp_phone ?: $r->phone, '+'),
                'on_shift' => (bool) $r->on_shift,
                'profile' => $r->role === Role::Member ? staff_route('members.show', $r->id) : null,
            ])->values(),
        ])->setPrivate();
    }

    private function state(Request $request): ?State
    {
        return CommandScope::state($request->user());
    }
}
