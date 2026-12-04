<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Models\DriverProfile;
use App\Models\DrivingSession;
use App\Models\ReferenceLap;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class DashboardController extends Controller
{
    public function index(Request $request): Response
    {
        $user = $request->user();

        $recentSessions = DrivingSession::query()
            ->with(['track:id,name,slug', 'activeReferenceLap:id,label,lap_time_ms,track_temp_c', 'report:id,driving_session_id,status'])
            ->where('user_id', $user->id)
            ->orderByDesc('started_at')
            ->limit(6)
            ->get();

        $myRefsCount = ReferenceLap::query()->where('user_id', $user->id)->count();
        $globalRefsCount = ReferenceLap::query()->whereNull('user_id')->count();
        $profile = DriverProfile::query()->where('user_id', $user->id)->first();

        $habits = is_array($profile?->habit_counts) ? $profile->habit_counts : [];
        arsort($habits);

        return Inertia::render('Dashboard', [
            'stats' => [
                'total_sessions' => DrivingSession::query()->where('user_id', $user->id)->count(),
                'clean_laps' => (int) DrivingSession::query()->where('user_id', $user->id)->sum('clean_laps_count'),
                'my_references' => $myRefsCount,
                'global_references' => $globalRefsCount,
            ],
            'driverDna' => [
                'laps_analyzed' => (int) ($profile?->laps_analyzed ?? 0),
                'combos_learned' => is_array($profile?->car_fuel_history) ? count($profile->car_fuel_history) : 0,
                'setups_saved' => is_array($profile?->best_setups) ? count($profile->best_setups) : 0,
                'top_habits' => array_slice($habits, 0, 3, true),
                'g61_connected' => filled($user->garage61_token),
                'g61_synced_at' => $profile?->g61_synced_at?->diffForHumans(),
            ],
            'recentSessions' => $recentSessions,
        ]);
    }
}
