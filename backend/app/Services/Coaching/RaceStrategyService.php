<?php

namespace App\Services\Coaching;

use App\Models\DrivingSession;
use App\Models\Lap;
use App\Models\ReferenceLap;
use App\Models\Track;
use App\Models\User;
use App\Services\Voice\VoiceSynthesisManager;
use Illuminate\Support\Str;

class RaceStrategyService
{
    public function __construct(
        private readonly VoiceSynthesisManager $voiceManager,
        private readonly DriverEngineerProfileService $driverProfile,
    ) {}

    /**
     * Build specialized Grid / Formation-Lap briefing for Race mode or Out-Lap Traffic briefing for Qualy.
     *
     * @param  array<string, mixed>  $raceCtx
     * @return array{callouts: array<int, array{id: string, text: string, audio_url: string, audio_sha256: string}>, pit_commands: array<int, array{action: string, value: int}>}
     */
    public function buildSessionBriefing(
        User $user,
        Track $track,
        float $trackTempC,
        float $airTempC,
        bool $isWet,
        ?float $fuelLevelL,
        ?ReferenceLap $referenceLap,
        array $raceCtx
    ): array {
        $radio = $user->radioSettings();
        $callsign = $user->spokenCallsign();
        $sessionType = (string) ($raceCtx['session_type'] ?? 'practice');
        $tTrack = (int) round($trackTempC);
        $surface = $isWet ? 'mojada' : 'seca';

        if ($sessionType === 'qualify') {
            $parts = [
                "Clasificación en {$this->shortTrackName($track->name)}, {$callsign}.",
                "Pista {$surface} a {$tTrack} grados.",
            ];
            $gapAhead = (float) ($raceCtx['gap_ahead_s'] ?? 0.0);
            if ($gapAhead > 0.2 && $gapAhead < 4.5) {
                $g = number_format($gapAhead, 1, ',', '');
                $parts[] = "Tienes un coche a {$g} segundos delante; deja hueco antes de lanzar vuelta.";
            } else {
                $parts[] = 'Aire limpio delante, calienta bien frenos y gomas.';
            }

            $text = implode(' ', $parts);

            return [
                'callouts' => [$this->makeCallout('qualy_brief_'.substr(md5($text), 0, 8), $text, $radio)],
                'pit_commands' => [],
            ];
        }

        // Race Mode Grid / Formation Briefing (SOF, Expected Pos vs Qualy, Direct Rivals, Conditions & Fuel)
        $pos = (int) ($raceCtx['class_position'] ?? $raceCtx['overall_position'] ?? 0);
        $carsInClass = (int) ($raceCtx['cars_in_class'] ?? 0);
        $classSof = (int) ($raceCtx['class_sof'] ?? 0);
        $expectedPos = (int) ($raceCtx['expected_class_pos'] ?? 0);
        $isMulticlass = ! empty($raceCtx['is_multiclass']);
        $windKmh = (float) ($raceCtx['wind_speed_kmh'] ?? 0.0);

        $parts = [
            "Modo carrera activado, {$callsign}.",
        ];

        $gridLine = '';
        if ($pos > 0) {
            $gridLine = $carsInClass > 1 ? "Sales P{$pos} de {$carsInClass}" : "Sales P{$pos}";
            if ($classSof > 0) {
                $gridLine .= ' con SOF de '.number_format($classSof, 0, ',', '');
            }
            if ($expectedPos > 0 && $carsInClass >= 4) {
                if ($pos - $expectedPos >= 2) {
                    $gridLine .= "; por iRating eres {$expectedPos}º, hay ritmo para remontar";
                } elseif ($expectedPos - $pos >= 2) {
                    $gridLine .= "; por encima de tu ranking {$expectedPos}º, defiende limpio";
                }
            }
            $parts[] = $gridLine.'.';
        } elseif ($classSof > 0) {
            $parts[] = 'SOF de categoría '.number_format($classSof, 0, ',', '').'.';
        }

        // Brief analysis of direct grid neighbours (P-1 ahead and P+1 behind)
        $aheadRival = is_array($raceCtx['ahead_rival'] ?? null) ? $raceCtx['ahead_rival'] : [];
        $behindRival = is_array($raceCtx['behind_rival'] ?? null) ? $raceCtx['behind_rival'] : [];
        $rivalNotes = [];
        if ($pos > 1 && ! empty($aheadRival['driver_name'])) {
            $aLbl = $this->shortRivalLabel($aheadRival, $pos - 1);
            $aSr = ! empty($aheadRival['lic_string']) ? ' licencia '.$aheadRival['lic_string'] : '';
            $aIr = ! empty($aheadRival['irating']) ? ' y '.(int) $aheadRival['irating'] : '';
            $rivalNotes[] = "Delante {$aLbl}{$aIr}{$aSr}";
        }
        if (! empty($behindRival['driver_name'])) {
            $bLbl = $this->shortRivalLabel($behindRival, $pos + 1);
            $bIr = ! empty($behindRival['irating']) ? ' con '.(int) $behindRival['irating'] : '';
            $rivalNotes[] = "detrás {$bLbl}{$bIr}";
        }
        if ($rivalNotes !== []) {
            $parts[] = ucfirst(implode('; ', $rivalNotes)).'.';
        }

        $condLine = "Pista {$surface} a {$tTrack} grados";
        if ($windKmh >= 18.0) {
            $condLine .= ', viento de '.(int) round($windKmh).' por hora';
        }
        if ($isMulticlass) {
            $condLine .= ' en parrilla multiclase';
        }
        $parts[] = $condLine.'.';

        $carName = $referenceLap?->car_name ?? (string) ($raceCtx['car_name'] ?? '');
        $personalFuel = $carName !== ''
            ? $this->driverProfile->resolvePersonalFuelPerLap($user, $track, $carName)
            : null;

        $estLapMs = $referenceLap?->lap_time_ms ?? $this->estimateLapTimeMs($track);
        $estFuelPerLap = $personalFuel
            ?? (($referenceLap?->fuel_used_l !== null && $referenceLap->fuel_used_l > 0.2)
                ? (float) $referenceLap->fuel_used_l
                : max(1.6, round($track->length_km * 0.50, 2)));

        $estTotalLaps = $this->estimateRemainingLaps($raceCtx, $estLapMs);

        if ($fuelLevelL !== null && $fuelLevelL > 0.5 && $estTotalLaps !== null && $estTotalLaps > 0) {
            $liters = (int) round($fuelLevelL);
            $fuelLaps = $fuelLevelL / max(0.2, $estFuelPerLap);

            if ($estTotalLaps <= 18 && $fuelLaps < ($estTotalLaps * 0.78)) {
                $fLapsInt = max(1, (int) floor($fuelLaps));
                $parts[] = "¡Atención! Llevas solo {$liters} litros, da para unas {$fLapsInt} vueltas de {$estTotalLaps}. ¡Revisa que no lleves el setup de qualy!";
            } elseif ($fuelLaps >= ($estTotalLaps + 0.35)) {
                $parts[] = "Llevas {$liters} litros, gasolina de sobra hasta la bandera a cuadros.";
            } else {
                $pitLap = max(2, (int) floor($fuelLaps - 0.7));
                $parts[] = "Sales con {$liters} litros; ventana de parada hacia la vuelta {$pitLap}.";
            }
        } elseif ($fuelLevelL !== null && $fuelLevelL > 0.5) {
            $liters = (int) round($fuelLevelL);
            $parts[] = "Sales con {$liters} litros.";
        }

        if ($carName !== '') {
            $personalNote = $this->driverProfile->buildPersonalBriefingMemory(
                $user,
                $track,
                $carName,
                $trackTempC,
                is_array($raceCtx['setup'] ?? null) ? $raceCtx['setup'] : []
            );
            if ($personalNote !== null) {
                $parts[] = $personalNote;
            }
        }

        $incLimit = (int) ($raceCtx['incident_limit'] ?? 0);
        if ($incLimit > 0) {
            $parts[] = "Límite {$incLimit} incidentes. Frenos fríos en la uno, cabeza fría.";
        } else {
            $parts[] = 'Cuidado con gomas y frenos fríos en la salida.';
        }

        $text = implode(' ', $parts);

        return [
            'callouts' => [$this->makeCallout('race_grid_'.substr(md5($text), 0, 8), $text, $radio)],
            'pit_commands' => [],
        ];
    }

    /**
     * Evaluate live race strategy, weather crossover, pit-window proposals, rival pace, and incident limits.
     *
     * @param  array<string, mixed>  $raceCtx
     * @param  array<string, mixed>  $radioFlags
     * @return array{
     *   callouts: array<int, array{id: string, text: string, audio_url: string, audio_sha256: string}>,
     *   pit_commands: array<int, array{action: string, value: int}>,
     *   pending_pit: array<string, mixed>|null
     * }
     */
    public function evaluateRaceLap(
        User $user,
        DrivingSession $session,
        Track $track,
        Lap $lap,
        ?int $previousBestMs,
        ?float $avgFuelUsedL,
        array $raceCtx,
        array &$radioFlags,
        int $straightBrakeDragMs = 0
    ): array {
        $radio = $user->radioSettings();
        $callsign = $user->spokenCallsign();
        $pitMode = $radio['pit_automation_mode']; // 'confirm' | 'auto' | 'manual_voice'
        $coexistCrewChief = (bool) $radio['crewchief_coexistence'];

        $messages = [];
        $pitCommands = [];
        $pendingPit = null;

        // 0. Mechanical brake drag warning always takes priority
        if ($straightBrakeDragMs >= 450 && empty($radioFlags['brake_drag_warned'])) {
            $radioFlags['brake_drag_warned'] = true;
            $messages[] = "Ojo {$callsign}, estás rozando el freno en recta.";
        }

        // 1. Personal Best reinforcement (CrewChief acts as spotter only; PaceFriend owns lap/gap/strategy voice)
        if ($lap->is_clean && $previousBestMs !== null && $lap->lap_time_ms < $previousBestMs && empty($raceCtx['in_traffic'])) {
            if (! $coexistCrewChief || ($previousBestMs - $lap->lap_time_ms) >= 180) {
                $messages[] = "Vuelta rápida personal {$callsign}, {$this->spokenLapTime($lap->lap_time_ms)}.";
            }
        } elseif (! $coexistCrewChief && $radio['finish_callout_mode'] === 'full' && $lap->is_clean) {
            $messages[] = "Tiempo {$this->spokenLapTime($lap->lap_time_ms)}.";
        }

        // 1B. Hitos de Carrera (Mitad de manga, últimas 5 vueltas / 10 min, últimas 2 vueltas, última vuelta)
        $estLapMsForMilestones = $session->best_lap_time_ms ?? $lap->lap_time_ms ?: $this->estimateLapTimeMs($track);
        $lapsRemainMilestone = $this->estimateRemainingLaps($raceCtx, $estLapMsForMilestones);
        $timeRemainSec = (float) ($raceCtx['time_remain_sec'] ?? 0.0);
        if ($lapsRemainMilestone !== null && $lapsRemainMilestone > 0) {
            $totalEstLaps = $lap->lap_number + $lapsRemainMilestone;
            if ($lapsRemainMilestone === 1 && empty($radioFlags['_final_lap_announced'])) {
                $radioFlags['_final_lap_announced'] = true;
                $messages[] = "¡Última vuelta {$callsign}! Todo o nada hasta la bandera a cuadros.";
            } elseif ($lapsRemainMilestone === 2 && empty($radioFlags['_2_laps_announced'])) {
                $radioFlags['_2_laps_announced'] = true;
                $messages[] = "Quedan dos vueltas {$callsign}.";
            } elseif ($lapsRemainMilestone <= 5 && $lapsRemainMilestone >= 4 && $totalEstLaps >= 10 && empty($radioFlags['_5_laps_announced'])) {
                $radioFlags['_5_laps_announced'] = true;
                $messages[] = "Entramos en las últimas {$lapsRemainMilestone} vueltas de carrera.";
            } elseif ($totalEstLaps >= 8 && $lap->lap_number >= (int) floor($totalEstLaps / 2) && $lapsRemainMilestone >= 4 && empty($radioFlags['_halfway_announced'])) {
                $radioFlags['_halfway_announced'] = true;
                $messages[] = "Mitad de carrera superada {$callsign}, vas P".((int) ($raceCtx['class_position'] ?? 0) ?: 1).'.';
            }
        } elseif ($timeRemainSec >= 480 && $timeRemainSec <= 620 && empty($radioFlags['_10_min_announced'])) {
            $radioFlags['_10_min_announced'] = true;
            $messages[] = "Quedan diez minutos de carrera {$callsign}.";
        }

        $personalFuel = $this->driverProfile->resolvePersonalFuelPerLap($user, $track, $lap->car_name);
        $effFuelPerLap = ($avgFuelUsedL !== null && $avgFuelUsedL > 0.15)
            ? $avgFuelUsedL
            : (($lap->fuel_used_l !== null && $lap->fuel_used_l > 0.15)
                ? (float) $lap->fuel_used_l
                : ($personalFuel ?? max(1.6, $track->length_km * 0.50)));

        $estLapMs = $session->best_lap_time_ms ?? $lap->lap_time_ms ?: $this->estimateLapTimeMs($track);
        $lapsRemain = $this->estimateRemainingLaps($raceCtx, $estLapMs);
        $fuelLevelL = (float) ($raceCtx['fuel_level_l'] ?? $lap->fuel_level_l ?? 0.0);

        // 2. Climatología Real (sin falsos positivos de WeatherDeclaredWet) & Crossover Seco <-> Lluvia
        $playerComp = (int) ($raceCtx['player_compound'] ?? 0); // 0 = Dry, >= 1 = Wet
        $precip = (float) ($raceCtx['precipitation'] ?? 0.0);
        $wetLevel = (int) ($raceCtx['track_wetness_level'] ?? 0); // 0=Dry, 1=MostlyDry, 2=VeryLightlyWet, 3..6=Wet..ExtremelyWet
        $declaredWet = ! empty($raceCtx['weather_declared_wet']);
        $dryAvgMs = (int) ($raceCtx['dry_cars_avg_lap_ms'] ?? 0);
        $wetAvgMs = (int) ($raceCtx['wet_cars_avg_lap_ms'] ?? 0);
        $wetCount = (int) ($raceCtx['wet_cars_count'] ?? 0);
        $dryCount = (int) ($raceCtx['dry_cars_count'] ?? 0);

        $surfaceTrulyWet = $wetLevel >= 3 || ($precip >= 0.06 && $wetLevel >= 2) || $precip >= 0.15;
        if ($surfaceTrulyWet) {
            $radioFlags['had_wet_phase'] = true;
            $radioFlags['track_dried_announced'] = false;
        } elseif (! empty($radioFlags['had_wet_phase']) && $wetLevel <= 2 && $precip < 0.03 && empty($radioFlags['track_dried_announced'])) {
            $radioFlags['track_dried_announced'] = true;
            $radioFlags['wet_crossover_alerted'] = false;
            $radioFlags['rain_drizzle_warned'] = false;
            if ($playerComp === 0) {
                $messages[] = "El carril ya está completamente seco {$callsign}, ataca con referencias de seco.";
            }
        }

        $wetIsFaster = $wetCount >= 1 && $dryAvgMs > 0 && $wetAvgMs > 0 && $wetAvgMs < ($dryAvgMs - 900);
        $heavyWetTrack = $declaredWet && $wetLevel >= 4 && $precip >= 0.35;

        if ($playerComp === 0 && ($wetIsFaster || $heavyWetTrack) && empty($radioFlags['wet_crossover_alerted'])) {
            $radioFlags['wet_crossover_alerted'] = true;
            $radioFlags['dry_crossover_alerted'] = false;

            $refuelL = $this->computeRefuelLiters($lapsRemain, $effFuelPerLap, $fuelLevelL);
            $cmds = [
                ['action' => 'compound', 'value' => 1],
                ['action' => 'all_tires', 'value' => 0],
                $refuelL > 0 ? ['action' => 'fuel', 'value' => $refuelL] : ['action' => 'clear_fuel', 'value' => 0],
            ];

            $deltaText = $wetIsFaster
                ? 'los neumáticos de agua ya vienen '.number_format(($dryAvgMs - $wetAvgMs) / 1000.0, 1, ',', '').' segundos más rápido'
                : 'la pista ya está para neumáticos de agua';
            $fuelPhrase = $refuelL > 0 ? " y {$refuelL} litros" : ' sin gasolina extra';

            if ($pitMode === 'auto') {
                $pitCommands = $cmds;
                $messages[] = "¡Crossover de lluvia {$callsign}! {$deltaText}. Te he dejado marcadas gomas de agua{$fuelPhrase} en el box.";
            } elseif ($pitMode === 'confirm') {
                $pendingPit = [
                    'reason' => 'wet_crossover',
                    'summary' => "ruedas de lluvia{$fuelPhrase}",
                    'commands' => $cmds,
                ];
                $messages[] = "¡Crossover de lluvia {$callsign}! {$deltaText}. Recomiendo entrar por gomas de agua{$fuelPhrase}. ¿Confirmas?";
            } else {
                $messages[] = "¡Crossover de lluvia! {$deltaText}.";
            }
        } elseif ($playerComp >= 1 && $wetLevel <= 2 && $precip < 0.05 && $dryCount >= 1 && $wetAvgMs > 0 && $dryAvgMs > 0 && $dryAvgMs < ($wetAvgMs - 900) && empty($radioFlags['dry_crossover_alerted'])) {
            $radioFlags['dry_crossover_alerted'] = true;
            $radioFlags['wet_crossover_alerted'] = false;

            $refuelL = $this->computeRefuelLiters($lapsRemain, $effFuelPerLap, $fuelLevelL);
            $cmds = [
                ['action' => 'compound', 'value' => 0],
                ['action' => 'all_tires', 'value' => 0],
                $refuelL > 0 ? ['action' => 'fuel', 'value' => $refuelL] : ['action' => 'clear_fuel', 'value' => 0],
            ];
            $gainSec = number_format(($wetAvgMs - $dryAvgMs) / 1000.0, 1, ',', '');
            $fuelPhrase = $refuelL > 0 ? " y {$refuelL} litros" : '';

            if ($pitMode === 'auto') {
                $pitCommands = $cmds;
                $messages[] = "¡Pista para seco {$callsign}! Los slicks ya ruedan {$gainSec} segundos más rápido. Slicks{$fuelPhrase} preparados en el box.";
            } elseif ($pitMode === 'confirm') {
                $pendingPit = [
                    'reason' => 'dry_crossover',
                    'summary' => "ruedas de seco{$fuelPhrase}",
                    'commands' => $cmds,
                ];
                $messages[] = "¡Crossover a seco! Los slicks vienen {$gainSec} segundos más rápido. ¿Preparo slicks{$fuelPhrase}?";
            } else {
                $messages[] = "¡Crossover a seco! Los slicks ya son {$gainSec} segundos más rápidos.";
            }
        } elseif ($playerComp === 0 && $precip >= 0.08 && empty($radioFlags['rain_drizzle_warned']) && empty($radioFlags['wet_crossover_alerted'])) {
            $radioFlags['rain_drizzle_warned'] = true;
            $messages[] = 'Empieza a caer agua, pero los slicks siguen siendo el neumático rápido. Mantente fuera.';
        }

        // 3. Estrategia de Gasolina, Lift & Coast y Ventana de Parada
        if ($fuelLevelL > 0.2 && $effFuelPerLap > 0.2 && $lapsRemain !== null && $lapsRemain > 0 && $pendingPit === null && $pitCommands === []) {
            $fuelLapsLeft = $fuelLevelL / $effFuelPerLap;
            $shortfallL = ($lapsRemain * $effFuelPerLap) - $fuelLevelL;

            // Lift & Coast opportunity: within ~1 lap of making it without stopping!
            if ($lapsRemain >= 4 && $shortfallL > 0.20 && $shortfallL <= ($effFuelPerLap * 0.95) && empty($radioFlags['lift_coast_proposed'])) {
                $radioFlags['lift_coast_proposed'] = true;
                $savePerLap = number_format($shortfallL / $lapsRemain, 2, ',', '');
                $messages[] = "Oportunidad táctica: te falta poco más de un litro; si ahorras {$savePerLap} por vuelta haciendo lift and coast llegas sin parar.";
            } elseif ($fuelLapsLeft <= 2.3 && $lapsRemain > ($fuelLapsLeft + 0.7) && empty($radioFlags['pit_window_proposed'])) {
                $radioFlags['pit_window_proposed'] = true;
                $refuelL = $this->computeRefuelLiters($lapsRemain, $effFuelPerLap, $fuelLevelL);
                $stintLaps = (int) ($raceCtx['stint_laps'] ?? $session->laps_count);
                $skipTyres = $playerComp === 0 && ! $lap->is_wet && $stintLaps < 18;

                $cmds = [
                    $skipTyres ? ['action' => 'clear_tires', 'value' => 0] : ['action' => 'all_tires', 'value' => 0],
                    ['action' => 'fuel', 'value' => max(1, $refuelL)],
                ];
                $tyreDesc = $skipTyres ? 'sin cambiar ruedas' : 'cambiando las cuatro gomas';

                if ($pitMode === 'auto') {
                    $pitCommands = $cmds;
                    $messages[] = "Ventana de box abierta: te he preparado {$refuelL} litros {$tyreDesc}.";
                } elseif ($pitMode === 'confirm') {
                    $pendingPit = [
                        'reason' => 'fuel_window',
                        'summary' => "{$refuelL} litros {$tyreDesc}",
                        'commands' => $cmds,
                    ];
                    $messages[] = "Ventana de parada abierta: recomiendo meter {$refuelL} litros {$tyreDesc}. ¿Lo dejo listo?";
                } else {
                    $messages[] = "Reserva de gasolina: necesitas {$refuelL} litros para llegar al final.";
                }
            } elseif ($fuelLapsLeft <= 1.2 && $lapsRemain > 1) {
                $messages[] = "¡Box en esta vuelta {$callsign}, te queda gasolina para una vuelta!";
            }
        }

        // 4. Inteligencia Avanzada de Rivales Directos, Sectores, Paradas, Sanciones y Proyección a Meta
        $gapAhead = (float) ($raceCtx['gap_ahead_s'] ?? 0.0);
        $prevGapAhead = isset($radioFlags['_prev_gap_ahead_s']) ? (float) $radioFlags['_prev_gap_ahead_s'] : 99.0;
        $aheadOnPit = ! empty($raceCtx['ahead_on_pit']);
        $pos = (int) ($raceCtx['class_position'] ?? 0);
        $aheadRival = is_array($raceCtx['ahead_rival'] ?? null) ? $raceCtx['ahead_rival'] : [];
        $behindRival = is_array($raceCtx['behind_rival'] ?? null) ? $raceCtx['behind_rival'] : [];
        $aheadCarIdx = (int) ($aheadRival['car_idx'] ?? -1);
        $aheadName = $this->shortRivalLabel($aheadRival, $pos > 1 ? ($pos - 1) : 0);

        // 4A. Rival Penalty Espionage (Black flag / Drive-Through / Meatball)
        if ($pos > 1 && $gapAhead > 0.1 && $gapAhead <= 4.5 && ! empty($aheadRival['has_penalty']) && $aheadCarIdx >= 0 && empty($radioFlags["pen_car_{$aheadCarIdx}"])) {
            $radioFlags["pen_car_{$aheadCarIdx}"] = true;
            $messages[] = "Aviso importante: {$aheadName} delante lleva sanción o bandera de reparación pendiente; no arriesgues el coche con él.";
        }

        // 4A-bis. Live Rival Off-Track Mistake Alert while chasing inside 4.5s
        if ($pos > 1 && $aheadCarIdx >= 0) {
            $currAheadOffs = (int) ($aheadRival['off_tracks'] ?? 0);
            $prevAheadOffs = (int) ($radioFlags["_ahead_offs_{$aheadCarIdx}"] ?? $currAheadOffs);
            if ($currAheadOffs > $prevAheadOffs && $gapAhead > 0.1 && $gapAhead <= 4.5 && ! $aheadOnPit) {
                $messages[] = "¡Ojo! {$aheadName} delante acaba de salirse de pista, está bajo presión.";
            }
            $radioFlags["_ahead_offs_{$aheadCarIdx}"] = $currAheadOffs;
        }

        // 4B. Rival Pit-Stop Tyre Espionage (Did rival skip tyres?)
        $aheadPitStopS = (float) ($aheadRival['last_pit_stop_s'] ?? 0.0);
        $aheadStintLaps = (int) ($aheadRival['stint_laps'] ?? 99);
        if ($pos > 1 && ! $aheadOnPit && $gapAhead > 0.2 && $gapAhead <= 6.0 && $aheadPitStopS >= 1.5 && $aheadStintLaps <= 1 && $aheadCarIdx >= 0 && empty($radioFlags["pit_spy_{$aheadCarIdx}_{$lap->lap_number}"])) {
            $spyKey = "pit_spy_car_{$aheadCarIdx}_".((int) round($aheadPitStopS));
            if (empty($radioFlags[$spyKey])) {
                $radioFlags[$spyKey] = true;
                if (empty($aheadRival['changed_tyres'])) {
                    $messages[] = "Dato de muro: {$aheadName} delante paró solo por gasolina sin cambiar ruedas; tienes ventaja de goma.";
                } else {
                    $messages[] = "{$aheadName} delante acaba de salir con las cuatro gomas nuevas.";
                }
            }
        }

        // 4C. Close-In Tactical Safety & Mistake Dossier (once per rival when closing inside 2.1s!)
        if ($pos > 1 && ! $aheadOnPit && $gapAhead > 0.15 && $gapAhead <= 2.1 && $aheadCarIdx >= 0 && empty($radioFlags["dossier_car_{$aheadCarIdx}"])) {
            $radioFlags["dossier_car_{$aheadCarIdx}"] = true;
            $dossier = $this->buildRivalTacticalDossier($aheadRival, $aheadName);
            if ($dossier !== null) {
                $messages[] = $dossier;
            }
        }

        // 4D. Undercut / Sector Weakness / Catch-Before-Finish Projection
        if ($aheadOnPit && $prevGapAhead <= 4.2 && empty($radioFlags['undercut_lap_'.$lap->lap_number])) {
            $radioFlags['undercut_lap_'.$lap->lap_number] = true;
            $messages[] = "¡{$aheadName} entra a boxes! Tira a fondo esta vuelta para hacerle el overcut.";
        } elseif ($pos > 1 && $gapAhead >= 0.7 && $gapAhead <= 8.5 && ! $aheadOnPit) {
            $aheadLastMs = (int) ($raceCtx['ahead_last_lap_ms'] ?? 0);
            $lastRivalCallLap = (int) ($radioFlags['_last_rival_call_lap'] ?? -5);

            // Check sector-by-sector advantage when within striking range (<= 3.2s)
            $weakSectorMsg = $gapAhead <= 3.2 ? $this->findRivalWeakestSectorMessage($lap, $aheadRival, $aheadName) : null;

            if ($weakSectorMsg !== null && ($lap->lap_number - $lastRivalCallLap) >= 3) {
                $radioFlags['_last_rival_call_lap'] = $lap->lap_number;
                $messages[] = $weakSectorMsg;
            } elseif ($gapAhead >= 1.5 && $aheadLastMs > 0 && $lap->is_clean && ($aheadLastMs - $lap->lap_time_ms) >= 250 && ($lap->lap_number - $lastRivalCallLap) >= 3) {
                $gainMs = $aheadLastMs - $lap->lap_time_ms;
                $gainTenths = max(2, (int) round($gainMs / 100.0));
                $catchLapsExact = ($gapAhead * 1000.0) / $gainMs;
                $catchLapsInt = max(1, (int) ceil($catchLapsExact));
                $g = number_format($gapAhead, 1, ',', '');

                if ($lapsRemain !== null && $lapsRemain > 0) {
                    if ($catchLapsExact <= ($lapsRemain - 0.5)) {
                        $radioFlags['_last_rival_call_lap'] = $lap->lap_number;
                        $marginLaps = max(1, $lapsRemain - $catchLapsInt);
                        $messages[] = "{$aheadName} a {$g} delante, le recortas {$gainTenths} décimas por vuelta; sí llegas, lo tendrás a tiro con {$marginLaps} vueltas de margen.";
                    } elseif ($lapsRemain <= 6 && $catchLapsExact > ($lapsRemain + 1.2) && empty($radioFlags['ahead_unreachable_warned'])) {
                        $radioFlags['ahead_unreachable_warned'] = true;
                        $radioFlags['_last_rival_call_lap'] = $lap->lap_number;
                        $messages[] = "Recortas {$gainTenths} décimas a {$aheadName}, pero quedan {$lapsRemain} vueltas y no llegamos salvo error suyo; asegura el coche.";
                    }
                } elseif ($catchLapsInt <= 8) {
                    $radioFlags['_last_rival_call_lap'] = $lap->lap_number;
                    $messages[] = "{$aheadName} a {$g} delante, le recortas {$gainTenths} décimas por vuelta; lo alcanzas en {$catchLapsInt} vueltas.";
                }
            }
        }
        $radioFlags['_prev_gap_ahead_s'] = $gapAhead > 0 ? round($gapAhead, 2) : 99.0;

        // 4E. Behind Threat: Will they catch us before the checkered flag or are we safe?
        $gapBehind = (float) ($raceCtx['gap_behind_s'] ?? 0.0);
        if ($pos > 0 && $gapBehind >= 1.0 && $gapBehind <= 8.5) {
            $behindLastMs = (int) ($raceCtx['behind_last_lap_ms'] ?? 0);
            $lastBehindCallLap = (int) ($radioFlags['_last_behind_call_lap'] ?? -5);
            $behindName = $this->shortRivalLabel($behindRival, $pos + 1);

            if ($behindLastMs > 0 && ($lap->lap_time_ms - $behindLastMs) >= 300 && ($lap->lap_number - $lastBehindCallLap) >= 3) {
                $lossMs = $lap->lap_time_ms - $behindLastMs;
                $lossTenths = max(3, (int) round($lossMs / 100.0));
                $caughtLapsExact = ($gapBehind * 1000.0) / $lossMs;
                $caughtLapsInt = max(1, (int) ceil($caughtLapsExact));
                $g = number_format($gapBehind, 1, ',', '');

                if ($lapsRemain !== null && $lapsRemain > 0) {
                    if ($caughtLapsExact <= ($lapsRemain - 0.3)) {
                        $radioFlags['_last_behind_call_lap'] = $lap->lap_number;
                        $messages[] = "Atento al espejo: {$behindName} a {$g} viene {$lossTenths} décimas más rápido y te alcanzará en {$caughtLapsInt} vueltas, antes de meta.";
                    } elseif ($lapsRemain <= 5 && $gapBehind >= 2.2 && $caughtLapsExact > ($lapsRemain + 1.4) && empty($radioFlags['behind_safe_cushion_noted'])) {
                        $radioFlags['behind_safe_cushion_noted'] = true;
                        $radioFlags['_last_behind_call_lap'] = $lap->lap_number;
                        $messages[] = "{$behindName} detrás recorta {$lossTenths} décimas, pero con {$lapsRemain} vueltas tienes colchón de sobra; cero riesgos.";
                    }
                } elseif ($gapBehind <= 3.8 && $lossMs >= 450) {
                    $radioFlags['_last_behind_call_lap'] = $lap->lap_number;
                    $messages[] = "Atento al espejo: {$behindName} detrás a {$g}, viene {$lossTenths} décimas más rápido.";
                }
            }
        }

        $fasterClassSec = (float) ($raceCtx['faster_class_closing_s'] ?? 0.0);
        if (! empty($raceCtx['is_multiclass']) && $fasterClassSec >= 0.4 && $fasterClassSec <= 4.0) {
            $s = (int) round($fasterClassSec);
            $messages[] = "Tráfico de categoría superior llegando a {$s} segundos detrás.";
        }

        // 5. Ajuste en Vivo de Volante (CarSetup: Brake Bias / TC) & Predicción de Degradación de Goma
        $setupSnap = is_array($raceCtx['setup'] ?? null) ? $raceCtx['setup'] : [];
        if ($setupSnap !== []) {
            $setupSuggestion = $this->driverProfile->evaluateLiveSetupAdjustment(
                $user,
                $lap,
                $setupSnap,
                $radioFlags,
                (int) ($raceCtx['stint_laps'] ?? $session->laps_count)
            );
            if ($setupSuggestion !== null) {
                $messages[] = $setupSuggestion;
            }
        }

        if (empty($radioFlags['_tyre_deg_warned']) && $lap->is_clean && ! $lap->is_wet) {
            $deg = $this->driverProfile->computeStintTyreDegradation($session);
            if ($deg !== null && $deg['stint_clean_laps'] >= 6 && ($deg['total_drop_ms'] >= 900 || $deg['drop_per_lap_ms'] >= 180)) {
                $radioFlags['_tyre_deg_warned'] = true;
                $tenths = max(1, (int) round($deg['drop_per_lap_ms'] / 100.0));
                $messages[] = "Atento al desgaste {$callsign}: estás cayendo {$tenths} décimas por vuelta respecto al inicio del stint; suaviza volante y tracción.";
            }
        }

        // 5. Supervivencia: Límite de Incidentes (x)
        $incCount = (int) ($raceCtx['incident_count'] ?? 0);
        $incLimit = (int) ($raceCtx['incident_limit'] ?? 0);
        if ($incLimit > 0 && $incCount > 0) {
            $margin = $incLimit - $incCount;
            $warnKey = "inc_warn_{$incCount}";
            if ($margin >= 1 && $margin <= 3 && empty($radioFlags[$warnKey])) {
                $radioFlags[$warnKey] = true;
                $messages[] = "Cuidado {$callsign}, llevas {$incCount} incidentes de {$incLimit}; solo {$margin} de margen, protege límites.";
            }
        }

        // 4F. Pulso Táctico de Carrera (cada 2 vueltas si no hubo otro aviso de carrera, para que el ingeniero siempre informe de la manga)
        $lastPulseLap = (int) ($radioFlags['_last_race_pulse_lap'] ?? 0);
        if ($messages === [] && $pos > 0 && ($lap->lap_number - $lastPulseLap) >= 2) {
            $radioFlags['_last_race_pulse_lap'] = $lap->lap_number;
            $pulseParts = ["P{$pos}"];
            if ($pos > 1 && $gapAhead > 0.1 && $gapAhead <= 25.0) {
                $ga = number_format($gapAhead, 1, ',', '');
                $aheadLastMs = (int) ($raceCtx['ahead_last_lap_ms'] ?? 0);
                if ($aheadLastMs > 0 && $lap->lap_time_ms > 0) {
                    $delta = ($aheadLastMs - $lap->lap_time_ms) / 1000.0;
                    if ($delta >= 0.15) {
                        $pulseParts[] = "delante a {$ga}, le recortas";
                    } elseif ($delta <= -0.15) {
                        $pulseParts[] = "delante a {$ga}, se escapa un poco";
                    } else {
                        $pulseParts[] = "delante a {$ga} en mismo ritmo";
                    }
                } else {
                    $pulseParts[] = "delante a {$ga}";
                }
            }
            $gapBehindPulse = (float) ($raceCtx['gap_behind_s'] ?? 0.0);
            if ($gapBehindPulse > 0.1 && $gapBehindPulse <= 20.0) {
                $gb = number_format($gapBehindPulse, 1, ',', '');
                $pulseParts[] = "detrás a {$gb}";
            }
            if (count($pulseParts) > 1) {
                $messages[] = implode(', ', $pulseParts).'.';
            }
        }

        if ($messages === []) {
            return [
                'callouts' => [],
                'pit_commands' => $pitCommands,
                'pending_pit' => $pendingPit,
            ];
        }

        $fullText = implode(' ', $messages);

        return [
            'callouts' => [$this->makeCallout("race_lap_{$lap->id}_".substr(md5($fullText), 0, 6), $fullText, $radio)],
            'pit_commands' => $pitCommands,
            'pending_pit' => $pendingPit,
        ];
    }

    /**
     * Build an urgent ahead-hazard warning when a car spins or goes off-track right ahead.
     *
     * @return array<int, array{id: string, text: string, audio_url: string, audio_sha256: string}>
     */
    public function buildAheadHazardCallout(User $user, int $aheadMeters): array
    {
        $radio = $user->radioSettings();
        $roundedMeters = max(100, (int) round($aheadMeters / 50.0) * 50);
        $text = "¡Atención delante! Coche fuera de pista a {$roundedMeters} metros.";

        return [$this->makeCallout('hazard_'.substr(md5($text.microtime()), 0, 8), $text, $radio)];
    }

    /**
     * @param  array<string, mixed>  $raceCtx
     */
    public function estimateRemainingLaps(array $raceCtx, int $estLapMs): ?int
    {
        $lapsRemain = (int) ($raceCtx['laps_remain'] ?? 0);
        if ($lapsRemain > 0 && $lapsRemain < 2000) {
            return $lapsRemain;
        }

        $timeRemainSec = (float) ($raceCtx['time_remain_sec'] ?? 0.0);
        if ($timeRemainSec > 5.0 && $timeRemainSec < 90000.0 && $estLapMs > 15000) {
            $lapSec = $estLapMs / 1000.0;
            // Include +1 safety lap in case race leader crosses start/finish right before 0:00
            return (int) ceil($timeRemainSec / $lapSec) + 1;
        }

        return null;
    }

    public function computeRefuelLiters(?int $lapsRemain, float $fuelPerLap, float $currentFuelL): int
    {
        if ($lapsRemain === null || $lapsRemain <= 0 || $fuelPerLap <= 0.1) {
            return 0;
        }
        $needed = ($lapsRemain * $fuelPerLap) - $currentFuelL + max(0.8, $fuelPerLap * 0.45);

        return $needed > 0.5 ? (int) ceil($needed) : 0;
    }

    private function estimateLapTimeMs(Track $track): int
    {
        $km = max(1.5, $track->length_km);

        return (int) round(($km * 1000.0 / 48.0) * 1000.0);
    }

    /**
     * @param  array<string, mixed>  $rival
     */
    private function shortRivalLabel(array $rival, int $fallbackPos): string
    {
        $raw = trim((string) ($rival['driver_name'] ?? ''));
        // Strip trailing iRacing numeric disambiguator e.g. "Carlos Martin2" -> "Martin"
        $raw = preg_replace('/\d+$/', '', $raw) ?? $raw;
        $parts = array_values(array_filter(explode(' ', trim($raw))));
        if ($parts !== []) {
            $surname = end($parts);
            if (mb_strlen($surname) >= 2) {
                return $fallbackPos > 0 ? "P{$fallbackPos} {$surname}" : $surname;
            }
        }

        return $fallbackPos > 0 ? "P{$fallbackPos}" : 'el rival';
    }

    /**
     * Build a one-shot safety, car-brand & mistake dossier when closing within 2.1s of a rival.
     *
     * @param  array<string, mixed>  $rival
     */
    private function buildRivalTacticalDossier(array $rival, string $rivalLabel): ?string
    {
        $ir = (int) ($rival['irating'] ?? 0);
        $lic = trim((string) ($rival['lic_string'] ?? ''));
        $offTracks = (int) ($rival['off_tracks'] ?? 0);
        $brand = $this->shortCarBrand((string) ($rival['car_name'] ?? ''));
        $carPhrase = $brand !== '' ? " con el {$brand}" : '';

        if ($ir <= 0 && $lic === '' && $offTracks === 0) {
            return null;
        }

        $srVal = 3.0;
        if (preg_match('/([0-9]+\.[0-9]+)/', $lic, $m)) {
            $srVal = (float) $m[1];
        }
        $isLowSR = $srVal < 2.0 || str_starts_with(strtoupper($lic), 'D') || (str_starts_with(strtoupper($lic), 'C') && $srVal < 2.2);

        if ($offTracks >= 2 || $isLowSR) {
            $details = [];
            if ($lic !== '') {
                $details[] = "licencia {$lic}";
            }
            if ($offTracks >= 1) {
                $times = $offTracks === 1 ? 'una vez' : "{$offTracks} veces";
                $details[] = "ya se ha salido {$times} hoy";
            }
            $info = implode(' y ', $details);

            return "Ya estás sobre {$rivalLabel}{$carPhrase}. Ojo: {$info}; presiónalo enseñándole el morro sin tirarte desde lejos, fallará él.";
        }

        if ($ir >= 2800 && $srVal >= 3.0 && $offTracks === 0) {
            $irK = number_format($ir / 1000.0, 1, ',', '');

            return "Entras en rango de ataque con {$rivalLabel}{$carPhrase}, piloto sólido de {$irK}k y cero salidas hoy; puedes pelear en paralelo con confianza.";
        }

        if ($offTracks === 1) {
            return "En rango con {$rivalLabel}{$carPhrase}, lleva una salida de pista hoy; oblígale a defender por el interior.";
        }

        return null;
    }

    /**
     * Compare our clean sector splits against the rival ahead's live sector times (`S1..S6`)
     * to tell the driver the exact sector where they hold the biggest pace advantage!
     *
     * @param  array<string, mixed>  $aheadRival
     */
    private function findRivalWeakestSectorMessage(Lap $lap, array $aheadRival, string $aheadLabel): ?string
    {
        $rivalSectors = is_array($aheadRival['sector_ms'] ?? null) ? $aheadRival['sector_ms'] : [];
        if ($rivalSectors === [] || empty($lap->sector_metrics)) {
            return null;
        }

        $bestGainMs = 0;
        $bestSecNum = 0;

        foreach ($lap->sector_metrics as $sm) {
            if (empty($sm['is_clean'])) {
                continue;
            }
            $sNum = (int) ($sm['sector'] ?? 0);
            $myMs = (int) ($sm['time_ms'] ?? 0);
            $rivMs = (int) ($rivalSectors[$sNum - 1] ?? 0);

            if ($sNum >= 1 && $myMs > 1000 && $rivMs > 1000) {
                $gain = $rivMs - $myMs;
                if ($gain > $bestGainMs) {
                    $bestGainMs = $gain;
                    $bestSecNum = $sNum;
                }
            }
        }

        if ($bestSecNum >= 1 && $bestGainMs >= 220) {
            $tenths = max(2, (int) round($bestGainMs / 100.0));

            return "Referencia frente a {$aheadLabel}: le metes {$tenths} décimas en el sector {$bestSecNum}, prepara ahí el ataque.";
        }

        return null;
    }

    private function shortCarBrand(string $carName): string
    {
        foreach (['Ferrari', 'Porsche', 'BMW', 'Mercedes', 'McLaren', 'Lamborghini', 'Audi', 'Corvette', 'Mustang', 'Aston Martin', 'Acura', 'Cadillac'] as $brand) {
            if (stripos($carName, $brand) !== false) {
                return $brand;
            }
        }

        return '';
    }

    private function shortTrackName(string $name): string
    {
        $clean = trim(Str::before($name, '—'));
        $clean = preg_replace('/^(Circuit de |Autodromo Nazionale |Autodromo Internazionale |WeatherTech Raceway )/i', '', $clean) ?? $clean;

        return trim($clean);
    }

    private function spokenLapTime(int $ms): string
    {
        $totalTenths = (int) round($ms / 100.0);
        $min = intdiv($totalTenths, 600);
        $remTenths = $totalTenths % 600;
        $sec = intdiv($remTenths, 10);
        $tenths = $remTenths % 10;
        $secStr = $sec < 10 ? "cero {$sec}" : (string) $sec;

        return $min > 0 ? "{$min} {$secStr} punto {$tenths}" : "{$sec} punto {$tenths}";
    }

    /**
     * @param  array<string, mixed>  $radio
     * @return array{id: string, text: string, audio_url: string, audio_sha256: string}
     */
    private function makeCallout(string $id, string $text, array $radio): array
    {
        $clip = $this->voiceManager->ensureAudioClip($text, $radio);

        return [
            'id' => $id,
            'text' => $text,
            'audio_url' => $clip['url'],
            'audio_sha256' => $clip['sha256'],
        ];
    }
}
