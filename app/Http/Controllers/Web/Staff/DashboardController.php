<?php

namespace App\Http\Controllers\Web\Staff;

use App\Http\Controllers\Controller;
use App\Models\State;
use App\Services\Geo\AreaMap;
use App\Services\Membership\Leaderboard;
use App\Services\Membership\MemberDirectory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/** The state dashboard: a coordinator's own area, or any state for a super admin. */
class DashboardController extends Controller
{
    public function coordinator(Request $request, MemberDirectory $directory, AreaMap $map, Leaderboard $leaderboard): View
    {
        $viewer = $request->user()->load('state', 'lga', 'ward');
        $states = $viewer->state_id ? $leaderboard->states() : [];

        return $this->render($directory, $directory->query($viewer), $viewer->ward?->name ?? $viewer->lga?->name ?? $viewer->state?->name, $viewer->state_id === null, null, $viewer->state ? $map->lgas($viewer->state) : null)
            ->with('standing', (collect($states)->firstWhere('id', $viewer->state_id) ?? []) + ['of' => count($states)]);
    }

    /** A coordinator pins where they are based, so they show at that spot on the command centre map. */
    public function pin(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'latitude' => ['required', 'numeric', 'between:-90,90'],
            'longitude' => ['required', 'numeric', 'between:-180,180'],
        ]);

        $request->user()->forceFill([
            'pin_lat' => round((float) $data['latitude'], 6),
            'pin_lng' => round((float) $data['longitude'], 6),
            'pinned_at' => now(),
        ])->save();

        return back()->with('status', 'Your location is pinned. Thank you.');
    }

    public function state(Request $request, State $state, MemberDirectory $directory, AreaMap $map): View
    {
        $members = $directory->query($request->user())->where('users.state_id', $state->id);

        return $this->render($directory, $members, $state->name, false, $state, $map->lgas($state));
    }

    /**
     * @param  array{viewBox: string, areas: list<array<string, mixed>>}|null  $lgaMap
     */
    private function render(MemberDirectory $directory, Builder $members, ?string $areaName, bool $unassigned, ?State $state = null, ?array $lgaMap = null): View
    {
        return view('staff.dashboard', [
            'lgaMap' => $lgaMap,
            'areaName' => $areaName,
            'unassigned' => $unassigned,
            'state' => $state,
            'summary' => $directory->summary($members),
            'byLga' => $directory->byArea($members, 'lga'),
            'byWard' => $directory->byArea($members, 'ward')->take(50),
            'gender' => $directory->breakdown($members, 'gender'),
            'ages' => $directory->breakdown($members, 'age_range'),
            'trend' => $directory->perDay($members, 30),
        ]);
    }
}
