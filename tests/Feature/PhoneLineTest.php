<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\MemberProfile;
use App\Models\User;
use App\Models\VoiceCall;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class PhoneLineTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.africastalking' => [
            'username' => 'rhye', 'api_key' => 'test-key', 'voice_number' => '+2342017001234',
            'forward_to' => '', 'webhook_token' => 'secret-token', 'greeting' => null,
        ]]);
    }

    public function test_placing_a_call_rings_the_operator_then_connects_the_contact(): void
    {
        config(['services.africastalking.forward_to' => '0803 000 0001, 08030000002']); // the command centre desk phone(s)
        Http::fake(['voice.africastalking.com/call' => Http::response(['entries' => [['phoneNumber' => '+2348030000001', 'status' => 'Queued', 'sessionId' => 'ATVId_abc']], 'errorMessage' => 'None'])]);
        $admin = User::factory()->superAdmin()->create();
        $contact = User::factory()->coordinator()->create(['phone' => '+2348031112222']);

        // No number is entered — clicking Call just rings the desk phone (first forward_to).
        $this->actingAs($admin)->postJson('/admin/command/calls', ['user_id' => $contact->id])
            ->assertOk()->assertJsonPath('message', fn ($m) => str_contains($m, 'is ringing'));

        Http::assertSent(fn (ClientRequest $r) => $r['to'] === '+2348030000001' && $r['from'] === '+2342017001234' && $r->hasHeader('apiKey', 'test-key'));
        $this->assertDatabaseHas('voice_calls', ['session_id' => 'ATVId_abc', 'operator_phone' => '+2348030000001']);
        $this->assertDatabaseHas('voice_calls', ['session_id' => 'ATVId_abc', 'direction' => 'outbound', 'status' => 'ringing', 'contact_phone' => '+2348031112222', 'operator_id' => $admin->id]);
        $this->assertDatabaseHas('audit_logs', ['action' => 'command_centre.call_placed', 'user_id' => $admin->id]);

        // The operator answers: AT asks what to do and we dial the contact.
        $this->post('/api/webhooks/voice/secret-token', ['sessionId' => 'ATVId_abc', 'isActive' => '1', 'direction' => 'Outbound'])
            ->assertOk()->assertSee('<Dial phoneNumbers="+2348031112222"', false);

        $this->post('/api/webhooks/voice/secret-token', ['sessionId' => 'ATVId_abc', 'isActive' => '0', 'dialDurationInSeconds' => '75', 'amount' => '12.5', 'currencyCode' => 'NGN', 'recordingUrl' => 'https://rec.example/a.mp3'])->assertOk();
        $this->assertDatabaseHas('voice_calls', ['session_id' => 'ATVId_abc', 'status' => 'completed', 'duration_seconds' => 75, 'recording_url' => 'https://rec.example/a.mp3']);
    }

    public function test_a_call_into_the_line_shows_live_then_as_a_missed_call_to_return(): void
    {
        $admin = User::factory()->superAdmin()->create();
        $caller = User::factory()->role(Role::Member)->create(['phone' => '+2348035556666', 'name' => 'Musa Bello']);

        $this->post('/api/webhooks/voice/secret-token', ['sessionId' => 'ATVId_in', 'isActive' => '1', 'direction' => 'Inbound', 'callerNumber' => '+2348035556666'])
            ->assertOk()->assertSee('<Record', false);

        $this->actingAs($admin)->getJson('/admin/command/calls')
            ->assertJsonPath('calls.0.name', 'Musa Bello')->assertJsonPath('calls.0.live', true);

        $this->post('/api/webhooks/voice/secret-token', ['sessionId' => 'ATVId_in', 'isActive' => '0', 'durationInSeconds' => '4']);
        $this->actingAs($admin)->getJson('/admin/command/calls')
            ->assertJsonPath('calls.0.status', 'missed')->assertJsonPath('calls.0.needs_call_back', true)->assertJsonPath('waiting', 1);

        $call = VoiceCall::firstWhere('session_id', 'ATVId_in');
        $this->assertSame($caller->id, $call->contact_user_id);
        $this->actingAs($admin)->patchJson("/admin/command/calls/{$call->id}/handled")->assertOk();
        $this->actingAs($admin)->getJson('/admin/command/calls')->assertJsonPath('waiting', 0);
    }

    public function test_calls_the_line_never_closed_stop_showing_as_live(): void
    {
        $admin = User::factory()->superAdmin()->create();
        $out = VoiceCall::factory()->create(['direction' => VoiceCall::OUTBOUND, 'status' => 'ringing', 'operator_phone' => '+2348024518586']);
        $in = VoiceCall::factory()->create(['status' => 'ringing']);
        $talking = VoiceCall::factory()->create(['status' => 'connected']);
        VoiceCall::query()->whereKey([$out->id, $in->id])->update(['created_at' => now()->subMinutes(11)]);
        $talking->forceFill(['created_at' => now()->subHours(5)])->save();
        $ringingNow = VoiceCall::factory()->create(['status' => 'ringing']);

        $calls = collect($this->actingAs($admin)->getJson('/admin/command/calls')->assertOk()->json('calls'))->keyBy('id');

        $this->assertSame('failed', $calls[$out->id]['status']);
        $this->assertSame('missed', $calls[$in->id]['status']);
        $this->assertTrue($calls[$in->id]['needs_call_back']);
        $this->assertSame('completed', $calls[$talking->id]['status']);
        $this->assertTrue($calls[$ringingNow->id]['live']);
        $this->assertSame(1, $calls->where('live', true)->count());
    }

    public function test_calls_into_the_line_ring_the_forwarding_phones_when_set(): void
    {
        config(['services.africastalking.forward_to' => '08030000009, +2348030000008']);

        $this->post('/api/webhooks/voice/secret-token', ['sessionId' => 'ATVId_fw', 'isActive' => '1', 'direction' => 'Inbound', 'callerNumber' => '+2348099990000'])
            ->assertOk()->assertSee('phoneNumbers="+2348030000009,+2348030000008"', false)
            // A voice-message prompt follows, for when nobody picks up.
            ->assertSee('<Record', false);

        // If AT comes back while the call is still open, nobody answered: take a message instead of ringing again.
        $this->post('/api/webhooks/voice/secret-token', ['sessionId' => 'ATVId_fw', 'isActive' => '1', 'direction' => 'Inbound', 'callerNumber' => '+2348099990000'])
            ->assertOk()->assertSee('nobody could take your call')->assertSee('<Record', false)->assertDontSee('<Dial', false);
    }

    public function test_the_webhook_needs_the_secret_and_only_super_admins_use_the_line(): void
    {
        $this->post('/api/webhooks/voice/wrong', ['sessionId' => 'x', 'isActive' => '1'])->assertNotFound();
        $this->assertDatabaseCount('voice_calls', 0);

        $coordinator = User::factory()->coordinator()->create();
        $this->actingAs($coordinator)->getJson('/admin/command/calls')->assertForbidden();
        $this->actingAs($coordinator)->postJson('/admin/command/calls', ['user_id' => $coordinator->id])->assertForbidden();
    }

    public function test_without_the_line_set_up_the_call_desk_says_so(): void
    {
        config(['services.africastalking.api_key' => null]);
        $admin = User::factory()->superAdmin()->create();

        $this->actingAs($admin)->get('/admin/command/call-centre')->assertSee('not connected yet');
        $this->actingAs($admin)->postJson('/admin/command/calls', ['user_id' => 1])->assertStatus(503);
    }

    public function test_the_call_centre_is_its_own_page_and_the_command_centre_links_to_it(): void
    {
        $admin = User::factory()->superAdmin()->create();

        $this->actingAs($admin)->get('/admin/command')->assertOk()
            ->assertSee('/admin/command/call-centre', false)->assertSee('Call centre · today')->assertDontSee('Call desk · direct line');
        $this->actingAs($admin)->get('/admin/command/call-centre')->assertOk()
            ->assertSee('Call desk · direct line')->assertSee('Phone line');
        $this->assertDatabaseHas('audit_logs', ['user_id' => $admin->id, 'action' => 'command_centre.call_centre_opened']);
    }

    public function test_feedback_on_an_answered_call_feeds_the_mood_summary_and_the_map(): void
    {
        $geo = $this->geography();
        $admin = User::factory()->superAdmin()->create();
        $member = User::factory()->member($geo['wardA'])->create(['name' => 'Musa Bello', 'phone' => '+2348031112222']);
        MemberProfile::factory()->for($member)->create(['signup_lat' => 10.5, 'signup_lng' => 7.4]);
        $call = VoiceCall::create(['direction' => 'outbound', 'status' => 'completed', 'contact_phone' => $member->phone, 'contact_user_id' => $member->id, 'operator_id' => $admin->id]);
        VoiceCall::create(['direction' => 'inbound', 'status' => 'missed', 'contact_phone' => '+2348039998888']);

        $this->actingAs($admin)->patchJson("/admin/command/calls/{$call->id}/feedback", ['mood' => 'happy'])->assertJsonValidationErrors('mood');
        $this->actingAs($admin)->patchJson("/admin/command/calls/{$call->id}/feedback", ['mood' => 'supportive', 'note' => 'Will mobilise his street'])->assertOk();

        $this->actingAs($admin)->getJson('/admin/command/calls')->assertOk()
            ->assertJsonPath('summary.total', 2)->assertJsonPath('summary.answered', 1)->assertJsonPath('summary.inbound', 1)
            ->assertJsonPath('summary.moods.supportive', 1)->assertJsonPath('summary.feedback.0.note', 'Will mobilise his street')
            ->assertJsonPath('calls.1.mood', 'supportive');

        // On the map at the member's pin; the unknown caller has nowhere to go.
        $this->actingAs($admin)->getJson('/admin/command/calls/map')->assertOk()
            ->assertJsonCount(1, 'features')
            ->assertJsonPath('features.0.geometry.coordinates', [7.4, 10.5])
            ->assertJsonPath('features.0.properties.state', 'supportive')
            ->assertJsonPath('features.0.properties.name', 'Musa Bello');
    }

    public function test_the_phone_line_has_its_own_rate_limits(): void
    {
        $admin = User::factory()->superAdmin()->create();

        // The page's own polling must not use up the allowance for placing calls or starting headset calling.
        for ($i = 0; $i < 40; $i++) {
            $this->actingAs($admin)->getJson('/admin/command/calls')->assertOk();
        }
        $this->actingAs($admin)->postJson('/admin/command/calls/presence', ['online' => true])->assertOk();
    }

    public function test_a_call_from_the_operators_own_phone_is_logged_and_its_outcome_kept(): void
    {
        config(['services.africastalking.api_key' => null]);
        $admin = User::factory()->superAdmin()->create();
        $contact = User::factory()->coordinator()->create(['phone' => '+2348031112222', 'name' => 'Hauwa Musa']);

        $id = $this->actingAs($admin)->postJson('/admin/command/calls/direct', ['user_id' => $contact->id])->assertOk()->json('id');
        $this->actingAs($admin)->getJson('/admin/command/calls')
            ->assertJsonPath('calls.0.status', 'dialled')->assertJsonPath('calls.0.channel', 'phone')->assertJsonPath('calls.0.name', 'Hauwa Musa');

        $this->actingAs($admin)->patchJson("/admin/command/calls/{$id}/outcome", ['outcome' => 'call_later', 'note' => 'At a rally, try after 6'])->assertOk();
        $this->actingAs($admin)->getJson('/admin/command/calls')
            ->assertJsonPath('calls.0.status', 'call_later')->assertJsonPath('calls.0.needs_call_back', true)->assertJsonPath('waiting', 1);

        // Calling again from the follow-up deals with it.
        $this->actingAs($admin)->postJson('/admin/command/calls/direct', ['call_id' => $id])->assertOk();
        $this->actingAs($admin)->getJson('/admin/command/calls')->assertJsonPath('waiting', 0);
        $this->assertDatabaseHas('audit_logs', ['action' => 'command_centre.call_placed', 'user_id' => $admin->id]);

        $this->actingAs($admin)->patchJson("/admin/command/calls/{$id}/outcome", ['outcome' => 'nonsense'])->assertUnprocessable();
    }

    public function test_a_call_to_the_hotline_is_typed_in_and_matched_to_the_member(): void
    {
        $admin = User::factory()->superAdmin()->create();
        $member = User::factory()->role(Role::Member)->create(['phone' => '+2348035556666', 'name' => 'Musa Bello']);

        $this->actingAs($admin)->postJson('/admin/command/calls/incoming', ['phone' => '0803 555 6666', 'answered' => false, 'note' => 'Wants to volunteer'])
            ->assertOk()->assertJsonPath('name', 'Musa Bello');
        $this->assertDatabaseHas('voice_calls', ['direction' => 'inbound', 'channel' => 'phone', 'status' => 'missed', 'contact_user_id' => $member->id, 'note' => 'Wants to volunteer']);

        $this->actingAs($admin)->postJson('/admin/command/calls/incoming', ['phone' => '12345', 'answered' => true])->assertUnprocessable();
        $this->actingAs(User::factory()->coordinator()->create())->postJson('/admin/command/calls/incoming', ['phone' => '08035556666', 'answered' => true])->assertForbidden();
    }

    public function test_a_line_test_call_plays_a_message(): void
    {
        Http::fake(['voice.africastalking.com/call' => Http::response(['entries' => [['status' => 'Queued', 'sessionId' => 'ATVId_test']]])]);

        $this->artisan('voice:test', ['phone' => '0803 000 0001'])->assertSuccessful();
        $this->post('/api/webhooks/voice/secret-token', ['sessionId' => 'ATVId_test', 'isActive' => '1', 'direction' => 'Outbound'])
            ->assertOk()->assertSee('<Say>', false)->assertDontSee('<Dial', false);
        $this->post('/api/webhooks/voice/secret-token', ['sessionId' => 'ATVId_test', 'isActive' => '0', 'durationInSeconds' => '9']);
        // A repeated end-of-call report keeps it completed.
        $this->post('/api/webhooks/voice/secret-token', ['sessionId' => 'ATVId_test', 'isActive' => '0', 'durationInSeconds' => '9']);

        $this->assertDatabaseHas('voice_calls', ['session_id' => 'ATVId_test', 'status' => 'completed', 'contact_phone' => '+2348030000001']);
    }

    public function test_a_voice_message_stays_a_voice_message_when_the_report_repeats(): void
    {
        $admin = User::factory()->superAdmin()->create();
        $this->post('/api/webhooks/voice/secret-token', ['sessionId' => 'ATVId_vm', 'isActive' => '1', 'direction' => 'Inbound', 'callerNumber' => '+2348099990000']);
        $this->post('/api/webhooks/voice/secret-token', ['sessionId' => 'ATVId_vm', 'isActive' => '0', 'durationInSeconds' => '39', 'recordingUrl' => 'https://rec.example/vm.mp3']);
        $this->post('/api/webhooks/voice/secret-token', ['sessionId' => 'ATVId_vm', 'isActive' => '0', 'durationInSeconds' => '39']);

        $this->actingAs($admin)->getJson('/admin/command/calls')
            ->assertJsonPath('calls.0.status', 'voicemail')
            ->assertJsonPath('calls.0.recording', 'https://rec.example/vm.mp3')
            ->assertJsonPath('calls.0.needs_call_back', true);
    }

    public function test_the_recording_sent_mid_call_is_kept_and_the_caller_is_thanked(): void
    {
        $admin = User::factory()->superAdmin()->create();
        $this->post('/api/webhooks/voice/secret-token', ['sessionId' => 'ATVId_mid', 'isActive' => '1', 'direction' => 'Inbound', 'callerNumber' => '+2348099990000'])
            ->assertSee('<Record', false);
        // After the beep and #, AT reports the recording while the call is still active.
        $this->post('/api/webhooks/voice/secret-token', ['sessionId' => 'ATVId_mid', 'isActive' => '1', 'direction' => 'Inbound', 'callerNumber' => '+2348099990000', 'recordingUrl' => 'https://rec.example/mid.mp3'])
            ->assertSee('Your message has been received')->assertDontSee('<Record', false);
        // Then the end-of-call report, without the recording.
        $this->post('/api/webhooks/voice/secret-token', ['sessionId' => 'ATVId_mid', 'isActive' => '0', 'durationInSeconds' => '52', 'dialDurationInSeconds' => '1']);

        $this->actingAs($admin)->getJson('/admin/command/calls')
            ->assertJsonPath('calls.0.status', 'voicemail')
            ->assertJsonPath('calls.0.recording', 'https://rec.example/mid.mp3')
            ->assertJsonPath('calls.0.duration', 52);
    }
}
