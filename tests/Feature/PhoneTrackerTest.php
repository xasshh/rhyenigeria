<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Tests\TestCase;

/**
 * The phone tracking app (Traccar Client): a coordinator makes a code on Field work,
 * types it into the app, and the app's reports land on the map like website points.
 */
class PhoneTrackerTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Event::fake(); // no live broadcasts in tests
    }

    private function codeFor(User $user): string
    {
        $this->actingAs($user)->post('/coordinator/field/tracker-code')->assertRedirect()->assertSessionHas('tracker_code');
        auth()->logout();

        return session('tracker_code');
    }

    public function test_the_app_reports_with_the_code_start_a_shift_and_move_the_live_position(): void
    {
        $geo = $this->geography();
        $coordinator = User::factory()->coordinator($geo['state'])->consented()->create();
        $code = $this->codeFor($coordinator);

        // Old style: query parameters, unix seconds.
        $this->postJson('/api/tracking/phone?id='.strtolower($code).'&lat=10.5105&lon=7.4165&accuracy=12&timestamp='.now()->subMinute()->timestamp)
            ->assertOk()->assertJson(['stored' => 1]);
        $this->assertNotNull($coordinator->activeShift()->first());

        // New style: JSON body, ISO time, a batch saved while offline; repeats are stored once.
        $at = now()->toIso8601ZuluString();
        $body = ['device_id' => $code, 'location' => [
            ['timestamp' => $at, 'coords' => ['latitude' => 10.52, 'longitude' => 7.42, 'accuracy' => 8]],
            ['timestamp' => $at, 'coords' => ['latitude' => 10.52, 'longitude' => 7.42, 'accuracy' => 8]],
        ]];
        $this->postJson('/api/tracking/phone', $body)->assertOk()->assertJson(['stored' => 1, 'duplicates' => 1]);

        $this->assertDatabaseCount('location_points', 2);
        $this->assertDatabaseHas('agent_positions', ['user_id' => $coordinator->id]);
        $this->get('/coordinator/field')->assertDontSee($code); // shown only once
    }

    public function test_wrong_old_or_withdrawn_codes_are_refused(): void
    {
        $geo = $this->geography();
        $coordinator = User::factory()->coordinator($geo['state'])->consented()->create();
        $report = fn (string $code) => $this->postJson('/api/tracking/phone', ['id' => $code, 'lat' => 10.5, 'lon' => 7.4]);

        $report('ABCDEFGHJK')->assertNotFound();

        $old = $this->codeFor($coordinator);
        $new = $this->codeFor($coordinator);
        $report($old)->assertNotFound();
        $report($new)->assertOk();

        $this->actingAs($coordinator)->delete('/coordinator/field/consent')->assertRedirect();
        auth()->logout();
        $report($new)->assertNotFound();
        $this->assertDatabaseCount('location_points', 1);
    }

    public function test_the_campaign_app_gets_its_code_directly(): void
    {
        $geo = $this->geography();
        $coordinator = User::factory()->coordinator($geo['state'])->consented()->create();

        $data = $this->actingAs($coordinator)->postJson('/coordinator/field/tracker-code')->assertOk()->json();
        $this->assertSame(route('tracking.phone'), $data['url']);
        auth()->logout();

        $this->postJson('/api/tracking/phone', ['device_id' => $data['code'], 'location' => [
            ['timestamp' => now()->getTimestampMs(), 'coords' => ['latitude' => 10.5, 'longitude' => 7.4, 'accuracy' => 5], 'battery' => ['level' => 0.8]],
        ]])->assertOk()->assertJson(['stored' => 1]);
    }

    public function test_a_code_needs_consent_first(): void
    {
        $geo = $this->geography();
        $coordinator = User::factory()->coordinator($geo['state'])->create();

        $this->actingAs($coordinator)->post('/coordinator/field/tracker-code')->assertForbidden();
    }
}
