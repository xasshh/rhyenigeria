<?php

namespace App\Models;

use Database\Factories\VoiceCallFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\DB;

/** One call on the campaign phone line. See the create_voice_calls_table migration. */
#[Fillable(['session_id', 'direction', 'channel', 'status', 'note', 'contact_phone', 'contact_user_id', 'operator_id', 'operator_phone'])]
class VoiceCall extends Model
{
    /** @use HasFactory<VoiceCallFactory> */
    use HasFactory;

    public const INBOUND = 'inbound';

    public const OUTBOUND = 'outbound';

    /** Through Africa's Talking. */
    public const LINE = 'line';

    /** operator_phone for a call made or taken on a command centre computer (browser softphone). */
    public const BROWSER = 'browser';

    /** From an operator's own phone, or typed in by whoever answered the hotline. */
    public const PHONE = 'phone';

    /** How an own-phone call went, as the operator reports it, and the status it leaves. */
    public const OUTCOMES = ['reached' => 'completed', 'no_answer' => 'no_answer', 'wrong_number' => 'wrong_number', 'call_later' => 'call_later'];

    /** How the person on an answered call felt, as the operator records it afterwards. */
    public const MOODS = ['supportive' => 'Supportive', 'undecided' => 'Undecided', 'unhappy' => 'Unhappy'];

    /** Statuses that mean someone still has to be called (back). */
    public const FOLLOW_UP = ['missed', 'voicemail', 'no_answer', 'call_later'];

    protected function casts(): array
    {
        return [
            'duration_seconds' => 'integer',
            'cost' => 'decimal:4',
            'answered_at' => 'datetime',
            'ended_at' => 'datetime',
            'handled_at' => 'datetime',
        ];
    }

    public function contact(): BelongsTo
    {
        return $this->belongsTo(User::class, 'contact_user_id');
    }

    public function operator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'operator_id');
    }

    /**
     * Close calls the line never reported the end of, so they stop showing as live: ringing for over
     * 10 minutes (missed if they rang us, failed if we rang out) or "on the line" for over 4 hours.
     */
    public static function closeStale(): void
    {
        static::query()->where('status', 'ringing')->where('created_at', '<', now()->subMinutes(10))
            ->update(['status' => DB::raw("CASE WHEN direction = 'inbound' THEN 'missed' ELSE 'failed' END"), 'ended_at' => now()]);
        static::query()->where('status', 'connected')->where('created_at', '<', now()->subHours(4))
            ->update(['status' => 'completed', 'ended_at' => now()]);
    }

    /** Still going: ringing or talking. */
    public function isLive(): bool
    {
        return in_array($this->status, ['ringing', 'connected'], true);
    }

    /** Someone spoke to the person, so there is feedback to record. */
    public function wasAnswered(): bool
    {
        return $this->status === 'completed';
    }

    /** Nobody has spoken to this person yet (a missed call, a voice message, no answer, "call later"), and nobody has dealt with it. */
    public function needsCallBack(): bool
    {
        return in_array($this->status, self::FOLLOW_UP, true) && $this->handled_at === null;
    }
}
