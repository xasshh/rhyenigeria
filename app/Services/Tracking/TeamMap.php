<?php

namespace App\Services\Tracking;

use App\Enums\CanvasserRole;
use App\Enums\CanvasserStatus;
use App\Enums\Role;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The campaign team as map points: state, LGA and ward coordinators and polling unit agents. Anyone who
 * pinned their spot shows there; everyone else at the middle of their ward (when it has a boundary) or
 * LGA, nudged apart so people in the same place do not sit on top of each other.
 */
class TeamMap
{
    /**
     * @param  ?User  $within  a coordinator: only the team inside their own area
     * @return Collection<int, array<string, mixed>>
     */
    public function features(?int $stateId, ?User $within = null): Collection
    {
        $level = $within?->isCoordinator() ? $within->areaLevel() : null;

        $rows = DB::table('users')
            ->leftJoin('member_profiles as mp', 'mp.user_id', '=', 'users.id')
            ->leftJoin('wards', 'wards.id', '=', 'users.ward_id')
            ->leftJoin('lgas', 'lgas.id', '=', 'users.lga_id')
            ->leftJoin('states', 'states.id', '=', 'users.state_id')
            ->where('users.is_active', true)
            ->when($stateId, fn ($q) => $q->where('users.state_id', $stateId))
            ->when($level, fn ($q) => $q->where('users.'.$level->column(), $within->getAttribute($level->column())))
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

        return $features;
    }
}
