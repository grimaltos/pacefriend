<?php

namespace Tests\Feature;

use App\Models\DrivingSession;
use App\Models\ReferenceLap;
use App\Models\Track;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class PaceFriendPipelineTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $this->seed(DatabaseSeeder::class);
    }

    public function test_user_can_register_with_callsign_and_upload_binary_ibt_reference(): void
    {
        $response = $this->post('/register', [
            'name' => 'Carlos Grimaltos',
            'driver_callsign' => 'Carlos',
            'email' => 'carlos@pacefriend.local',
            'password' => 'RaceEngineer2026!',
            'password_confirmation' => 'RaceEngineer2026!',
        ]);

        $response->assertRedirect('/dashboard');
        $user = User::query()->where('email', 'carlos@pacefriend.local')->firstOrFail();
        $this->assertSame('Carlos', $user->effectiveCallsign());

        $ibtBinary = $this->buildSyntheticBinaryIbtFile(trackTempC: 29.5, airTempC: 21.0);
        $file = UploadedFile::fake()->createWithContent('spa_porsche_qualy.ibt', $ibtBinary);

        $uploadResp = $this->actingAs($user)->post('/references', [
            'telemetry_file' => $file,
            'label' => 'Qualy Tarde 29.5C',
        ]);

        $uploadResp->assertSessionHasNoErrors();

        $ref = ReferenceLap::query()->where('user_id', $user->id)->firstOrFail();
        $this->assertSame('ibt_upload', $ref->source);
        $this->assertSame('Porsche 911 GT3 R (992)', $ref->car_name);
        $this->assertEqualsWithDelta(29.5, $ref->track_temp_c, 0.2);
        $this->assertNotEmpty($ref->normalized_points);
        $this->assertNotEmpty($ref->corner_baselines);
    }

    public function test_weather_matching_and_sliding_window_coaching_plan_with_callsign_and_pro_report(): void
    {
        $user = User::factory()->create([
            'name' => 'Fernando Piloto',
            'driver_callsign' => 'Fer',
        ]);

        $token = $user->createToken('SimRig')->plainTextToken;
        $spa = Track::query()->where('slug', 'spa-up')->firstOrFail();

        // Seeded references: cool (21.0 °C) and hot (33.0 °C)
        $hotRef = ReferenceLap::query()
            ->where('track_id', $spa->id)
            ->where('track_temp_c', '>=', 30.0)
            ->firstOrFail();

        // Send 4 clean laps at 32.2 °C asphalt where driver brakes 25m early at Turn 1 (La Source)
        // and gradually improves lap times across the stint (140.2s -> 139.4s)
        $lapTimes = [140200, 139900, 139600, 139400];
        $lastJson = null;

        foreach ($lapTimes as $idx => $lapTimeMs) {
            $lapNumber = $idx + 1;
            $resp = $this->withHeader('Authorization', "Bearer {$token}")
                ->postJson('/api/v1/telemetry/lap', [
                    'track_slug' => 'spa-up',
                    'track_name' => 'Circuit de Spa-Francorchamps',
                    'track_length_km' => 7.004,
                    'car_name' => 'Porsche 911 GT3 R (992)',
                    'session_id' => 5001,
                    'sub_session_id' => 9001,
                    'lap_number' => $lapNumber,
                    'lap_time_ms' => $lapTimeMs,
                    'is_clean' => true,
                    'incident_delta' => 0,
                    'track_temp_c' => 32.2,
                    'air_temp_c' => 23.5,
                    'is_wet' => false,
                    'sample_rate_hz' => 20,
                    'samples' => $this->buildDriverEarlyBrakingSamples($lapTimeMs),
                ]);

            $resp->assertCreated();
            $lastJson = $resp->json();
        }

        // Verify hot reference (33 °C) was dynamically selected instead of faster cold reference (21 °C)
        $this->assertSame($hotRef->id, $lastJson['matched_reference_lap_id']);
        $this->assertNotNull($lastJson['coaching_plan']);
        $this->assertSame(1, $lastJson['coaching_plan']['focus_turn']);
        $this->assertSame('La Source', $lastJson['coaching_plan']['focus_turn_name']);

        // Verify coach addresses driver by callsign ("Fer") in pre-brake trigger & caches AI voice audio
        $preTrigger = $lastJson['coaching_plan']['triggers'][0];
        $this->assertStringContainsString('Fer,', $preTrigger['text']);
        $this->assertNotEmpty($preTrigger['audio_sha256']);

        $audioResp = $this->get("/api/v1/audio/{$preTrigger['audio_sha256']}");
        $audioResp->assertOk();

        // Generate on-demand PRO Post-Session Report
        $session = DrivingSession::query()->findOrFail($lastJson['driving_session_id']);
        $reportResp = $this->actingAs($user)->post("/sessions/{$session->id}/report");
        $reportResp->assertRedirect();

        $session->refresh();
        $this->assertNotNull($session->report);
        $this->assertGreaterThan(0, $session->report->quantitative_summary['pace_gain_ms']);
        $this->assertStringContainsString('Fer', $session->report->narrative_markdown);
        $this->assertStringContainsString('La Source', $session->report->narrative_markdown);
    }

    public function test_user_can_download_preconfigured_windows_client_zip_bundle(): void
    {
        $user = User::factory()->create(['driver_callsign' => 'Vicent']);

        $resp = $this->actingAs($user)->get('/settings/client-bundle');
        $resp->assertOk();
        $this->assertSame('application/zip', $resp->headers->get('Content-Type'));

        $zipPath = $resp->baseResponse->getFile()->getPathname();
        $zip = new \ZipArchive();
        $this->assertTrue($zip->open($zipPath) === true);

        $this->assertNotFalse($zip->locateName('PaceFriend/pacefriend-client.exe'));
        $jsonRaw = $zip->getFromName('PaceFriend/pacefriend.json');
        $this->assertNotFalse($jsonRaw);
        $decoded = json_decode((string) $jsonRaw, true);
        $this->assertNotEmpty($decoded['api_token']);
        $this->assertNotEmpty($decoded['api_url']);
        $zip->close();
    }

    public function test_radio_settings_briefing_fuel_alerts_positive_reinforcement_and_pit_tyre_debrief(): void
    {
        $user = User::factory()->create([
            'name' => 'Vicent Grimaltos',
            'driver_callsign' => 'Vicent',
        ]);

        // 1. Configure Ximena neural voice, confirm pit mode, 2 clean laps threshold (volume is .exe-only!)
        $this->actingAs($user)->put('/settings/radio', [
            'voice_id' => 'es-ES-XimenaNeural',
            'radio_beep' => true,
            'pit_wall_fx' => true,
            'finish_callout_mode' => 'full',
            'min_clean_laps' => 2,
            'fuel_alerts' => true,
            'tyre_temp_alerts' => true,
            'pit_automation_mode' => 'confirm',
            'crewchief_coexistence' => true,
        ])->assertRedirect();

        $user->refresh();
        $this->assertSame('es-ES-XimenaNeural', $user->radioSettings()['voice_id']);
        $this->assertSame('confirm', $user->radioSettings()['pit_automation_mode']);
        $this->assertSame(2, $user->radioSettings()['min_clean_laps']);

        // 2. Preview radio clip & verify content-addressed SHA-256 matches served bytes
        $previewResp = $this->actingAs($user)->postJson('/settings/radio/preview', [
            'voice_id' => 'es-ES-XimenaNeural',
            'radio_beep' => true,
            'pit_wall_fx' => true,
        ]);
        $previewResp->assertOk();
        $previewSha = $previewResp->json('sha256');
        $rawClip = $this->get("/api/v1/audio/{$previewSha}");
        $rawClip->assertOk();
        $this->assertSame($previewSha, hash('sha256', $rawClip->getContent()));

        // Attach target fuel to seeded reference so fuel delta is reported in briefing
        $spa = Track::query()->where('slug', 'spa-up')->firstOrFail();
        $ref = ReferenceLap::query()->where('track_id', $spa->id)->where('track_temp_c', '<', 25.0)->firstOrFail();
        $ref->update(['fuel_level_l' => 16.0, 'fuel_used_l' => 2.7]);

        $token = $user->createToken('SimRig')->plainTextToken;

        // 3. Out-lap Briefing with 52L vs 16L target (+36L weight delta)
        $briefResp = $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson('/api/v1/telemetry/briefing', [
                'track_slug' => 'spa-up',
                'track_name' => 'Circuit de Spa-Francorchamps',
                'track_length_km' => 7.004,
                'car_name' => 'Porsche 911 GT3 R (992)',
                'session_id' => 7701,
                'sub_session_id' => 8801,
                'track_temp_c' => 21.5,
                'air_temp_c' => 17.0,
                'is_wet' => false,
                'fuel_level_l' => 52.0,
                'reason' => 'session_start',
            ]);
        $briefResp->assertOk();
        $this->assertNull($briefResp->json('audio_settings'), 'Volume is controlled strictly by the local Windows .exe');
        $briefText = $briefResp->json('radio_callouts.0.text');
        $this->assertStringContainsString('Buenas Vicent', $briefText);
        $this->assertStringContainsString('36 litros más que el target', $briefText);

        // 4. Two clean laps -> Lap 2 triggers PB positive reinforcement + 2-lap coaching plan + 3-lap fuel warning
        $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson('/api/v1/telemetry/lap', [
                'track_slug' => 'spa-up',
                'car_name' => 'Porsche 911 GT3 R (992)',
                'session_id' => 7701,
                'sub_session_id' => 8801,
                'lap_number' => 1,
                'lap_time_ms' => 139800,
                'is_clean' => true,
                'track_temp_c' => 21.5,
                'air_temp_c' => 17.0,
                'fuel_level_l' => 10.5,
                'fuel_used_l' => 2.8,
                'samples' => $this->buildDriverEarlyBrakingSamples(139800),
            ])->assertCreated();

        $lap2 = $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson('/api/v1/telemetry/lap', [
                'track_slug' => 'spa-up',
                'car_name' => 'Porsche 911 GT3 R (992)',
                'session_id' => 7701,
                'sub_session_id' => 8801,
                'lap_number' => 2,
                'lap_time_ms' => 139200,
                'is_clean' => true,
                'track_temp_c' => 21.5,
                'air_temp_c' => 17.0,
                'fuel_level_l' => 7.7, // ~2.75 laps left -> triggers 3-lap fuel alert!
                'fuel_used_l' => 2.8,
                'samples' => $this->buildDriverEarlyBrakingSamples(139200),
            ]);
        $lap2->assertCreated();
        $this->assertNotNull($lap2->json('coaching_plan'), 'Expected coaching plan after 2 clean laps (custom threshold)');
        $calloutTexts = implode(' | ', array_column($lap2->json('radio_callouts'), 'text'));
        $this->assertStringContainsString('Buena vuelta Vicent', $calloutTexts);
        $this->assertStringContainsString('tres vueltas', $calloutTexts);

        // 5. Pit-stop real tyre pyrometer check (overheated LF = 99.4 °C)
        $pitResp = $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson('/api/v1/telemetry/pit-stop', [
                'lf_temp_c' => 99.4,
                'rf_temp_c' => 88.0,
                'lr_temp_c' => 85.5,
                'rr_temp_c' => 84.2,
                'laps_completed' => 2,
            ]);
        $pitResp->assertOk();
        $this->assertStringContainsString('delantera izquierda', $pitResp->json('radio_callouts.0.text'));
        $this->assertStringContainsString('99 grados', $pitResp->json('radio_callouts.0.text'));
    }

    public function test_dirty_laps_still_train_coach_from_clean_partials_and_compute_optimal_lap(): void
    {
        $user = User::factory()->create([
            'name' => 'Vicent Grimaltos',
            'driver_callsign' => 'Vicent',
            'preferences' => ['min_clean_laps' => 2],
        ]);
        $token = $user->createToken('SimRig')->plainTextToken;

        // Lap 1 & Lap 2 BOTH have an off-track in Sector 3 (pct = 0.91, flags = 1),
        // while Sector 1 (Turn 1 La Source) and Sector 2 are 100% clean!
        for ($lapNum = 1; $lapNum <= 2; $lapNum++) {
            $samples = $this->buildDriverEarlyBrakingSamples(140000);
            foreach ($samples as &$s) {
                if ($s['pct'] >= 0.90 && $s['pct'] <= 0.92) {
                    $s['flags'] = 1; // FlagOffTrack in Sector 3 only
                }
            }
            unset($s);

            $resp = $this->withHeader('Authorization', "Bearer {$token}")
                ->postJson('/api/v1/telemetry/lap', [
                    'track_slug' => 'spa-up',
                    'car_name' => 'Porsche 911 GT3 R (992)',
                    'session_id' => 9101,
                    'sub_session_id' => 9201,
                    'lap_number' => $lapNum,
                    'lap_time_ms' => 140000,
                    'is_clean' => false,
                    'incident_delta' => 1,
                    'track_temp_c' => 22.0,
                    'air_temp_c' => 18.0,
                    'sector_splits' => [0.0, 0.341, 0.685],
                    'samples' => $samples,
                ]);
            $resp->assertCreated();
        }

        // Even with 0 full clean laps, Turn 1 (Sector 1) has 2 clean passes -> coaching plan MUST be active!
        $session = DrivingSession::query()->where('user_id', $user->id)->firstOrFail();
        $this->assertSame(0, $session->clean_laps_count);
        $this->assertNotNull($session->active_coaching_plan);
        $this->assertSame(1, $session->active_coaching_plan['focus_turn']);
        $this->assertNull($session->optimal_lap_time_ms, 'Sector 3 has not been completed cleanly yet');

        // Now complete Sector 3 cleanly (e.g. from Out-lap or Lap 3 partial) -> Optimal Lap unlocks!
        $cleanS3Samples = array_values(array_filter(
            $this->buildDriverEarlyBrakingSamples(139000),
            static fn (array $s) => $s['pct'] >= 0.68 && $s['pct'] <= 0.996
        ));

        $secResp = $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson('/api/v1/telemetry/sector', [
                'track_slug' => 'spa-up',
                'car_name' => 'Porsche 911 GT3 R (992)',
                'session_id' => 9101,
                'sub_session_id' => 9201,
                'lap_number' => 3,
                'sector_number' => 3,
                'sector_start_pct' => 0.685,
                'sector_end_pct' => 1.0,
                'sector_time_ms' => 42500,
                'is_clean' => true,
                'track_temp_c' => 22.0,
                'air_temp_c' => 18.0,
                'sector_splits' => [0.0, 0.341, 0.685],
                'samples' => $cleanS3Samples,
            ]);
        $secResp->assertCreated();

        $session->refresh();
        $this->assertNotNull($session->optimal_lap_time_ms);
        $this->assertGreaterThan(100000, $session->optimal_lap_time_ms);
    }

    public function test_causal_trajectory_diagnoses_narrow_entry_root_cause_and_builds_2d_corner_map(): void
    {
        $user = User::factory()->create([
            'name' => 'Vicent Grimaltos',
            'driver_callsign' => 'Vicent',
            'preferences' => ['min_clean_laps' => 2],
        ]);
        $spa = Track::query()->where('slug', 'spa-up')->firstOrFail();
        $normalizer = app(\App\Services\Telemetry\TelemetryNormalizerService::class);

        // Create a reference lap with 64-bit Lat/Lon trajectory & steering at 25.0 °C
        $refSamples = $this->buildGeoTrajectorySamples(138000, narrowEntryTurn5Meters: 0.0, lateThrottleTurn5: false);
        $ref = ReferenceLap::query()->create([
            'user_id' => $user->id,
            'track_id' => $spa->id,
            'car_name' => 'Porsche 911 GT3 R (992)',
            'label' => 'Ref GPS Spa 25C',
            'lap_time_ms' => 138000,
            'track_temp_c' => 25.0,
            'air_temp_c' => 19.0,
            'is_wet' => false,
            'is_pinned' => true,
            'source' => 'ibt_upload',
            'normalized_points' => $normalizer->normalizeSamples($refSamples),
            'corner_baselines' => $normalizer->extractCornerBaselines($refSamples, $spa->corners ?? [], 138000, $spa->length_km, true),
        ]);

        // Driver enters Turn 5 (Les Combes, right-hander) 1.8m too far inside (narrow entry) AND opens throttle late as a result!
        $token = $user->createToken('SimRig')->plainTextToken;
        $lastResp = null;

        for ($lapNum = 1; $lapNum <= 2; $lapNum++) {
            $drvSamples = $this->buildGeoTrajectorySamples(139200, narrowEntryTurn5Meters: 1.8, lateThrottleTurn5: true);
            $lastResp = $this->withHeader('Authorization', "Bearer {$token}")
                ->postJson('/api/v1/telemetry/lap', [
                    'track_slug' => 'spa-up',
                    'car_name' => 'Porsche 911 GT3 R (992)',
                    'session_id' => 9501,
                    'sub_session_id' => 9601,
                    'lap_number' => $lapNum,
                    'lap_time_ms' => 139200,
                    'is_clean' => true,
                    'track_temp_c' => 25.0,
                    'air_temp_c' => 19.0,
                    'samples' => $drvSamples,
                ]);
            $lastResp->assertCreated();
        }

        // Root cause MUST be 'narrow_entry' (entry trajectory), NOT 'late_throttle' symptom!
        $plan = $lastResp->json('coaching_plan');
        $this->assertNotNull($plan);
        $this->assertSame('narrow_entry', $plan['primary_issue']);
        $this->assertTrue($plan['telemetry_breakdown']['has_trajectory']);
        $this->assertGreaterThan(1.2, $plan['telemetry_breakdown']['entry_inside_m']);
        $this->assertStringContainsString('ábrete bien', $plan['triggers'][0]['text']);

        // Verify 2D Top-Down Trajectory Map builds cleanly for the focus corner
        $session = DrivingSession::query()->findOrFail($lastResp->json('driving_session_id'));
        $focusCorner = collect($spa->corners)->firstWhere('turn', $plan['focus_turn']);
        $map = $normalizer->buildCornerTrajectoryMap($ref, $drvSamples, $focusCorner);
        $this->assertNotNull($map);
        $this->assertGreaterThanOrEqual(4, count($map['ref_points']));
        $this->assertGreaterThanOrEqual(4, count($map['driver_points']));
    }

    public function test_incomparable_reference_switches_to_session_self_coaching_and_detects_abs_and_brake_drag(): void
    {
        $user = User::factory()->create([
            'name' => 'Vicent Grimaltos',
            'driver_callsign' => 'Vicent',
            'preferences' => ['min_clean_laps' => 2],
        ]);
        $token = $user->createToken('SimRig')->plainTextToken;

        // 1. Track is scorching at 43.5 °C (closest Spa reference is 33.0 °C -> ΔT = 10.5 °C > 7 °C limit!)
        $brief = $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson('/api/v1/telemetry/briefing', [
                'track_slug' => 'spa-up',
                'car_name' => 'Porsche 911 GT3 R (992)',
                'session_id' => 9801,
                'sub_session_id' => 9901,
                'track_temp_c' => 43.5,
                'air_temp_c' => 31.0,
                'is_wet' => false,
                'reason' => 'session_start',
            ]);
        $brief->assertOk();
        $this->assertNull($brief->json('matched_reference_lap_id'));
        $this->assertStringContainsString('no ser comparable', $brief->json('radio_callouts.0.text'));

        // 2. Drive 2 clean laps at 43.5 °C with NO external reference, abusing ABS in Turn 1 (flags=8)
        // and dragging 3% left-foot brake at full throttle on Kemmel straight!
        $lastResp = null;
        for ($lapNum = 1; $lapNum <= 2; $lapNum++) {
            $samples = $this->buildGeoTrajectorySamples(141000, narrowEntryTurn5Meters: 0.0, lateThrottleTurn5: false);
            foreach ($samples as &$s) {
                // Heavy ABS active across Turn 1 La Source braking zone
                if (($s['pct'] >= 0.965 || $s['pct'] <= 0.015) && $s['brake'] < 0.25) {
                    $s['brake'] = 0.92;
                }
                if ($s['pct'] >= 0.965 || $s['pct'] <= 0.015) {
                    $s['flags'] = 8; // FlagABSActive (not dirty!)
                }
                // Left-foot 3% brake drag on Kemmel straight (0.12 .. 0.22)
                if ($s['pct'] >= 0.12 && $s['pct'] <= 0.22) {
                    $s['throttle'] = 1.0;
                    $s['brake'] = 0.035;
                    $s['speed'] = 71.0;
                }
            }
            unset($s);

            $lastResp = $this->withHeader('Authorization', "Bearer {$token}")
                ->postJson('/api/v1/telemetry/lap', [
                    'track_slug' => 'spa-up',
                    'car_name' => 'Porsche 911 GT3 R (992)',
                    'session_id' => 9801,
                    'sub_session_id' => 9901,
                    'lap_number' => $lapNum,
                    'lap_time_ms' => 141000,
                    'is_clean' => true,
                    'track_temp_c' => 43.5,
                    'air_temp_c' => 31.0,
                    'samples' => $samples,
                ]);
            $lastResp->assertCreated();
            if ($lapNum === 1) {
                $callouts1 = implode(' | ', array_column($lastResp->json('radio_callouts'), 'text'));
                $this->assertStringContainsString('rozando el freno en recta', $callouts1);
            }
        }

        // Verify Self-Reference mode activated WITHOUT external reference and caught ABS abuse!
        $this->assertNull($lastResp->json('matched_reference_lap_id'));
        $plan = $lastResp->json('coaching_plan');
        $this->assertNotNull($plan);
        $this->assertSame('session_self', $plan['reference_mode']);
        $this->assertSame('abs_abuse', $plan['primary_issue']);
        $this->assertStringContainsString('ABS', $plan['triggers'][0]['text']);
    }

    public function test_collective_learning_auto_discovers_track_corners_anonymizes_community_pool_and_detects_under_driving_grip(): void
    {
        $pilotA = User::factory()->create([
            'name' => 'Alex Rapido',
            'driver_callsign' => 'Alex',
            'preferences' => ['min_clean_laps' => 2],
        ]);
        $tokenA = $pilotA->createToken('RigA')->plainTextToken;

        // 1. Pilot A drives 2 fast clean laps on a brand-new uncurated circuit ('navarra-gp') pulling 1.65G lateral
        foreach ([1 => 98200, 2 => 97800] as $lapNum => $lapMs) {
            $this->withHeader('Authorization', "Bearer {$tokenA}")
                ->postJson('/api/v1/telemetry/lap', [
                    'track_slug' => 'navarra-gp',
                    'track_name' => 'Circuito de Navarra',
                    'track_length_km' => 3.933,
                    'car_name' => 'Porsche 911 GT3 R (992)',
                    'session_id' => 6100,
                    'sub_session_id' => 6200,
                    'lap_number' => $lapNum,
                    'lap_time_ms' => $lapMs,
                    'is_clean' => true,
                    'track_temp_c' => 26.0,
                    'air_temp_c' => 19.5,
                    'samples' => $this->buildNavarraGripSamples($lapMs, cornerLatG: 1.65, earlyBrakeMeters: 0.0),
                ])->assertCreated();
        }

        // Verify zero-config corner auto-discovery mapped Navarra's 3 real corners automatically
        $navarra = Track::query()->where('slug', 'navarra-gp')->firstOrFail();
        $this->assertTrue($navarra->corners_is_curated);
        $this->assertCount(3, $navarra->corners);

        // Verify 100% anonymized community pool reference (driver_name = null, user_id = null)
        $communityRef = ReferenceLap::query()
            ->where('track_id', $navarra->id)
            ->where('source', 'pacefriend_community')
            ->firstOrFail();
        $this->assertNull($communityRef->user_id);
        $this->assertNull($communityRef->driver_name);
        $this->assertSame(97800, $communityRef->lap_time_ms);

        // Verify CarPhysicsProfile learned the 1.65G lateral grip ceiling
        $carProfile = \App\Models\CarPhysicsProfile::query()
            ->where('car_name', 'Porsche 911 GT3 R (992)')
            ->firstOrFail();
        $this->assertGreaterThan(1.55, $carProfile->p90_lat_g);

        // 2. Pilot B joins Navarra WITHOUT Garage 61 and drives 3 slower laps (100.4s -> 100.1s -> 99.8s)
        $this->app['auth']->forgetGuards();
        $pilotB = User::factory()->create([
            'name' => 'Vicent Grimaltos',
            'driver_callsign' => 'Vicent',
            'preferences' => ['min_clean_laps' => 2],
        ]);
        $tokenB = $pilotB->createToken('RigB')->plainTextToken;

        $respB2 = null;
        foreach ([1 => 100400, 2 => 100100, 3 => 99800] as $lapNum => $lapMs) {
            $resp = $this->withHeader('Authorization', "Bearer {$tokenB}")
                ->postJson('/api/v1/telemetry/lap', [
                    'track_slug' => 'navarra-gp',
                    'track_name' => 'Circuito de Navarra',
                    'track_length_km' => 3.933,
                    'car_name' => 'Porsche 911 GT3 R (992)',
                    'session_id' => 6300,
                    'sub_session_id' => 6400,
                    'lap_number' => $lapNum,
                    'lap_time_ms' => $lapMs,
                    'is_clean' => true,
                    'track_temp_c' => 26.5,
                    'air_temp_c' => 20.0,
                    'samples' => $this->buildNavarraGripSamples($lapMs, cornerLatG: 1.45, earlyBrakeMeters: 28.0),
                ]);
            $resp->assertCreated();
            if ($lapNum === 2) {
                $respB2 = $resp;
            }
        }

        // Pilot B is automatically coached against Pilot A's anonymized community lap, and slower laps NEVER overwrite 97800ms!
        $this->assertSame($communityRef->id, $respB2->json('matched_reference_lap_id'));
        $this->assertNotNull($respB2->json('coaching_plan'));
        $this->assertSame(97800, $communityRef->fresh()->lap_time_ms);
        $this->assertGreaterThanOrEqual(1, \App\Models\CoachingOutcome::query()->where('track_id', $navarra->id)->count());

        // 3. Now Pilot B drives at scorching 42.0 °C (no external reference -> session_self) using only 0.85G of the 1.65G Grip Circle!
        $hotResp = null;
        for ($lapNum = 1; $lapNum <= 2; $lapNum++) {
            $hotResp = $this->withHeader('Authorization', "Bearer {$tokenB}")
                ->postJson('/api/v1/telemetry/lap', [
                    'track_slug' => 'navarra-gp',
                    'track_name' => 'Circuito de Navarra',
                    'track_length_km' => 3.933,
                    'car_name' => 'Porsche 911 GT3 R (992)',
                    'session_id' => 6500,
                    'sub_session_id' => 6600,
                    'lap_number' => $lapNum,
                    'lap_time_ms' => 102500,
                    'is_clean' => true,
                    'track_temp_c' => 42.0,
                    'air_temp_c' => 31.0,
                    'samples' => $this->buildNavarraGripSamples(102500, cornerLatG: 0.85, earlyBrakeMeters: 0.0),
                ]);
            $hotResp->assertCreated();
        }

        $gripPlan = $hotResp->json('coaching_plan');
        $this->assertNotNull($gripPlan);
        $this->assertSame('session_self', $gripPlan['reference_mode']);
        $this->assertSame('under_driving_grip', $gripPlan['primary_issue']);
        $this->assertStringContainsString('Vicent,', $gripPlan['triggers'][0]['text']);
        $this->assertStringContainsString('margen de goma', $gripPlan['triggers'][0]['text']);
    }

    public function test_race_mode_qualy_fuel_alarm_wet_crossover_confirmation_and_groq_voice_pit_commands(): void
    {
        Http::fake([
            'https://api.groq.com/openai/v1/audio/transcriptions' => Http::response([
                'text' => 'Sí confirma prepáralo',
            ], 200),
            'https://api.groq.com/openai/v1/chat/completions' => Http::response([
                'choices' => [[
                    'message' => [
                        'content' => json_encode([
                            'reply_text' => 'Oído Vicent: ruedas desmarcadas y 18 litros listos en el box.',
                            'pit_commands' => [
                                ['action' => 'clear_tires', 'value' => 0],
                                ['action' => 'fuel', 'value' => 18],
                            ],
                        ], JSON_UNESCAPED_UNICODE),
                    ],
                ]],
            ], 200),
        ]);

        $user = User::factory()->create([
            'name' => 'Vicent Grimaltos',
            'driver_callsign' => 'Vicent',
        ]);

        // Save encrypted Groq API key & default 'confirm' pit automation mode
        $this->actingAs($user)->put('/settings/radio', [
            'voice_id' => 'es-ES-AlvaroNeural',
            'radio_beep' => true,
            'pit_wall_fx' => true,
            'finish_callout_mode' => 'full',
            'min_clean_laps' => 2,
            'fuel_alerts' => true,
            'tyre_temp_alerts' => true,
            'pit_automation_mode' => 'confirm',
            'crewchief_coexistence' => true,
            'groq_api_key' => 'gsk_test_free_key_12345',
        ])->assertRedirect();

        $user->refresh();
        $this->assertSame('gsk_test_free_key_12345', $user->resolveGroqApiKey());

        $token = $user->createToken('RaceRig')->plainTextToken;

        // 1. Race Grid Briefing: Driver enters a 12-lap Sprint Race at Spa with only 9.5L (Qualy setup mistake!)
        $gridBrief = $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson('/api/v1/telemetry/briefing', [
                'track_slug' => 'spa-up',
                'track_name' => 'Circuit de Spa-Francorchamps',
                'track_length_km' => 7.004,
                'car_name' => 'Porsche 911 GT3 R (992)',
                'session_id' => 70001,
                'sub_session_id' => 70002,
                'track_temp_c' => 24.0,
                'air_temp_c' => 18.0,
                'is_wet' => false,
                'fuel_level_l' => 9.5,
                'reason' => 'session_start',
                'race_context' => [
                    'session_type' => 'race',
                    'class_position' => 4,
                    'laps_remain' => 12,
                    'incident_limit' => 17,
                ],
            ]);
        $gridBrief->assertOk();
        $gridText = $gridBrief->json('radio_callouts.0.text');
        $this->assertStringContainsString('Sales P4', $gridText);
        $this->assertStringContainsString('setup de qualy', $gridText);

        // 2. Rain arrives & Wet cars are 2.6s faster -> Crossover detected!
        // Because pit_automation_mode = 'confirm', engineer RECOMMENDS & awaits confirmation (pit_commands = [])
        $lapResp = $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson('/api/v1/telemetry/lap', [
                'track_slug' => 'spa-up',
                'car_name' => 'Porsche 911 GT3 R (992)',
                'session_id' => 70001,
                'sub_session_id' => 70002,
                'lap_number' => 1,
                'lap_time_ms' => 143800,
                'is_clean' => true,
                'track_temp_c' => 21.0,
                'air_temp_c' => 16.0,
                'is_wet' => true,
                'fuel_level_l' => 6.0,
                'fuel_used_l' => 3.0,
                'race_context' => [
                    'session_type' => 'race',
                    'class_position' => 4,
                    'laps_remain' => 6,
                    'fuel_level_l' => 6.0,
                    'player_compound' => 0, // Still on Dry slicks!
                    'precipitation' => 0.45,
                    'track_wetness_level' => 3,
                    'weather_declared_wet' => true,
                    'dry_cars_count' => 8,
                    'dry_cars_avg_lap_ms' => 143800,
                    'wet_cars_count' => 4,
                    'wet_cars_avg_lap_ms' => 141200, // 2.6s faster on wets!
                    'incident_count' => 15,
                    'incident_limit' => 17,
                ],
                'samples' => $this->buildDriverEarlyBrakingSamples(143800),
            ]);
        $lapResp->assertCreated();
        $this->assertEmpty($lapResp->json('pit_commands'), 'In confirm mode, pit_commands must wait for voice confirmation');
        $lapText = $lapResp->json('radio_callouts.0.text');
        $this->assertStringContainsString('Crossover de lluvia', $lapText);
        $this->assertStringContainsString('¿Confirmas?', $lapText);
        $this->assertStringContainsString('15 incidentes de 17', $lapText);

        // 3. Driver presses steering-wheel PTT button -> Groq Whisper transcribes "Sí confirma prepáralo"
        // -> Engineer immediately dispatches compound=1 (wet), all_tires, and exact refuel liters!
        $fakeWav = base64_encode('RIFF'.str_repeat("\0", 80));
        $confirmResp = $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson('/api/v1/telemetry/voice-query', [
                'track_slug' => 'spa-up',
                'car_name' => 'Porsche 911 GT3 R (992)',
                'audio_wav_base64' => $fakeWav,
                'race_context' => [
                    'session_type' => 'race',
                    'laps_remain' => 6,
                    'fuel_level_l' => 6.0,
                ],
            ]);
        $confirmResp->assertOk();
        $this->assertStringContainsString('Confirmado Vicent', $confirmResp->json('reply_text'));
        $pitCmds = $confirmResp->json('pit_commands');
        $this->assertCount(3, $pitCmds);
        $this->assertSame('compound', $pitCmds[0]['action']);
        $this->assertSame(1, $pitCmds[0]['value']);
        $this->assertSame('all_tires', $pitCmds[1]['action']);
        $this->assertSame('fuel', $pitCmds[2]['action']);
        $this->assertGreaterThanOrEqual(12, $pitCmds[2]['value']);

        // 4. Direct natural order via Groq Llama 3.3 ("No me cambies ruedas y ponme 18 litros")
        $directOrder = $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson('/api/v1/telemetry/voice-query', [
                'track_slug' => 'spa-up',
                'car_name' => 'Porsche 911 GT3 R (992)',
                'transcript' => 'Oye, en la parada no me cambies ruedas y ponme 18 litros',
                'race_context' => ['session_type' => 'race', 'laps_remain' => 6, 'fuel_level_l' => 4.0],
            ]);
        $directOrder->assertOk();
        $this->assertSame('clear_tires', $directOrder->json('pit_commands.0.action'));
        $this->assertSame('fuel', $directOrder->json('pit_commands.1.action'));
        $this->assertSame(18, $directOrder->json('pit_commands.1.value'));

        // 5. Immediate ahead-hazard alert
        $hzResp = $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson('/api/v1/telemetry/hazard', [
                'track_slug' => 'spa-up',
                'car_name' => 'Porsche 911 GT3 R (992)',
                'ahead_meters' => 245,
            ]);
        $hzResp->assertOk();
        $this->assertStringContainsString('250 metros', $hzResp->json('radio_callouts.0.text'));
    }

    public function test_anti_repetition_corner_rotation_configurable_corner_naming_and_g61_community_pool_seeding(): void
    {
        $user = User::factory()->create([
            'name' => 'Vicent Grimaltos',
            'driver_callsign' => 'Vicent',
            'preferences' => [
                'min_clean_laps' => 2,
                'corner_naming_mode' => 'number', // Pure corner numbers ("Curva 1", NOT "La Source")
            ],
        ]);
        $token = $user->createToken('Rig')->plainTextToken;

        // Build samples losing ~450ms in Turn 1 (La Source) AND ~260ms in Turn 5 (Les Combes)
        $buildTwoBottleneckSamples = function (): array {
            $samples = $this->buildDriverEarlyBrakingSamples(141800);
            $elapsedMs = 0.0;
            $stepMeters = 7004.0 / count($samples);
            foreach ($samples as &$s) {
                if ($s['pct'] >= 0.278 && $s['pct'] <= 0.315) {
                    $s['speed'] = 30.5; // #2 bottleneck (~210ms loss, smaller than Turn 1's ~420ms loss)
                }
                $s['t_ms'] = (int) round($elapsedMs);
                $elapsedMs += ($stepMeters / max(5.0, (float) $s['speed'])) * 1000.0;
            }
            unset($s);

            return $samples;
        };

        // Lap 1 (clean = 1 -> plan null)
        $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson('/api/v1/telemetry/lap', [
                'track_slug' => 'spa-up',
                'car_name' => 'Porsche 911 GT3 R (992)',
                'session_id' => 81001,
                'sub_session_id' => 81002,
                'lap_number' => 1,
                'lap_time_ms' => 140800,
                'is_clean' => true,
                'track_temp_c' => 21.5,
                'air_temp_c' => 17.0,
                'samples' => $buildTwoBottleneckSamples(),
            ])->assertCreated();

        // Lap 2 -> 1st cue on Turn 1: single trigger only, named strictly by number ("Curva 1")
        $lap2 = $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson('/api/v1/telemetry/lap', [
                'track_slug' => 'spa-up',
                'car_name' => 'Porsche 911 GT3 R (992)',
                'session_id' => 81001,
                'sub_session_id' => 81002,
                'lap_number' => 2,
                'lap_time_ms' => 140800,
                'is_clean' => true,
                'track_temp_c' => 21.5,
                'air_temp_c' => 17.0,
                'samples' => $buildTwoBottleneckSamples(),
            ])->assertCreated();

        $plan2 = $lap2->json('coaching_plan');
        $this->assertNotNull($plan2);
        $this->assertSame(1, $plan2['focus_turn']);
        $this->assertCount(1, $plan2['triggers'], 'Must emit only 1 pre-corner trigger (no exit double-chatter)');
        $this->assertSame(2, $plan2['max_fires']);
        $textLap2 = $plan2['triggers'][0]['text'];
        $this->assertStringContainsString('Curva 1', $textLap2);
        $this->assertStringNotContainsString('La Source', $textLap2);

        // Switch user preference to 'name' -> Lap 3 (2nd cue on Turn 1) uses DIFFERENT wording AND corner name!
        $prefs = $user->preferences;
        $prefs['corner_naming_mode'] = 'name';
        $user->forceFill(['preferences' => $prefs])->save();
        $this->app['auth']->forgetGuards();

        $lap3 = $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson('/api/v1/telemetry/lap', [
                'track_slug' => 'spa-up',
                'car_name' => 'Porsche 911 GT3 R (992)',
                'session_id' => 81001,
                'sub_session_id' => 81002,
                'lap_number' => 3,
                'lap_time_ms' => 140800,
                'is_clean' => true,
                'track_temp_c' => 21.5,
                'air_temp_c' => 17.0,
                'samples' => $buildTwoBottleneckSamples(),
            ])->assertCreated();

        $plan3 = $lap3->json('coaching_plan');
        $this->assertSame(1, $plan3['focus_turn']);
        $textLap3 = $plan3['triggers'][0]['text'];
        $this->assertNotSame($textLap2, $textLap3, 'Second reminder must use a fresh phrasing variant');
        $this->assertStringContainsString('La Source', $textLap3);
        $this->assertStringNotContainsString('Curva 1', $textLap3);

        // Lap 4 -> Turn 1 has hit its 2-lap cap! Engineer MUST rotate automatically to Turn 5 (Les Combes)!
        $lap4 = $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson('/api/v1/telemetry/lap', [
                'track_slug' => 'spa-up',
                'car_name' => 'Porsche 911 GT3 R (992)',
                'session_id' => 81001,
                'sub_session_id' => 81002,
                'lap_number' => 4,
                'lap_time_ms' => 140800,
                'is_clean' => true,
                'track_temp_c' => 21.5,
                'air_temp_c' => 17.0,
                'samples' => $buildTwoBottleneckSamples(),
            ])->assertCreated();

        $plan4 = $lap4->json('coaching_plan');
        $this->assertNotNull($plan4);
        $this->assertSame(5, $plan4['focus_turn'], 'After 2 cues on Turn 1, coach must rotate to #2 bottleneck (Turn 5)');

        // Lap 5 (2nd cue on Turn 5) -> Lap 6 (both Turn 1 & Turn 5 in assimilation rest -> quiet radio!)
        $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson('/api/v1/telemetry/lap', [
                'track_slug' => 'spa-up',
                'car_name' => 'Porsche 911 GT3 R (992)',
                'session_id' => 81001,
                'sub_session_id' => 81002,
                'lap_number' => 5,
                'lap_time_ms' => 141800,
                'is_clean' => true,
                'track_temp_c' => 21.5,
                'air_temp_c' => 17.0,
                'samples' => $buildTwoBottleneckSamples(),
            ])->assertCreated();

        $lap6 = $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson('/api/v1/telemetry/lap', [
                'track_slug' => 'spa-up',
                'car_name' => 'Porsche 911 GT3 R (992)',
                'session_id' => 81001,
                'sub_session_id' => 81002,
                'lap_number' => 6,
                'lap_time_ms' => 141800,
                'is_clean' => true,
                'track_temp_c' => 21.5,
                'air_temp_c' => 17.0,
                'samples' => $buildTwoBottleneckSamples(),
            ])->assertCreated();

        $this->assertNull($lap6->json('coaching_plan'), 'Expected assimilation silence after 2 cues on both active corners');
        $this->assertTrue($lap6->json('clear_coaching_plan'));

        // Verify Garage 61 OAuth2 Out-Lap Briefing sync immediately pulls club lap & seeds anonymous PaceFriend pool!
        $csvRows = ['LapDistPct,Speed,Throttle,Brake,Gear,LapCurrentLapTime'];
        for ($i = 0; $i < 100; $i++) {
            $tSec = round(($i / 100) * 103.5, 3);
            $isCorner = ($i >= 16 && $i <= 21) || ($i >= 71 && $i <= 76);
            $csvRows[] = "{$i},".($isCorner ? '32.0,0.15,0.85,2,' : '69.0,1.0,0.0,6,').$tSec;
        }
        Http::fake([
            'https://garage61.net/api/v1/teams' => Http::response([
                'items' => [['id' => 't_club', 'name' => 'Club SimRacing', 'slug' => 'club-sim', 'isOwner' => false]],
            ], 200),
            'https://garage61.net/api/v1/tracks' => Http::response([
                'items' => [['id' => 55, 'name' => 'Circuit de Barcelona-Catalunya', 'variant' => 'Grand Prix', 'platform' => 'iracing']],
            ], 200),
            'https://garage61.net/api/v1/cars' => Http::response([
                'items' => [['id' => 99, 'name' => 'Porsche 911 GT3 R (992)', 'platform' => 'iracing']],
            ], 200),
            'https://garage61.net/api/v1/laps*' => function ($req) use ($csvRows) {
                if (str_ends_with($req->url(), '/csv')) {
                    return Http::response(implode("\n", $csvRows), 200);
                }
                if (str_contains($req->url(), '/laps/01J8BARCA_CLUB')) {
                    return Http::response([
                        'id' => '01J8BARCA_CLUB',
                        'lapTime' => 103.520,
                        'trackTemp' => 27.0,
                        'airTemp' => 20.0,
                        'track' => ['name' => 'Circuit de Barcelona-Catalunya - Grand Prix'],
                        'car' => ['name' => 'Porsche 911 GT3 R (992)'],
                        'driver' => ['nickName' => 'AmigoClubG61'],
                    ], 200);
                }

                return Http::response([
                    'items' => [[
                        'id' => '01J8BARCA_CLUB',
                        'lapTime' => 103.520,
                        'trackTemp' => 27.0,
                        'clean' => true,
                        'canViewTelemetry' => true,
                    ]],
                ], 200);
            },
        ]);

        $user->forceFill([
            'garage61_token' => 'oauth_live_tok',
            'garage61_auth_type' => 'oauth',
            'autopilot_enabled' => true,
        ])->save();
        $this->app['auth']->forgetGuards();

        $outLapBrief = $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson('/api/v1/telemetry/briefing', [
                'track_slug' => 'barcelona-gp',
                'track_name' => 'Circuit de Barcelona-Catalunya - Grand Prix',
                'track_length_km' => 4.657,
                'car_name' => 'Porsche 911 GT3 R (992)',
                'session_id' => 82001,
                'sub_session_id' => 82002,
                'track_temp_c' => 27.2,
                'air_temp_c' => 20.0,
                'is_wet' => false,
                'reason' => 'session_start',
            ]);
        $outLapBrief->assertOk();
        $this->assertNotNull($outLapBrief->json('matched_reference_lap_id'), 'Out-lap briefing must pull club G61 lap immediately');

        // And verify it ALSO seeded PaceFriend's global anonymized community pool (driver_name === null)!
        $barca = Track::query()->where('slug', 'barcelona-gp')->firstOrFail();
        $seededComm = ReferenceLap::query()
            ->where('track_id', $barca->id)
            ->where('source', 'pacefriend_community')
            ->firstOrFail();
        $this->assertNull($seededComm->user_id);
        $this->assertNull($seededComm->driver_name);
        $this->assertSame(103520, $seededComm->lap_time_ms);
    }

    /**
     * Build synthetic 250-sample telemetry for a 3-corner circuit with configurable Friction Circle lateral G.
     *
     * @return array<int, array<string, float|int>>
     */
    private function buildNavarraGripSamples(int $lapTimeMs, float $cornerLatG, float $earlyBrakeMeters): array
    {
        $samples = [];
        $steps = 250;
        $trackMeters = 3933.0;
        $stepMeters = $trackMeters / $steps;
        $earlyPctOffset = $earlyBrakeMeters / $trackMeters;
        $elapsedMs = 0.0;

        $zones = [
            [0.150, 0.180, 0.215],
            [0.450, 0.480, 0.515],
            [0.750, 0.780, 0.815],
        ];

        for ($i = 0; $i < $steps; $i++) {
            $pct = round($i / $steps, 4);
            $speed = 66.0;
            $throttle = 1.0;
            $brake = 0.0;
            $latG = 0.05;
            $longG = 0.25;
            $gear = 5;

            foreach ($zones as $idx => [$bPct, $aPct, $ePct]) {
                $effBrakePct = $idx === 0 ? ($bPct - $earlyPctOffset) : $bPct;
                if ($pct >= $effBrakePct && $pct <= $ePct) {
                    if ($pct < $aPct) {
                        $speed = $pct < ($aPct - 0.010) ? 44.0 : 29.0;
                        $brake = 0.82;
                        $throttle = 0.0;
                        $longG = -1.25;
                        $latG = $cornerLatG * 0.65;
                    } else {
                        $speed = $pct < ($aPct + 0.012) ? 28.5 : 46.0;
                        $brake = 0.0;
                        $throttle = $pct >= ($aPct + 0.008) ? 0.96 : 0.25;
                        $longG = 0.45;
                        $latG = $cornerLatG;
                    }
                    $gear = 2;
                    break;
                }
            }

            $steerRad = 0.0;
            if ($latG > 0.3) {
                // Smooth progressive turn-in so dSteer/dt stays realistic (< 120 deg/s)
                $steerRad = $brake > 0.1 ? -0.14 : -0.28;
            }

            $samples[] = [
                't_ms' => (int) round($elapsedMs),
                'pct' => $pct,
                'speed' => $speed,
                'throttle' => $throttle,
                'brake' => $brake,
                'lat_g' => round($latG, 3),
                'long_g' => round($longG, 3),
                'steer' => $steerRad,
                'yaw' => $latG > 0.3 ? -0.28 : 0.0,
                'lap' => 1,
                'gear' => $gear,
                'flags' => 0,
            ];
            $elapsedMs += ($stepMeters / $speed) * 1000.0;
        }

        $scale = $elapsedMs > 0 ? ($lapTimeMs / $elapsedMs) : 1.0;
        foreach ($samples as &$s) {
            $s['t_ms'] = (int) round($s['t_ms'] * $scale);
        }

        return $samples;
    }

    /**
     * Build synthetic Spa telemetry with realistic 64-bit Lat/Lon heading right at Turn 5 (Les Combes, pct ~ 0.28..0.33).
     *
     * @return array<int, array<string, float|int>>
     */
    private function buildGeoTrajectorySamples(int $lapTimeMs, float $narrowEntryTurn5Meters, bool $lateThrottleTurn5): array
    {
        $samples = [];
        $steps = 250;
        $lat = 50.4372000;
        $lon = 5.9714000;
        $headingRad = M_PI / 2.0; // Travelling due North (+Y) approaching Les Combes
        $stepMeters = 7004.0 / $steps;
        $elapsedMs = 0.0;

        for ($i = 0; $i < $steps; $i++) {
            $pct = round($i / $steps, 4);
            $speed = 70.0;
            $throttle = 1.0;
            $brake = 0.0;
            $steer = 0.0;
            $yaw = 0.0;

            // Right-hand corner around Les Combes (0.270 .. 0.330)
            if ($pct >= 0.270 && $pct <= 0.330) {
                $speed = $narrowEntryTurn5Meters > 0 ? 33.0 : 39.0; // Slower due to narrow entry!
                $brake = $pct <= 0.294 ? 0.85 : 0.0;
                $fullGasPct = $lateThrottleTurn5 ? 0.318 : 0.302;
                $throttle = $pct >= $fullGasPct ? 0.98 : 0.15;
                $headingRad -= 0.11; // Turning clockwise (Right-hander: turn_dir = -1, inside = East/+X)
                $steer = -0.45;
                $yaw = -0.28;
            }

            $lat += ($stepMeters * sin($headingRad)) / 110540.0;
            $lon += ($stepMeters * cos($headingRad)) / (111320.0 * cos(deg2rad(50.4372)));

            // Apply lateral shift toward inside (+East when travelling North into a right-hander) at Turn 5 entry!
            $sampleLon = $lon;
            if ($narrowEntryTurn5Meters > 0 && $pct >= 0.265 && $pct <= 0.295) {
                $sampleLon += $narrowEntryTurn5Meters / (111320.0 * cos(deg2rad(50.4372)));
            }

            $samples[] = [
                't_ms' => (int) round($elapsedMs),
                'pct' => $pct,
                'speed' => $speed,
                'throttle' => $throttle,
                'brake' => $brake,
                'steer' => $steer,
                'yaw' => $yaw,
                'lat' => round($lat, 7),
                'lon' => round($sampleLon, 7),
                'lap' => 1,
                'gear' => 4,
                'flags' => 0,
            ];

            $elapsedMs += ($stepMeters / $speed) * 1000.0;
        }

        $scale = $elapsedMs > 0 ? ($lapTimeMs / $elapsedMs) : 1.0;
        foreach ($samples as &$s) {
            $s['t_ms'] = (int) round($s['t_ms'] * $scale);
        }

        return $samples;
    }

    /**
     * Synthesize a byte-exact binary .ibt telemetry buffer for testing IbtFileParserService.
     */
    private function buildSyntheticBinaryIbtFile(float $trackTempC, float $airTempC): string
    {
        $yaml = "---\nWeekendInfo:\n TrackName: spa up\n TrackLength: 7.00 km\n TrackDisplayName: Circuit de Spa-Francorchamps\nDriverInfo:\n DriverCarIdx: 1\n Drivers:\n - CarIdx: 1\n   CarScreenName: Porsche 911 GT3 R (992)\n\0";

        $channels = [
            ['Speed', 4, 0],
            ['Brake', 4, 4],
            ['Throttle', 4, 8],
            ['Lap', 2, 12],
            ['LapDistPct', 4, 16],
            ['Gear', 2, 20],
            ['SessionTime', 5, 24],
            ['PlayerTrackSurface', 2, 32],
            ['TrackTempCrew', 4, 36],
            ['AirTemp', 4, 40],
        ];

        $varHdrOffset = 176; // 112 header + 64 diskSubHeader
        $varHdrBytes = '';
        foreach ($channels as [$name, $type, $offset]) {
            $entry = pack('VVV', $type, $offset, 1)
                .str_repeat("\0", 4)
                .str_pad($name, 32, "\0")
                .str_pad('', 64, "\0")
                .str_pad('', 32, "\0");
            $varHdrBytes .= $entry;
        }

        $yamlOffset = $varHdrOffset + strlen($varHdrBytes);
        $dataOffset = $yamlOffset + strlen($yaml);
        $bufLen = 48;
        $records = 80;

        $rows = '';
        for ($i = 0; $i < $records; $i++) {
            $pct = $i / ($records - 1);
            $simTime = 10.0 + ($pct * 137.5);
            $rows .= pack('g', 68.0)              // Speed
                .pack('g', $pct > 0.97 ? 0.9 : 0) // Brake
                .pack('g', $pct > 0.97 ? 0.0 : 1) // Throttle
                .pack('l', 1)                     // Lap 1
                .pack('g', $pct)                  // LapDistPct
                .pack('l', 5)                     // Gear
                .pack('e', $simTime)              // SessionTime (double)
                .pack('l', 3)                     // PlayerTrackSurface = OnTrack (3)
                .pack('g', $trackTempC)           // TrackTempCrew
                .pack('g', $airTempC)             // AirTemp
                .str_repeat("\0", 4);
        }

        // 112-byte irsdk_header
        $header = pack(
            'VVVVVVVVVV',
            2,
            1,
            20,
            1,
            strlen($yaml),
            $yamlOffset,
            count($channels),
            $varHdrOffset,
            1,
            $bufLen
        )
        .str_repeat("\0", 8) // pad1[2]
        .pack('VV', 1, $dataOffset).str_repeat("\0", 8)
        .str_repeat("\0", 48); // remaining 3 varBuf descriptors

        // 64-byte irsdk_diskSubHeader
        $diskSubHeader = pack('PeeVV', time(), 10.0, 147.5, 1, $records).str_repeat("\0", 32);

        return $header.$diskSubHeader.$varHdrBytes.$yaml.$rows;
    }

    /**
     * @return array<int, array<string, float|int>>
     */
    private function buildDriverEarlyBrakingSamples(int $lapTimeMs): array
    {
        $samples = [];
        $steps = 250;
        $elapsedMs = 0.0;
        $stepMeters = 7004.0 / $steps;

        for ($i = 0; $i < $steps; $i++) {
            $pct = round($i / $steps, 4);
            $speed = 74.0;
            $throttle = 1.0;
            $brake = 0.0;
            $gear = 6;

            // Chronic early braking starting at 0.964 instead of optimal 0.980 in Turn 1 La Source (~112m early / slow segment!)
            if ($pct >= 0.964 || $pct <= 0.032) {
                $speed = $pct <= 0.015 ? 18.5 : 27.0;
                $brake = $pct <= 0.014 || $pct >= 0.964 ? 0.85 : 0.0;
                $throttle = ($pct > 0.018 && $pct <= 0.032) ? 0.95 : 0.0;
                $gear = 1;
            } elseif ($pct >= 0.278 && $pct <= 0.326) {
                $speed = $pct < 0.296 ? 38.0 : 52.0;
                $brake = $pct < 0.294 ? 0.85 : 0.0;
                $throttle = $pct >= 0.297 ? 0.95 : 0.0;
                $gear = 3;
            } elseif ($pct >= 0.428 && $pct <= 0.474) {
                $speed = $pct < 0.449 ? 29.0 : 48.0;
                $brake = $pct < 0.446 ? 0.80 : 0.0;
                $throttle = $pct >= 0.451 ? 0.95 : 0.0;
                $gear = 2;
            } elseif ($pct >= 0.898 && $pct <= 0.948) {
                $speed = $pct < 0.921 ? 23.0 : 45.0;
                $brake = $pct < 0.918 ? 0.90 : 0.0;
                $throttle = $pct >= 0.924 ? 0.95 : 0.0;
                $gear = 2;
            }

            $samples[] = [
                't_ms' => (int) round($elapsedMs),
                'pct' => $pct,
                'speed' => $speed,
                'throttle' => $throttle,
                'brake' => $brake,
                'lap' => 1,
                'gear' => $gear,
                'flags' => 0,
            ];
            $elapsedMs += ($stepMeters / $speed) * 1000.0;
        }

        $scale = $elapsedMs > 0 ? ($lapTimeMs / $elapsedMs) : 1.0;
        foreach ($samples as &$s) {
            $s['t_ms'] = (int) round($s['t_ms'] * $scale);
        }

        return $samples;
    }

    public function test_drying_track_rival_dossier_catch_math_live_setup_and_adaptive_driver_dna(): void
    {
        $user = User::factory()->create([
            'name' => 'Vicent Grimaltos',
            'driver_callsign' => 'Vicent',
            'garage61_token' => 'g61-personal-oauth-token',
            'garage61_auth_type' => 'oauth',
            'preferences' => [
                'min_clean_laps' => 2,
                'corner_naming_mode' => 'both',
            ],
        ]);
        $token = $user->createToken('race-dna-test')->plainTextToken;
        $headers = ['Authorization' => "Bearer {$token}"];

        // 1. Race Lap 1: Wet start (wetness level 5) -> Lap 2: Track dries to level 2 despite weather_declared_wet = true!
        $lap1Resp = $this->postJson('/api/v1/telemetry/lap', [
            'track_slug' => 'spa-up',
            'track_name' => 'Circuit de Spa-Francorchamps',
            'track_length_km' => 7.004,
            'car_name' => 'Porsche 911 GT3 R (992)',
            'session_id' => 99100,
            'sub_session_id' => 99101,
            'lap_number' => 1,
            'lap_time_ms' => 141200,
            'is_clean' => true,
            'track_temp_c' => 24.0,
            'air_temp_c' => 19.0,
            'is_wet' => true,
            'fuel_level_l' => 42.0,
            'fuel_used_l' => 3.25,
            'samples' => $this->buildHighGripSamplesWithAbs(141200, false),
            'race_context' => [
                'session_type' => 'race',
                'class_position' => 3,
                'laps_remain' => 6,
                'track_wetness_level' => 5,
                'weather_declared_wet' => true,
                'precipitation' => 0.0,
                'player_compound' => 0,
            ],
        ], $headers)->assertCreated();

        // Lap 2: Track has dried (is_wet = false, track_wetness_level = 2, weather_declared_wet STILL true!)
        // + Rival ahead Marco Rossi (C 1.38, 2 off-tracks, fuel-only pit stop, weak S2)
        // + Catch math: gap 2.0s, catching 0.8s/lap with 5 laps left -> WILL catch before checkered!
        // + Live CarSetup BrakeBias 56.4% with heavy ABS saturation in >= 2 corners!
        $lap2Resp = $this->postJson('/api/v1/telemetry/lap', [
            'track_slug' => 'spa-up',
            'track_name' => 'Circuit de Spa-Francorchamps',
            'track_length_km' => 7.004,
            'car_name' => 'Porsche 911 GT3 R (992)',
            'session_id' => 99100,
            'sub_session_id' => 99101,
            'lap_number' => 2,
            'lap_time_ms' => 139000,
            'is_clean' => true,
            'track_temp_c' => 25.0,
            'air_temp_c' => 19.5,
            'is_wet' => false,
            'fuel_level_l' => 38.75,
            'fuel_used_l' => 3.25,
            'samples' => $this->buildHighGripSamplesWithAbs(139000, true),
            'race_context' => [
                'session_type' => 'race',
                'class_position' => 3,
                'laps_remain' => 5,
                'gap_ahead_s' => 2.0,
                'ahead_last_lap_ms' => 139800,
                'gap_behind_s' => 3.8,
                'behind_last_lap_ms' => 139600,
                'track_wetness_level' => 2,
                'weather_declared_wet' => true,
                'precipitation' => 0.0,
                'player_compound' => 0,
                'setup' => [
                    'brake_bias_pct' => 56.4,
                    'abs_level' => 4,
                    'tc_level' => 3,
                    'wing_setting' => '5 deg',
                ],
                'ahead_rival' => [
                    'car_idx' => 4,
                    'driver_name' => 'Marco Rossi',
                    'car_number' => '46',
                    'irating' => 2180,
                    'lic_string' => 'C 1.38',
                    'car_name' => 'Ferrari 296 GT3',
                    'off_tracks' => 2,
                    'stint_laps' => 1,
                    'last_pit_stop_s' => 7.4,
                    'changed_tyres' => false,
                    'sector_ms' => [0, 0, 0, 0, 0, 0],
                ],
                'behind_rival' => [
                    'car_idx' => 7,
                    'driver_name' => 'Lukas Weber',
                    'irating' => 2400,
                    'lic_string' => 'A 3.50',
                ],
            ],
        ], $headers)->assertCreated();

        $lap2Speech = implode(' | ', array_column($lap2Resp->json('radio_callouts'), 'text'));
        $this->assertStringContainsString('El carril ya está completamente seco', $lap2Speech);
        $this->assertStringContainsString('Rossi', $lap2Speech);
        $this->assertStringContainsString('licencia C 1.38', $lap2Speech);
        $this->assertStringContainsString('se ha salido 2 veces', $lap2Speech);
        $this->assertStringContainsString('sin cambiar ruedas', $lap2Speech);
        $this->assertStringContainsString('sí llegas', $lap2Speech);
        $this->assertStringContainsString('reparto de frenada adelantado en 56,4', $lap2Speech);

        // 2. Verify Unreachable Ahead Rival ("no llegamos salvo error suyo") + Safe Cushion Behind
        $lap5Resp = $this->postJson('/api/v1/telemetry/lap', [
            'track_slug' => 'spa-up',
            'track_name' => 'Circuit de Spa-Francorchamps',
            'track_length_km' => 7.004,
            'car_name' => 'Porsche 911 GT3 R (992)',
            'session_id' => 99100,
            'sub_session_id' => 99101,
            'lap_number' => 5,
            'lap_time_ms' => 139000,
            'is_clean' => true,
            'track_temp_c' => 25.5,
            'air_temp_c' => 20.0,
            'is_wet' => false,
            'fuel_level_l' => 32.25,
            'fuel_used_l' => 3.25,
            'samples' => $this->buildHighGripSamplesWithAbs(139000, false),
            'race_context' => [
                'session_type' => 'race',
                'class_position' => 2,
                'laps_remain' => 3,
                'gap_ahead_s' => 4.2,
                'ahead_last_lap_ms' => 139600, // 0.6s/lap gain -> 7 laps needed vs 3 remaining -> unreachable!
                'gap_behind_s' => 3.5,
                'behind_last_lap_ms' => 138400, // Behind gaining 0.6s/lap -> needs 5.8 laps vs 3 remaining -> safe cushion!
                'track_wetness_level' => 1,
                'ahead_rival' => [
                    'car_idx' => 9,
                    'driver_name' => 'Pierre Laurent',
                    'irating' => 3100,
                    'lic_string' => 'A 4.40',
                ],
                'behind_rival' => [
                    'car_idx' => 7,
                    'driver_name' => 'Lukas Weber',
                ],
            ],
        ], $headers)->assertCreated();

        $lap5Speech = implode(' | ', array_column($lap5Resp->json('radio_callouts'), 'text'));
        $this->assertStringContainsString('no llegamos salvo error suyo', $lap5Speech);
        $this->assertStringContainsString('colchón de sobra', $lap5Speech);

        // 3. Natural Voice Query about live setup & best recorded setup
        $voiceResp = $this->postJson('/api/v1/telemetry/voice-query', [
            'track_slug' => 'spa-up',
            'car_name' => 'Porsche 911 GT3 R (992)',
            'transcript' => '¿Qué reparto de frenada llevo ahora mismo?',
            'race_context' => [
                'track_temp_c' => 25.0,
                'setup' => ['brake_bias_pct' => 54.8, 'tc_level' => 3, 'abs_level' => 4],
            ],
        ], $headers)->assertOk();
        $this->assertStringContainsString('54,8 por ciento', $voiceResp->json('reply_text'));
        $this->assertStringContainsString('Tu mejor vuelta aquí fue con 56,4', $voiceResp->json('reply_text'));

        // 4. Adaptive Pedagogical Reframing: if 'early_braking' has backfired >= 3 times for this driver,
        // CoachDiagnosticService reframes 'early_braking' -> 'overslow_apex' automatically!
        $profile = \App\Models\DriverProfile::query()->where('user_id', $user->id)->firstOrFail();
        $this->assertGreaterThanOrEqual(3, $profile->laps_analyzed);
        $this->assertEqualsWithDelta(3.25, $profile->car_fuel_history['porsche 911 gt3 r (992)@spa-up'], 0.05);

        $profile->update([
            'issue_effectiveness' => [
                'early_braking' => ['attempts' => 4, 'avg_delta_ms' => 110, 'incidents' => 2],
            ],
        ]);

        // Upload an optimal reference + 2 clean practice laps with chronic early braking in Turn 1
        $track = Track::query()->where('slug', 'spa-up')->firstOrFail();
        $optSamples = $this->buildDriverEarlyBrakingSamples(136500);
        // Shift optimal reference brake later at 0.982 so driver's 0.964 is +126m early_braking
        foreach ($optSamples as &$s) {
            if ($s['pct'] >= 0.964 && $s['pct'] < 0.982) {
                $s['speed'] = 74.0;
                $s['brake'] = 0.0;
                $s['throttle'] = 1.0;
            }
        }
        unset($s);
        $normalizer = app(\App\Services\Telemetry\TelemetryNormalizerService::class);
        ReferenceLap::query()->create([
            'user_id' => $user->id,
            'track_id' => $track->id,
            'car_name' => 'Porsche 911 GT3 R (992)',
            'source' => 'manual_upload',
            'driver_name' => 'Target Pro',
            'lap_time_ms' => 136500,
            'track_temp_c' => 25.0,
            'air_temp_c' => 20.0,
            'is_wet' => false,
            'normalized_points' => $normalizer->normalizeSamples($optSamples),
            'corner_baselines' => $normalizer->extractCornerBaselines($optSamples, $track->corners ?? [], 136500, 7.004, true),
            'sector_baselines' => $normalizer->extractSectorMetrics($optSamples, $track->effectiveSectors(), 136500, 7.004, true),
        ]);

        for ($pLap = 1; $pLap <= 2; $pLap++) {
            $pracResp = $this->postJson('/api/v1/telemetry/lap', [
                'track_slug' => 'spa-up',
                'track_name' => 'Circuit de Spa-Francorchamps',
                'track_length_km' => 7.004,
                'car_name' => 'Porsche 911 GT3 R (992)',
                'session_id' => 99200,
                'sub_session_id' => 99201,
                'lap_number' => $pLap,
                'lap_time_ms' => 138800,
                'is_clean' => true,
                'track_temp_c' => 25.0,
                'air_temp_c' => 20.0,
                'is_wet' => false,
                'samples' => $this->buildDriverEarlyBrakingSamples(138800),
            ], $headers)->assertCreated();
        }

        $this->assertSame('overslow_apex', $pracResp->json('coaching_plan.primary_issue'));

        // 5. Sync Personal History from Garage 61 (`GET /laps?drivers=me`) via web settings endpoint
        $g61CsvRows = ['LapDistPct,Speed,Throttle,Brake,Gear,LapCurrentLapTime'];
        for ($i = 0; $i < 80; $i++) {
            $tSec = round(($i / 80) * 107.45, 3);
            $g61CsvRows[] = "{$i},".(($i >= 25 && $i <= 30) ? '28.0,0.1,0.9,2,' : '72.0,1.0,0.0,6,').$tSec;
        }
        Http::fake([
            'https://garage61.net/api/v1/tracks' => Http::response([
                'items' => [['id' => 77, 'name' => 'Autodromo Nazionale Monza', 'variant' => 'Full', 'platform' => 'iracing']],
            ], 200),
            'https://garage61.net/api/v1/analyses*' => Http::response([
                'items' => [['id' => 'an_1', 'track' => ['id' => 77, 'name' => 'Autodromo Nazionale Monza']]],
            ], 200),
            'https://garage61.net/api/v1/laps*' => function ($req) use ($g61CsvRows) {
                if (str_ends_with($req->url(), '/csv')) {
                    return Http::response(implode("\n", $g61CsvRows), 200);
                }
                if (str_contains($req->url(), '/laps/g61_own_hist_1')) {
                    return Http::response([
                        'id' => 'g61_own_hist_1',
                        'lapTime' => 107.450,
                        'trackTemp' => 26.0,
                        'airTemp' => 20.0,
                        'fuelUsed' => 2.65,
                        'track' => ['name' => 'Autodromo Nazionale Monza', 'length' => 5.793],
                        'car' => ['name' => 'Ferrari 296 GT3'],
                        'driver' => ['firstName' => 'Vicent', 'lastName' => 'Grimaltos'],
                    ], 200);
                }
                parse_str((string) parse_url($req->url(), PHP_URL_QUERY), $q);
                $this->assertNotEmpty($q['tracks'] ?? null, 'Garage 61 /laps requires non-empty tracks query param');

                return Http::response([
                    'items' => [[
                        'id' => 'g61_own_hist_1',
                        'lapTime' => 107.450,
                        'trackTemp' => 26.0,
                        'airTemp' => 20.0,
                        'fuelUsed' => 2.65,
                        'clean' => true,
                        'canViewTelemetry' => true,
                        'track' => ['name' => 'Autodromo Nazionale Monza', 'length' => 5793],
                        'car' => ['name' => 'Ferrari 296 GT3'],
                    ]],
                ], 200);
            },
        ]);

        $this->app['auth']->forgetGuards();
        $this->actingAs($user, 'web')
            ->post('/settings/garage61/sync-history')
            ->assertRedirect();

        $profile->refresh();
        $this->assertNotNull($profile->g61_synced_at);
        $this->assertEqualsWithDelta(2.65, $profile->car_fuel_history['ferrari 296 gt3@monza-full'], 0.05);
    }

    /**
     * @return array<int, array<string, float|int>>
     */
    private function buildHighGripSamplesWithAbs(int $lapTimeMs, bool $heavyFrontAbs): array
    {
        $samples = $this->buildDriverEarlyBrakingSamples($lapTimeMs);
        if ($heavyFrontAbs) {
            foreach ($samples as &$s) {
                if ((float) $s['brake'] >= 0.5) {
                    $s['flags'] = 8; // FLAG_ABS_ACTIVE = 0x08 (8)
                }
            }
            unset($s);
        }

        return $samples;
    }

    public function test_race_grid_sof_briefing_personal_g61_entry_clean_air_1b_milestones_and_tactical_pulse(): void
    {
        $csvRows = ['LapDistPct,Speed,Throttle,Brake,Gear,LapCurrentLapTime'];
        for ($i = 0; $i < 80; $i++) {
            $tSec = round(($i / 80) * 136.5, 3);
            $csvRows[] = "{$i},".(($i >= 25 && $i <= 30) ? '28.0,0.1,0.9,2,' : '72.0,1.0,0.0,6,').$tSec;
        }
        Http::fake([
            'https://garage61.net/api/v1/tracks' => Http::response([
                'items' => [['id' => 111, 'name' => 'Circuit de Spa-Francorchamps', 'variant' => 'Up', 'platform' => 'iracing']],
            ], 200),
            'https://garage61.net/api/v1/cars' => Http::response([
                'items' => [['id' => 222, 'name' => 'Porsche 911 GT3 R (992)', 'platform' => 'iracing']],
            ], 200),
            'https://garage61.net/api/v1/laps*' => function ($req) use ($csvRows) {
                if (str_ends_with($req->url(), '/csv')) {
                    return Http::response(implode("\n", $csvRows), 200);
                }
                if (str_contains($req->url(), '/laps/g61_pers_spa_1')) {
                    return Http::response([
                        'id' => 'g61_pers_spa_1',
                        'lapTime' => 136.5,
                        'trackTemp' => 25.0,
                        'airTemp' => 20.0,
                        'fuelUsed' => 3.1,
                        'track' => ['name' => 'Circuit de Spa-Francorchamps', 'length' => 7.004],
                        'car' => ['name' => 'Porsche 911 GT3 R (992)'],
                        'driver' => ['firstName' => 'Vicent', 'lastName' => 'Grimaltos'],
                    ], 200);
                }

                return Http::response([
                    'items' => [[
                        'id' => 'g61_pers_spa_1',
                        'lapTime' => 136.5,
                        'trackTemp' => 25.0,
                        'airTemp' => 20.0,
                        'clean' => true,
                        'canViewTelemetry' => true,
                    ]],
                ], 200);
            },
        ]);

        $user = User::factory()->create([
            'name' => 'Vicent Grimaltos',
            'driver_callsign' => 'Vicent',
            'garage61_token' => 'g61-personal-token',
            'garage61_auth_type' => 'oauth',
            'autopilot_enabled' => false, // Even with Autopilot OFF, Option 1 pulls own personal G61 best!
            'preferences' => [
                'min_clean_laps' => 2,
                'crewchief_coexistence' => true,
            ],
        ]);
        $token = $user->createToken('race-pulse-test')->plainTextToken;
        $headers = ['Authorization' => "Bearer {$token}"];

        // 1. Grid Briefing: P8 of 20, SOF 2340, iRating seed 3rd, ahead Rossi (C 1.3), behind Weber (2850), wind 24 km/h
        $grid = $this->postJson('/api/v1/telemetry/briefing', [
            'track_slug' => 'spa-up',
            'track_name' => 'Circuit de Spa-Francorchamps',
            'track_length_km' => 7.004,
            'car_name' => 'Porsche 911 GT3 R (992)',
            'session_id' => 99500,
            'sub_session_id' => 99501,
            'track_temp_c' => 25.0,
            'air_temp_c' => 20.0,
            'is_wet' => false,
            'fuel_level_l' => 45.0,
            'reason' => 'session_start',
            'race_context' => [
                'session_type' => 'race',
                'class_position' => 8,
                'cars_in_class' => 20,
                'class_sof' => 2340,
                'expected_class_pos' => 3,
                'laps_remain' => 10,
                'wind_speed_kmh' => 24.0,
                'incident_limit' => 17,
                'ahead_rival' => ['car_idx' => 2, 'driver_name' => 'Marco Rossi', 'irating' => 2100, 'lic_string' => 'C 1.30'],
                'behind_rival' => ['car_idx' => 3, 'driver_name' => 'Lukas Weber', 'irating' => 2850, 'lic_string' => 'A 3.90'],
            ],
        ], $headers)->assertOk();

        $this->assertNotNull($grid->json('matched_reference_lap_id'), 'Option 1 must auto-import own G61 best lap on entry');
        $gridSpeech = $grid->json('radio_callouts.0.text');
        $this->assertStringContainsString('Sales P8 de 20 con SOF de 2340', $gridSpeech);
        $this->assertStringContainsString('por iRating eres 3º', $gridSpeech);
        $this->assertStringContainsString('Rossi', $gridSpeech);
        $this->assertStringContainsString('Weber', $gridSpeech);
        $this->assertStringContainsString('viento de 24', $gridSpeech);

        // 2. Option 1.B + Tactical Pulse + Live Rival Off-Track + Milestones
        // Laps 1 & 2 with rival at 1.8s (NOT clean air > 5s) -> corner coaching MUST stay silenced!
        $lap1 = $this->postJson('/api/v1/telemetry/lap', [
            'track_slug' => 'spa-up',
            'car_name' => 'Porsche 911 GT3 R (992)',
            'session_id' => 99500,
            'sub_session_id' => 99501,
            'lap_number' => 1,
            'lap_time_ms' => 139000,
            'is_clean' => true,
            'track_temp_c' => 25.0,
            'samples' => $this->buildDriverEarlyBrakingSamples(139000),
            'race_context' => [
                'session_type' => 'race',
                'class_position' => 6,
                'laps_remain' => 9,
                'gap_ahead_s' => 1.8,
                'ahead_last_lap_ms' => 139050,
                'gap_behind_s' => 2.4,
                'ahead_rival' => ['car_idx' => 2, 'driver_name' => 'Marco Rossi', 'off_tracks' => 0],
            ],
        ], $headers)->assertCreated();
        $this->assertNull($lap1->json('coaching_plan'));

        // Lap 2: No major event -> Tactical Race Pulse fires ("P6, delante a 1,8...") + corner coaching still silenced!
        $lap2 = $this->postJson('/api/v1/telemetry/lap', [
            'track_slug' => 'spa-up',
            'car_name' => 'Porsche 911 GT3 R (992)',
            'session_id' => 99500,
            'sub_session_id' => 99501,
            'lap_number' => 2,
            'lap_time_ms' => 139000,
            'is_clean' => true,
            'track_temp_c' => 25.0,
            'samples' => $this->buildDriverEarlyBrakingSamples(139000),
            'race_context' => [
                'session_type' => 'race',
                'class_position' => 6,
                'laps_remain' => 8,
                'gap_ahead_s' => 1.8,
                'ahead_last_lap_ms' => 139050,
                'gap_behind_s' => 2.4,
                'ahead_rival' => ['car_idx' => 2, 'driver_name' => 'Marco Rossi', 'off_tracks' => 0],
            ],
        ], $headers)->assertCreated();
        $this->assertNull($lap2->json('coaching_plan'));
        $lap2Text = implode(' | ', array_column($lap2->json('radio_callouts'), 'text'));
        $this->assertStringContainsString('P6, delante a 1,8', $lap2Text);

        // Lap 5: Halfway milestone + live rival off_tracks spike (0 -> 1)!
        $lap5 = $this->postJson('/api/v1/telemetry/lap', [
            'track_slug' => 'spa-up',
            'car_name' => 'Porsche 911 GT3 R (992)',
            'session_id' => 99500,
            'sub_session_id' => 99501,
            'lap_number' => 5,
            'lap_time_ms' => 139000,
            'is_clean' => true,
            'track_temp_c' => 25.0,
            'samples' => $this->buildDriverEarlyBrakingSamples(139000),
            'race_context' => [
                'session_type' => 'race',
                'class_position' => 6,
                'laps_remain' => 5,
                'gap_ahead_s' => 1.6,
                'gap_behind_s' => 2.7,
                'ahead_rival' => ['car_idx' => 2, 'driver_name' => 'Marco Rossi', 'off_tracks' => 1],
            ],
        ], $headers)->assertCreated();
        $lap5Text = implode(' | ', array_column($lap5->json('radio_callouts'), 'text'));
        $this->assertStringContainsString('últimas 5 vueltas', $lap5Text);
        $this->assertStringContainsString('acaba de salirse de pista', $lap5Text);

        // Laps 6, 7, 8 in VERY CLEAN AIR (> 5s gaps) -> 3rd consecutive clean-air lap unlocks 1.B corner coaching!
        for ($l = 6; $l <= 8; $l++) {
            $cleanAirResp = $this->postJson('/api/v1/telemetry/lap', [
                'track_slug' => 'spa-up',
                'car_name' => 'Porsche 911 GT3 R (992)',
                'session_id' => 99500,
                'sub_session_id' => 99501,
                'lap_number' => $l,
                'lap_time_ms' => 139000,
                'is_clean' => true,
                'track_temp_c' => 25.0,
                'samples' => $this->buildDriverEarlyBrakingSamples(139000),
                'race_context' => [
                    'session_type' => 'race',
                    'class_position' => 5,
                    'laps_remain' => 10 - $l,
                    'gap_ahead_s' => 7.5,
                    'gap_behind_s' => 8.2,
                ],
            ], $headers)->assertCreated();
        }
        $this->assertNotNull($cleanAirResp->json('coaching_plan'), 'Option 1.B should unlock corner cue after >= 3 very-clean-air laps');
    }

    public function test_on_demand_practice_setup_mode_imo_garage_clicks_and_race_wheel_only(): void
    {
        $user = User::factory()->create([
            'name' => 'Vicent Grimaltos',
            'driver_callsign' => 'Vicent',
        ]);
        $token = $user->createToken('setup-eng-test')->plainTextToken;
        $headers = ['Authorization' => "Bearer {$token}"];

        // 1. Practice lap with CarSetup (ABS=4, TC=3, BB=56.2%) + heavy ABS saturation
        $this->postJson('/api/v1/telemetry/lap', [
            'track_slug' => 'spa-up',
            'car_name' => 'Porsche 911 GT3 Cup (992.2)',
            'session_id' => 99600,
            'sub_session_id' => 99601,
            'lap_number' => 1,
            'lap_time_ms' => 139500,
            'is_clean' => true,
            'track_temp_c' => 25.0,
            'samples' => $this->buildHighGripSamplesWithAbs(139500, true),
            'race_context' => [
                'session_type' => 'practice',
                'setup' => [
                    'brake_bias_pct' => 56.2,
                    'abs_level' => 4,
                    'tc_level' => 3,
                    'lf_camber_deg' => -3.1,
                    'front_arb' => '3',
                    'rear_arb' => '2',
                ],
            ],
        ], $headers)->assertCreated();

        // 2. Voice command: Activate "Modo setup" in Practice
        $actResp = $this->postJson('/api/v1/telemetry/voice-query', [
            'transcript' => 'Activa modo setup',
            'race_context' => ['session_type' => 'practice'],
        ], $headers)->assertOk();
        $this->assertStringContainsString('Modo setup activado', $actResp->json('reply_text'));

        // 3. Pit stop with 12-band I/M/O temps (LF outer 91°C vs inner 92°C -> needs more negative camber!)
        $pitResp = $this->postJson('/api/v1/telemetry/pit-stop', [
            'lf_temp_c' => 91.0,
            'rf_temp_c' => 86.0,
            'lr_temp_c' => 84.0,
            'rr_temp_c' => 83.0,
            'tyre_imo_c' => [91.0, 90.0, 92.0, 88.0, 86.0, 84.0, 85.0, 84.0, 83.0, 84.0, 83.0, 82.0],
            'session_type' => 'practice',
            'laps_completed' => 2,
        ], $headers)->assertOk();
        $pitSpeech = implode(' | ', array_column($pitResp->json('radio_callouts'), 'text'));
        $this->assertStringContainsString('Propuesta de garaje', $pitSpeech);
        $this->assertStringContainsString('caída negativa', $pitSpeech);

        // 4. Voice symptom query in Practice -> garage clicks, then deactivate
        $symResp = $this->postJson('/api/v1/telemetry/voice-query', [
            'transcript' => 'El coche se va de morro, ¿qué toco en el setup?',
            'race_context' => ['session_type' => 'practice'],
        ], $headers)->assertOk();
        $this->assertStringContainsString('estabilizadora delantera', $symResp->json('reply_text'));

        $deactResp = $this->postJson('/api/v1/telemetry/voice-query', [
            'transcript' => 'Desactiva modo setup',
            'race_context' => ['session_type' => 'practice'],
        ], $headers)->assertOk();
        $this->assertStringContainsString('Modo setup desactivado', $deactResp->json('reply_text'));

        // 5. In Race mode, garage is locked -> "Modo setup" refuses & symptom returns wheel-only advice
        $raceLockResp = $this->postJson('/api/v1/telemetry/voice-query', [
            'transcript' => 'Modo setup',
            'race_context' => ['session_type' => 'race'],
        ], $headers)->assertOk();
        $this->assertStringContainsString('En carrera el garaje está cerrado', $raceLockResp->json('reply_text'));

        $raceWheelResp = $this->postJson('/api/v1/telemetry/voice-query', [
            'transcript' => 'Se va de atrás, ¿qué toco en el setup?',
            'race_context' => ['session_type' => 'race', 'setup' => ['brake_bias_pct' => 56.0, 'tc_level' => 0, 'abs_level' => 0]],
        ], $headers)->assertOk();
        $this->assertStringContainsString('En carrera solo volante', $raceWheelResp->json('reply_text'));
        $this->assertStringNotContainsString('control de tracción', $raceWheelResp->json('reply_text'));
    }

    public function test_car_engineering_handbook_and_stint_tyre_degradation_prediction(): void
    {
        $cup9922 = \App\Services\Coaching\CarEngineeringHandbook::forCar('Porsche 911 GT3 Cup (992.2)', ['abs_level' => 4, 'tc_level' => 3]);
        $this->assertStringContainsString('992.2', $cup9922['class']);
        $this->assertStringContainsString('ABS 0–11', $cup9922['aids_range']);

        $user = User::factory()->create(['name' => 'Vicent Grimaltos', 'driver_callsign' => 'Vicent']);
        $token = $user->createToken('deg-test')->plainTextToken;
        $headers = ['Authorization' => "Bearer {$token}"];

        // Simulate a 6-lap dry stint where tyres degrade from 138.0s -> 139.2s (+1.2s total drop!)
        $lapTimes = [138000, 138100, 138250, 138600, 138950, 139300];
        $lastSpeech = '';
        foreach ($lapTimes as $idx => $ms) {
            $resp = $this->postJson('/api/v1/telemetry/lap', [
                'track_slug' => 'spa-up',
                'car_name' => 'Porsche 911 GT3 Cup (992.2)',
                'session_id' => 99700,
                'sub_session_id' => 99701,
                'lap_number' => $idx + 1,
                'lap_time_ms' => $ms,
                'is_clean' => true,
                'track_temp_c' => 27.0,
                'samples' => $this->buildDriverEarlyBrakingSamples($ms),
                'race_context' => [
                    'session_type' => 'race',
                    'class_position' => 4,
                    'laps_remain' => 10 - $idx,
                ],
            ], $headers)->assertCreated();
            $lastSpeech = implode(' | ', array_column($resp->json('radio_callouts'), 'text'));
        }

        $this->assertStringContainsString('Atento al desgaste', $lastSpeech);
        $this->assertStringContainsString('décimas por vuelta', $lastSpeech);

        $voiceDeg = $this->postJson('/api/v1/telemetry/voice-query', [
            'transcript' => '¿Cómo van mis gomas?',
            'race_context' => ['session_type' => 'race'],
        ], $headers)->assertOk();
        $this->assertStringContainsString('pierdes', $voiceDeg->json('reply_text'));
        $this->assertStringContainsString('décimas por vuelta', $voiceDeg->json('reply_text'));
    }

    public function test_bottoming_wing_balance_setup_and_groq_connection_test_endpoint(): void
    {
        $user = User::factory()->create(['name' => 'Vicent Grimaltos', 'driver_callsign' => 'Vicent']);
        $token = $user->createToken('bottoming-test')->plainTextToken;
        $headers = ['Authorization' => "Bearer {$token}"];

        // Practice lap with front bottoming (2.8mm) + wing_setting + symptom understeer + low top speed (246 km/h)
        $this->postJson('/api/v1/telemetry/lap', [
            'track_slug' => 'spa-up',
            'car_name' => 'Porsche 911 GT3 R (992)',
            'session_id' => 99800,
            'sub_session_id' => 99801,
            'lap_number' => 1,
            'lap_time_ms' => 139800,
            'is_clean' => true,
            'track_temp_c' => 25.0,
            'samples' => $this->buildDriverEarlyBrakingSamples(139800),
            'race_context' => [
                'session_type' => 'practice',
                'min_front_ride_mm' => 2.8,
                'max_speed_kmh' => 246.0,
                'setup' => [
                    'brake_bias_pct' => 54.5,
                    'lf_ride_mm' => 52.0,
                    'wing_setting' => '6 deg',
                ],
            ],
        ], $headers)->assertCreated();

        $botResp = $this->postJson('/api/v1/telemetry/voice-query', [
            'transcript' => 'Se va de morro en rápida, ¿qué toco en el setup?',
            'race_context' => ['session_type' => 'practice'],
        ], $headers)->assertOk();
        $this->assertStringContainsString('altura delantera de 52 a 54 milímetros', $botResp->json('reply_text'));
        $this->assertStringContainsString('alerón trasero de 6 a 5', $botResp->json('reply_text'));

        $timeResp = $this->postJson('/api/v1/telemetry/voice-query', [
            'transcript' => '¿Qué hora es?',
            'race_context' => ['session_type' => 'practice'],
        ], $headers)->assertOk();
        $this->assertStringContainsString('Son las ', $timeResp->json('reply_text'));

        // Verify Groq usage tracking, short-term memory (2nd turn), and daily quota fallback
        $user->forceFill(['preferences' => [
            'groq_api_key_enc' => \Illuminate\Support\Facades\Crypt::encryptString('gsk_valid_test'),
            'groq_daily_limit' => 1,
        ]])->save();
        $this->app['auth']->forgetGuards();
        \Illuminate\Support\Facades\Cache::forget("pacefriend:voice_history:{$user->id}");

        Http::fake([
            'https://api.groq.com/openai/v1/chat/completions' => Http::response([
                'choices' => [['message' => ['content' => json_encode([
                    'reply_text' => 'Entendido Vicent, vamos con calma.',
                    'pit_commands' => [],
                ])]]],
                'usage' => ['prompt_tokens' => 120, 'completion_tokens' => 15, 'total_tokens' => 135],
            ], 200, [
                'x-ratelimit-remaining-requests' => '14399',
                'x-ratelimit-limit-requests' => '14400',
                'x-ratelimit-remaining-tokens' => '499865',
            ]),
        ]);

        $this->postJson('/api/v1/telemetry/voice-query', [
            'transcript' => '¿Qué tal me ves hoy?',
            'race_context' => ['session_type' => 'practice'],
        ], $headers)->assertOk()->assertJson(['reply_text' => 'Entendido Vicent, vamos con calma.']);

        $user->refresh();
        $usage = $user->radioSettings()['groq_usage'];
        $this->assertSame(1, $usage['requests_today']);
        $this->assertSame(135, $usage['total_tokens_today']);
        $this->assertSame(14399, $usage['ratelimit']['remaining_requests']);

        // 2nd call hits groq_daily_limit=1 -> falls back cleanly to deterministic local engine (0 Groq calls)
        $fallbackResp = $this->postJson('/api/v1/telemetry/voice-query', [
            'transcript' => '¿Qué hora es?',
            'race_context' => ['session_type' => 'practice'],
        ], $headers)->assertOk();
        $this->assertStringContainsString('Son las ', $fallbackResp->json('reply_text'));

        // Test Groq connection endpoint
        Http::fake([
            'https://api.groq.com/openai/v1/models' => Http::response(['data' => [['id' => 'llama-3.3-70b-versatile']]], 200),
        ]);
        $user->forceFill(['preferences' => ['groq_api_key_enc' => \Illuminate\Support\Facades\Crypt::encryptString('gsk_valid_test')]])->save();

        $this->app['auth']->forgetGuards();
        $this->actingAs($user, 'web')
            ->postJson('/settings/radio/test-groq')
            ->assertOk()
            ->assertJson(['ok' => true]);

        // Verify public /help works for guests & Dashboard/Live work for authenticated users
        $this->app['auth']->forgetGuards();
        $this->get('/help')->assertOk();
        $this->actingAs($user, 'web')->get('/dashboard')->assertOk();
        $this->actingAs($user, 'web')->get('/live')->assertOk();
        $this->actingAs($user, 'web')->get('/help')->assertOk();
        $this->actingAs($user, 'web')->getJson('/live/state')
            ->assertOk()
            ->assertJsonPath('session.setup.wing_setting', '6 deg');

        // Verify native Spotter toggle & 14-clip RAM pack in heartbeat
        $this->actingAs($user, 'web')->put('/settings/radio', [
            'voice_id' => 'es-ES-AlvaroNeural',
            'radio_beep' => true,
            'pit_wall_fx' => true,
            'finish_callout_mode' => 'full',
            'min_clean_laps' => 3,
            'fuel_alerts' => true,
            'tyre_temp_alerts' => true,
            'spotter_enabled' => true,
            'spotter_voice_id' => 'es-ES-ElviraNeural',
        ])->assertRedirect();

        $hb = $this->postJson('/api/v1/telemetry/heartbeat', [
            'state' => 'in_session',
            'track_name' => 'Spa',
            'has_spotter_pack' => false,
        ], $headers)->assertOk();
        $hb->assertJsonPath('spotter_enabled', true);
        $this->assertCount(14, $hb->json('spotter_clips'));

        // Toggle Spotter OFF and back ON by voice (PTT)
        $offVoice = $this->postJson('/api/v1/telemetry/voice-query', [
            'transcript' => 'Desactiva el spotter',
        ], $headers)->assertOk();
        $offVoice->assertJsonPath('spotter_enabled', false);
        $this->assertStringContainsString('Spotter desactivado', $offVoice->json('reply_text'));

        $onVoice = $this->postJson('/api/v1/telemetry/voice-query', [
            'transcript' => 'Activa el spotter',
        ], $headers)->assertOk();
        $onVoice->assertJsonPath('spotter_enabled', true);
        $this->assertCount(14, $onVoice->json('spotter_clips'));

        // Live Voice Controls: disable corner coaching, mute engineer, rename corners, auto pit
        $noCorners = $this->postJson('/api/v1/telemetry/voice-query', [
            'transcript' => 'No me des consejos de conducción',
        ], $headers)->assertOk();
        $noCorners->assertJsonPath('clear_coaching_plan', true);
        $this->assertFalse($user->fresh()->radioSettings()['corner_coaching_enabled']);

        $muteEng = $this->postJson('/api/v1/telemetry/voice-query', [
            'transcript' => 'Silencia al ingeniero',
        ], $headers)->assertOk();
        $muteEng->assertJsonPath('clear_coaching_plan', true);
        $this->assertTrue($user->fresh()->radioSettings()['engineer_muted']);

        // While muted, hazard/briefing callouts are suppressed cleanly
        $this->postJson('/api/v1/telemetry/hazard', [
            'track_slug' => 'spa-up',
            'ahead_meters' => 200,
        ], $headers)->assertOk()->assertJsonCount(0, 'radio_callouts');

        $this->postJson('/api/v1/telemetry/voice-query', [
            'transcript' => 'Activa al ingeniero',
        ], $headers)->assertOk();
        $this->assertFalse($user->fresh()->radioSettings()['engineer_muted']);

        $this->postJson('/api/v1/telemetry/voice-query', [
            'transcript' => 'Dime las curvas por número',
        ], $headers)->assertOk();
        $this->assertSame('number', $user->fresh()->radioSettings()['corner_naming_mode']);
    }
}
