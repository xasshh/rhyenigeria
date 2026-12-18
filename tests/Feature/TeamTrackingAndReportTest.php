<?php

namespace Tests\Feature;

use App\Models\MemberProfile;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Tests\TestCase;

/** Coordinators share location on shift like canvassers, pin their base, and the command centre reports on the team. */
class TeamTrackingAndReportTest extends TestCase
{
    use RefreshDatabase;

    /** @return array<string, mixed> */
    private function gpsPoint(float $lat = 6.6005, float $lng = 3.3401, ?string $at = null): array
    {
        return ['uuid' => (string) Str::uuid(), 'latitude' => $lat, 'longitude' => $lng, 'accuracy' => 12, 'recorded_at' => $at ?? now()->toIso8601String()];
    }

    public function test_signing_in_records_when(): void
    {
        $user = User::factory()->superAdmin()->create(['password' => 'secret-pass-123']);

        $this->post('/login', ['email' => $user->email, 'password' => 'secret-pass-123']);

        $this->assertNotNull($user->fresh()->last_login_at);
    }

    public function test_a_coordinator_shares_location_on_shift_and_shows_live_to_super_admins(): void
    {
        Event::fake();
        $geo = $this->geography();
        $wardLead = User::factory()->coordinator($geo['wardA'])->create(['name' => 'Ward Lead']);
        $this->actingAs($wardLead);

        $this->get('/coordinator/field')->assertOk()->assertSee('/coordinator/field/consent', false);
        $this->postJson('/coordinator/field/shift')->assertForbidden(); // consent first
        $this->post('/coordinator/field/consent', ['accepted' => 1]);
        $this->postJson('/coordinator/field/shift')->assertCreated();
        $this->postJson('/coordinator/field/locations', ['points' => [$this->gpsPoint()]])->assertOk();

        $admin = User::factory()->superAdmin()->create();
        $live = $this->actingAs($admin)->getJson('/admin/command/live')->assertOk();
        $this->assertSame('Ward coordinator', collect($live->json('agents'))->firstWhere('name', 'Ward Lead')['role']);
        // Who's out now lists them, moving.
        $this->assertSame(['Ward Lead'], collect($live->json('out'))->pluck('name')->all());
        $this->assertSame('active', $live->json('out.0.status'));
        // Their path opens on the live map too, not only polling unit agents'.
        $this->getJson("/admin/live/{$wardLead->id}/trail")->assertOk();

        // Members still cannot use the coordinator routes.
        $this->actingAs(User::factory()->member($geo['wardA'])->create())->get('/coordinator/field')->assertForbidden();
    }

    public function test_a_coordinator_pins_their_base_and_the_map_uses_it(): void
    {
        $geo = $this->geography();
        $lead = User::factory()->coordinator($geo['lga'])->create(['name' => 'Lga Lead']);

        $this->actingAs($lead)->get('/coordinator')->assertOk()->assertSee('Pin my location');
        $this->actingAs($lead)->post('/coordinator/pin', ['latitude' => 6.61, 'longitude' => 3.35])->assertRedirect();

        $this->assertNotNull($lead->fresh()->pinned_at);
        $team = $this->actingAs(User::factory()->superAdmin()->create())->getJson('/admin/command/team')->assertOk();
        $me = collect($team->json('features'))->firstWhere('properties.name', 'Lga Lead');
        $this->assertSame([3.35, 6.61], $me['geometry']['coordinates']);
        $this->assertTrue($me['properties']['exact']);
    }

    public function test_the_report_shows_sign_in_places_registrations_and_engagement(): void
    {
        Event::fake();
        $geo = $this->geography();
        $agent = User::factory()->member($geo['wardA'])->create(['name' => 'Agent Ada', 'last_login_at' => now()->subHour()]);
        MemberProfile::factory()->for($agent)->create(['canvasser_status' => 'approved', 'canvasser_roles' => ['polling_unit_agent']]);
        $this->actingAs($agent)->post('/membership/field/consent', ['accepted' => 1]);
        $this->actingAs($agent)->postJson('/membership/field/shift')->assertCreated();
        $agent->activeShift()->update(['started_at' => now()->subMinutes(10)]);
        $this->actingAs($agent)->postJson('/membership/field/locations', ['points' => [
            $this->gpsPoint(6.6, 3.34, now()->subMinutes(3)->toIso8601String()),
            $this->gpsPoint(6.60003, 3.34002, now()->subMinutes(2)->toIso8601String()), // GPS wobble, about 4 m: no footprint
            $this->gpsPoint(6.6005, 3.3402, now()->subMinute()->toIso8601String()),
        ]])->assertOk();
        $signedUp = User::factory()->member($geo['wardA'])->create(['name' => 'New Member']);
        MemberProfile::factory()->for($signedUp)->create(['registered_by_user_id' => $agent->id]);

        $admin = User::factory()->superAdmin()->create();
        $report = $this->actingAs($admin)->getJson("/admin/command/people/{$agent->id}")->assertOk()
            ->assertJsonPath('name', 'Agent Ada')
            ->assertJsonPath('tracking.on_shift', true)
            ->assertJsonPath('registered.total', 1)
            ->assertJsonPath('registered.recent.0.name', 'New Member');
        $this->assertNotNull($report->json('last_login'));
        $this->assertNotEmpty($report->json('places'));
        $this->assertDatabaseHas('audit_logs', ['action' => 'command_centre.person_viewed', 'user_id' => $admin->id]);

        $day = $report->json('days.0.day');
        $trail = $this->actingAs($admin)->getJson("/admin/command/people/{$agent->id}/trail?day={$day}")->assertOk()
            ->assertJsonPath('features.0.properties.kind', 'trail');
        // Footprints: the first fix marks the start, the last is the latest step, oldest first; the wobble is left out.
        $steps = collect($trail->json('features'))->whereIn('properties.kind', ['start', 'step'])->values();
        $this->assertSame(['start', 'step'], $steps->pluck('properties.kind')->all());
        $this->assertSame([3.34, 6.6], $steps[0]['geometry']['coordinates']);
        $this->assertEquals(1, $steps[1]['properties']['age']);
        $this->assertNotEmpty($steps[1]['properties']['time']);

        // Ordinary members, and people outside the viewer's state, are not reportable.
        $member = User::factory()->member($geo['wardA'])->create();
        MemberProfile::factory()->for($member)->create();
        $this->actingAs($admin)->getJson("/admin/command/people/{$member->id}")->assertNotFound();
    }

    public function test_coordinator_names_open_their_report_page(): void
    {
        $geo = $this->geography();
        $admin = User::factory()->superAdmin()->create();
        $stateLead = User::factory()->coordinator($geo['otherState'])->create(['name' => 'Far State Lead']);
        $wardLead = User::factory()->coordinator($geo['wardA'])->create(['name' => 'Ward Lead']);

        $this->actingAs($admin)->get('/admin/coordinators')->assertOk()->assertSee('/admin/people/'.$stateLead->id, false);
        $this->actingAs($admin)->get('/admin/people/'.$stateLead->id)->assertOk()->assertSee('Far State Lead')->assertSee('Last signed in');

        // A state coordinator sees reports on their own state's team only.
        $myStateLead = User::factory()->coordinator($geo['state'])->create();
        $this->actingAs($myStateLead)->get('/coordinator/team')->assertOk()->assertSee('/coordinator/people/'.$wardLead->id, false);
        $this->actingAs($myStateLead)->get('/coordinator/people/'.$wardLead->id)->assertOk();
        $this->actingAs($myStateLead)->get('/coordinator/people/'.$stateLead->id)->assertNotFound();
    }

    public function test_the_members_map_shows_coordinators_and_polling_unit_agents_as_their_own_markers(): void
    {
        $geo = $this->geography();
        DB::update('UPDATE lgas SET boundary = ST_Multi(ST_MakeEnvelope(3.3, 6.5, 3.4, 6.7, 4326)) WHERE id = ?', [$geo['lga']->id]);
        User::factory()->coordinator($geo['lga'])->create(['name' => 'Lga Lead']);
        User::factory()->coordinator($geo['wardA'])->create(['name' => 'Ward Lead']);
        $agent = User::factory()->member($geo['wardB'])->create(['name' => 'Pinned Agent']);
        MemberProfile::factory()->for($agent)->create(['canvasser_status' => 'approved', 'canvasser_roles' => ['polling_unit_agent'], 'signup_lat' => 6.6, 'signup_lng' => 3.36]);
        $member = User::factory()->member($geo['wardA'])->create(['name' => 'Plain Member']);
        MemberProfile::factory()->for($member)->create(['signup_lat' => 6.6, 'signup_lng' => 3.34]);

        $pins = $this->actingAs(User::factory()->superAdmin()->create())->getJson('/admin/members/map/pins')->assertOk();

        $this->assertSame(['Plain Member'], collect($pins->json('features'))->pluck('properties.name')->all());
        $this->assertEqualsCanonicalizing(['lga', 'ward', 'agent'], collect($pins->json('team'))->pluck('properties.kind')->all());
        $this->assertNotNull(collect($pins->json('team'))->firstWhere('properties.name', 'Ward Lead')['properties']['report']);
    }

    public function test_coordinators_share_where_they_signed_in_once_and_the_report_names_the_place(): void
    {
        $geo = $this->geography();
        DB::update('UPDATE lgas SET boundary = ST_Multi(ST_MakeEnvelope(3.3, 6.5, 3.4, 6.7, 4326)) WHERE id = ?', [$geo['lga']->id]);
        $lead = User::factory()->coordinator($geo['wardA'])->create(['password' => 'secret-pass-123', 'must_change_password' => false]);

        // Signing in flags the next page to ask for the location once.
        $this->post('/login', ['email' => $lead->email, 'password' => 'secret-pass-123'])->assertSessionHas('locate_login');
        $this->followingRedirects()->get('/coordinator')->assertSee('login-location', false);

        $this->postJson('/login-location', ['latitude' => 6.6, 'longitude' => 3.34, 'accuracy' => 15])->assertOk()->assertJsonPath('saved', true);
        // A second send for the same sign-in is ignored.
        $this->postJson('/login-location', ['latitude' => 9.0, 'longitude' => 7.0])->assertJsonPath('saved', false);

        $report = $this->actingAs(User::factory()->superAdmin()->create())->getJson("/admin/command/people/{$lead->id}")->assertOk();
        $this->assertStringContainsString($geo['wardA']->name, $report->json('login_location.place'));
        $this->assertTrue($report->json('login_location.latest'));

        // Ordinary members are never asked.
        $member = User::factory()->member($geo['wardA'])->create();
        MemberProfile::factory()->for($member)->create();
        $this->actingAs($member)->postJson('/login-location', ['latitude' => 6.6, 'longitude' => 3.34])->assertForbidden();
    }

    public function test_x_posts_live_under_settings(): void
    {
        $admin = User::factory()->superAdmin()->create();

        $this->actingAs($admin)->get('/admin/settings')->assertOk()->assertSee('/admin/x-posts', false);
    }
}
