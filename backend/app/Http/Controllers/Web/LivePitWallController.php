<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Models\DrivingSession;
use App\Models\Lap;
use App\Models\User;
use App\Services\Coaching\DriverEngineerProfileService;
use App\Services\Coaching\SetupEngineerService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class LivePitWallController extends Controller
{
    public function __construct(
        private readonly SetupEngineerService $setupEngineer,
        private readonly DriverEngineerProfileService $driverProfile,
    ) {}

    public function index(Request $request): Response
    {
        return Inertia::render('Live/Index', [
            'initialState' => $this->buildState($request->user()),
        ]);
    }

    public function state(Request $request): JsonResponse
    {
        return response()->json($this->buildState($request->user()));
    }

    /**
     * @return array<string, mixed>
     */
    private function buildState(User $user): array
    {
        $session = DrivingSession::query()
            ->with([
                'track:id,name,slug,length_km',
                'activeReferenceLap:id,label,lap_time_ms,track_temp_c,is_wet',
            ])
            ->where('user_id', $user->id)
            ->orderByDesc('last_lap_at')
            ->orderByDesc('started_at')
            ->first();

        if ($session === null) {
            return ['session' => null];
        }

        $recentLaps = Lap::query()
            ->where('driving_session_id', $session->id)
            ->where('is_complete', true)
            ->orderByDesc('lap_number')
            ->limit(6)
            ->get(['id', 'lap_number', 'lap_time_ms', 'is_clean', 'fuel_level_l', 'fuel_used_l', 'incident_delta']);

        $plan = is_array($session->active_coaching_plan) ? $session->active_coaching_plan : [];
        $setupAnalysis = $this->setupEngineer->analyzeSessionSetup($session);
        $degradation = $this->driverProfile->computeStintTyreDegradation($session);

        return [
            'session' => [
                'id' => $session->id,
                'is_live' => $session->ended_at === null,
                'track_name' => $session->track?->name ?? 'Circuito',
                'car_name' => $session->car_name,
                'avg_track_temp_c' => $session->avg_track_temp_c,
                'avg_air_temp_c' => $session->avg_air_temp_c,
                'is_wet' => (bool) $session->is_wet,
                'laps_count' => (int) $session->laps_count,
                'clean_laps_count' => (int) $session->clean_laps_count,
                'best_lap_time_ms' => $session->best_lap_time_ms,
                'optimal_lap_time_ms' => $session->optimal_lap_time_ms,
                'best_sectors_ms' => $session->best_sectors_ms,
                'reference_label' => $session->activeReferenceLap?->label,
                'reference_lap_ms' => $session->activeReferenceLap?->lap_time_ms,
                'setup_mode' => ! empty($plan['_setup_mode']),
                'focus_turn' => $plan['focus_turn'] ?? null,
                'focus_turn_name' => $plan['focus_turn_name'] ?? null,
                'primary_issue' => $plan['primary_issue'] ?? null,
                'setup' => $session->setup_snapshot ?? [],
                'tyre_imo' => $setupAnalysis['tyre_imo_summary'],
                'setup_recommendations' => $setupAnalysis['recommendations'],
                'degradation' => $degradation,
                'recent_laps' => $recentLaps,
                'last_lap_at' => $session->last_lap_at?->toIso8601String(),
            ],
        ];
    }
}
