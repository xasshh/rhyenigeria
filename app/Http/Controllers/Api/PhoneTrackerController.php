<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Shift;
use App\Models\User;
use App\Services\Tracking\LocationIngestor;
use App\Support\TrackerCode;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Positions from a GPS tracking app on the person's own phone (Traccar Client), which
 * keeps reporting with the screen off. The app speaks the OsmAnd protocol: either query
 * parameters (?id=CODE&lat=..&lon=..&timestamp=..) or, in newer versions, a JSON body
 * ({"device_id": CODE, "location": {...} or [...]}). The "device identifier" is the
 * person's tracker code from their Field work page.
 *
 * Turning the app on is the person's own act, so a report starts a shift if none is
 * running; points go through the same LocationIngestor as the website and the API.
 */
class PhoneTrackerController extends Controller
{
    public function __invoke(Request $request, LocationIngestor $ingestor): JsonResponse
    {
        $code = (string) ($request->input('device_id') ?? $request->input('id') ?? $request->input('location.extras.device_id') ?? '');
        $user = TrackerCode::findUser($code);

        if ($user === null || ! $user->is_active || ! $user->canShareLocation()) {
            return response()->json(['message' => 'Unknown tracker code.'], 404);
        }
        if (! $user->hasAcceptedTrackingConsent()) {
            return response()->json(['message' => 'Location sharing is off: accept the notice on the Field work page first.'], 403);
        }

        $points = $this->points($request, $user);
        if ($points === []) {
            return response()->json(['message' => 'No position in the report.'], 422);
        }

        $this->ensureShift($user, min(array_column($points, 'at')));

        $result = $ingestor->ingest($user, array_map(fn ($p) => array_diff_key($p, ['at' => true]), $points));

        return response()->json($result);
    }

    /** @return list<array{uuid: string, latitude: float, longitude: float, accuracy: ?float, recorded_at: string, at: CarbonImmutable}> */
    private function points(Request $request, User $user): array
    {
        $location = $request->input('location');
        $raw = is_array($location)
            ? (array_is_list($location) ? $location : [$location])
            : [['coords' => ['latitude' => $request->input('lat'), 'longitude' => $request->input('lon'), 'accuracy' => $request->input('accuracy')], 'timestamp' => $request->input('timestamp')]];

        $points = [];
        foreach (array_slice($raw, 0, (int) config('tracking.max_batch_size')) as $item) {
            $lat = data_get($item, 'coords.latitude');
            $lng = data_get($item, 'coords.longitude');
            $at = $this->time(data_get($item, 'timestamp'));
            if (! is_numeric($lat) || ! is_numeric($lng) || abs((float) $lat) > 90 || abs((float) $lng) > 180 || $at === null) {
                continue;
            }
            $accuracy = data_get($item, 'coords.accuracy');
            $hash = md5('phone|'.$user->id.'|'.$at->getTimestampMs());

            $points[] = [
                'uuid' => substr($hash, 0, 8).'-'.substr($hash, 8, 4).'-'.substr($hash, 12, 4).'-'.substr($hash, 16, 4).'-'.substr($hash, 20, 12),
                'latitude' => (float) $lat,
                'longitude' => (float) $lng,
                'accuracy' => is_numeric($accuracy) && $accuracy >= 0 ? min((float) $accuracy, 100000.0) : null,
                'recorded_at' => $at->toIso8601String(),
                'at' => $at,
            ];
        }

        return $points;
    }

    /** Unix seconds, milliseconds, or an ISO date; missing means now. */
    private function time(mixed $value): ?CarbonImmutable
    {
        try {
            if ($value === null || $value === '') {
                return CarbonImmutable::now('UTC');
            }
            if (is_numeric($value)) {
                $number = (float) $value;

                return CarbonImmutable::createFromTimestampMsUTC((int) ($number > 1e12 ? $number : $number * 1000));
            }

            return CarbonImmutable::parse((string) $value)->utc();
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * Start a shift when the app reports and none is running. It is back-dated to the
     * earliest point (saved while offline), but never before the previous shift ended
     * or more than 12 hours back.
     */
    private function ensureShift(User $user, CarbonImmutable $earliest): void
    {
        if ($user->activeShift()->exists()) {
            return;
        }

        $start = $earliest->max(CarbonImmutable::now()->subHours(12))->min(CarbonImmutable::now());
        $lastEnd = Shift::where('user_id', $user->id)->whereNotNull('ended_at')->max('ended_at');
        if ($lastEnd !== null) {
            $start = $start->max(CarbonImmutable::parse($lastEnd)->addSecond());
        }

        try {
            DB::transaction(fn () => $user->shifts()->create(['started_at' => $start->min(CarbonImmutable::now())]));
        } catch (UniqueConstraintViolationException) {
            // Another report started it a moment ago.
        }
    }
}
