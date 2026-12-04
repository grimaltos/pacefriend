<?php

use App\Http\Controllers\Api\V1\AudioClipController;
use App\Http\Controllers\Api\V1\TelemetryLapController;
use Illuminate\Support\Facades\Route;

Route::prefix('v1')->group(function () {
    // Public immutable hash-addressed audio clip endpoint for instant client RAM preloading
    Route::get('/audio/{hash}', [AudioClipController::class, 'show'])->name('api.v1.audio.show');

    // Sanctum-authenticated client telemetry endpoints
    Route::middleware('auth:sanctum')->group(function () {
        Route::post('/telemetry/heartbeat', [TelemetryLapController::class, 'heartbeat'])->name('api.v1.telemetry.heartbeat');
        Route::get('/telemetry/client-exe', [TelemetryLapController::class, 'downloadClientExe'])->name('api.v1.telemetry.client_exe');
        Route::post('/telemetry/briefing', [TelemetryLapController::class, 'briefing'])->name('api.v1.telemetry.briefing');
        Route::post('/telemetry/sector', [TelemetryLapController::class, 'storeSector'])->name('api.v1.telemetry.sector');
        Route::post('/telemetry/lap', [TelemetryLapController::class, 'store'])->name('api.v1.telemetry.lap');
        Route::post('/telemetry/pit-stop', [TelemetryLapController::class, 'pitStop'])->name('api.v1.telemetry.pit_stop');
        Route::post('/telemetry/hazard', [TelemetryLapController::class, 'hazard'])->name('api.v1.telemetry.hazard');
        Route::post('/telemetry/voice-query', [TelemetryLapController::class, 'voiceQuery'])->name('api.v1.telemetry.voice_query');
        Route::post('/telemetry/radio-test', [TelemetryLapController::class, 'radioTest'])->name('api.v1.telemetry.radio_test');
        Route::post('/telemetry/session/end', [TelemetryLapController::class, 'endSession'])->name('api.v1.telemetry.session.end');
    });
});
