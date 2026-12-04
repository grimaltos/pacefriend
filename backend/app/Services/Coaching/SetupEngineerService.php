<?php

namespace App\Services\Coaching;

use App\Models\DrivingSession;
use App\Models\Lap;

class SetupEngineerService
{
    /**
     * Analyze the driver's equipped CarSetup + 12-band I/M/O tyre pyrometer readings + clean lap telemetry
     * to produce prioritized garage setup clicks (Practice mode only).
     *
     * @param  array<int, float|int>|null  $tyreImoC  [LF_L, LF_M, LF_R, RF_L, RF_M, RF_R, LR_L, LR_M, LR_R, RR_L, RR_M, RR_R]
     * @param  array<string, mixed>|null  $liveSetup
     * @return array{
     *   setup: array<string, mixed>,
     *   has_abs: bool,
     *   has_tc: bool,
     *   tyre_imo_summary: array<string, array{inner: float, middle: float, outer: float}>,
     *   recommendations: array<int, array{priority: int, category: string, parameter: string, current: string, suggested: string, reason_es: string, spoken_short: string}>
     * }
     */
    public function analyzeSessionSetup(
        DrivingSession $session,
        ?array $tyreImoC = null,
        ?array $liveSetup = null,
        string $driverSymptom = ''
    ): array {
        $setup = is_array($liveSetup) && $liveSetup !== []
            ? $liveSetup
            : (is_array($session->setup_snapshot) ? $session->setup_snapshot : []);

        $plan = is_array($session->active_coaching_plan) ? $session->active_coaching_plan : [];
        $imo = is_array($tyreImoC) && count($tyreImoC) >= 12
            ? $tyreImoC
            : (is_array($plan['_last_tyre_imo'] ?? null) ? $plan['_last_tyre_imo'] : []);

        $hasAbs = (float) ($setup['abs_level'] ?? 0.0) > 0.0;
        $hasTc = (float) ($setup['tc_level'] ?? 0.0) > 0.0;

        $tyreSummary = $this->parseTyreImo($imo);
        $metrics = $this->aggregateSessionCornerTelemetry($session);

        $recs = [];
        $prio = 1;

        // 1. Camber & Cold Pressure from 12-band I/M/O pyrometers
        if ($tyreSummary !== []) {
            foreach (['lf' => 'delantera izquierda', 'rf' => 'delantera derecha'] as $wheel => $label) {
                if (! isset($tyreSummary[$wheel])) {
                    continue;
                }
                $t = $tyreSummary[$wheel];
                // iRacing LF: L=outer, R=inner; RF: L=inner, R=outer — compare edge delta safely by checking both
                $inner = $wheel === 'lf' ? $t['outer'] : $t['inner'];
                $outer = $wheel === 'lf' ? $t['inner'] : $t['outer'];
                $camberKey = "{$wheel}_camber_deg";
                $currCamber = isset($setup[$camberKey]) ? (float) $setup[$camberKey] : null;

                if ($outer > 25.0 && $inner > 25.0 && ($inner - $outer) < 3.0) {
                    $currStr = $currCamber !== null ? number_format($currCamber, 1, ',', '').'°' : 'actual';
                    $sugStr = $currCamber !== null ? number_format($currCamber - 0.3, 1, ',', '').'°' : '-0,3° más negativa';
                    $recs[] = [
                        'priority' => $prio++,
                        'category' => 'Neumáticos / Caída',
                        'parameter' => "Caída {$label}",
                        'current' => $currStr,
                        'suggested' => $sugStr,
                        'reason_es' => "El borde exterior trabaja casi tan caliente como el interior ({$outer} °C vs {$inner} °C); falta caída negativa en apoyo.",
                        'spoken_short' => "da 0,3 grados más de caída negativa en la {$label}",
                    ];
                    break; // 1 front camber recommendation is enough
                }
            }

            // Center overheating check -> lower cold pressure (exact kPa from CarSetup)
            foreach (['lf' => 'delanteras', 'lr' => 'traseras'] as $wheel => $axleLabel) {
                if (! isset($tyreSummary[$wheel])) {
                    continue;
                }
                $t = $tyreSummary[$wheel];
                $edgeAvg = ($t['inner'] + $t['outer']) / 2.0;
                if ($edgeAvg > 25.0 && ($t['middle'] - $edgeAvg) >= 2.8) {
                    $presKey = "{$wheel}_pres_kpa";
                    $currPres = isset($setup[$presKey]) ? (float) $setup[$presKey] : 0.0;
                    if ($currPres > 80.0) {
                        $currPInt = (int) round($currPres);
                        $sugPInt = max(100, $currPInt - 3);
                        $currStr = "{$currPInt} kPa";
                        $sugStr = "{$sugPInt} kPa";
                        $spoken = "baja la presión en frío {$axleLabel} de {$currPInt} a {$sugPInt} kilopascales";
                    } else {
                        $currStr = 'Actual';
                        $sugStr = '-3 kPa';
                        $spoken = "baja 3 kilopascales la presión en frío {$axleLabel}";
                    }
                    $recs[] = [
                        'priority' => $prio++,
                        'category' => 'Presiones',
                        'parameter' => "Cold Pressure {$axleLabel}",
                        'current' => $currStr,
                        'suggested' => $sugStr,
                        'reason_es' => "La banda central ({$t['middle']} °C) supera a los bordes ({$edgeAvg} °C), señal de sobrepresión.",
                        'spoken_short' => $spoken,
                    ];
                    break;
                }
            }
        }

        // 2. Braking & Entry Stability (Brake Bias / ABS)
        $bb = (float) ($setup['brake_bias_pct'] ?? 0.0);
        if ($bb >= 54.0 && $metrics['heavy_abs_ratio'] >= 0.40) {
            $bbCurr = number_format($bb, 1, ',', '').' %';
            $bbSug = number_format($bb - 0.8, 1, ',', '').' %';
            $recs[] = [
                'priority' => $prio++,
                'category' => 'Frenada',
                'parameter' => 'Reparto de frenada (Brake Bias)',
                'current' => $bbCurr,
                'suggested' => $bbSug,
                'reason_es' => 'Saturas el eje delantero en frenada; retrasar el reparto acortará la distancia de frenado y ayudará a rotar.',
                'spoken_short' => "baja el reparto de frenada de {$bbCurr} a {$bbSug}",
            ];
        }

        // 3. Mid-corner Understeer vs Exit Oversteer (ARB / Diff / TC)
        $lowSym = strtolower($driverSymptom);
        $wantsMoreTurnIn = str_contains($lowSym, 'morro') || str_contains($lowSym, 'subvir') || str_contains($lowSym, 'gira');
        $wantsMoreTraction = str_contains($lowSym, 'atras') || str_contains($lowSym, 'atrás') || str_contains($lowSym, 'tracc') || str_contains($lowSym, 'sobrevir');

        if ($wantsMoreTurnIn || (! $wantsMoreTraction && $metrics['avg_understeer_deg'] >= 16.0)) {
            $frontArb = trim((string) ($setup['front_arb'] ?? ''));
            $arbShift = $this->shiftNumericSetting($frontArb, -1.0, 0);
            $currArbStr = $frontArb !== '' ? $frontArb : 'Actual';
            $sugArbStr = $arbShift !== null ? $arbShift['suggested'] : '1 clic más blanda';
            $spokenArb = $arbShift !== null
                ? "pon la estabilizadora delantera de {$arbShift['curr_spoken']} a {$arbShift['sug_spoken']}"
                : 'ablanda un clic la estabilizadora delantera';
            $recs[] = [
                'priority' => $prio++,
                'category' => 'Balance / Suspensión',
                'parameter' => 'Front ARB (Estabilizadora del.)',
                'current' => $currArbStr,
                'suggested' => $sugArbStr,
                'reason_es' => 'Subviraje sostenido en mitad de curva; ablandar la barra delantera da más mordiente al tren delantero.',
                'spoken_short' => $spokenArb,
            ];
        }

        if ($wantsMoreTraction || $metrics['late_traction_ratio'] >= 0.35) {
            $rearArb = trim((string) ($setup['rear_arb'] ?? ''));
            $arbShift = $this->shiftNumericSetting($rearArb, -1.0, 0);
            $currArbStr = $rearArb !== '' ? $rearArb : 'Actual';
            $sugArbStr = $arbShift !== null ? $arbShift['suggested'] : '1 clic más blanda';
            $spokenArb = $arbShift !== null
                ? "pon la estabilizadora trasera de {$arbShift['curr_spoken']} a {$arbShift['sug_spoken']}"
                : 'suaviza un clic la estabilizadora trasera para ganar tracción';
            $recs[] = [
                'priority' => $prio++,
                'category' => 'Tracción / Salida',
                'parameter' => 'Rear ARB (Estabilizadora tras.)',
                'current' => $currArbStr,
                'suggested' => $sugArbStr,
                'reason_es' => 'Pérdida de tracción o retraso al dar gas saliendo de vértice; suavizar la trasera estabiliza el eje posterior.',
                'spoken_short' => $spokenArb,
            ];
            if ($hasTc) {
                $tc = (int) round((float) $setup['tc_level']);
                $nextTc = min(11, $tc + 1);
                $recs[] = [
                    'priority' => $prio++,
                    'category' => 'Electrónica',
                    'parameter' => 'Traction Control (TC)',
                    'current' => (string) $tc,
                    'suggested' => (string) $nextTc,
                    'reason_es' => 'El eje trasero patina al abrir gas; subir un punto de TC protege la goma en tandas largas.',
                    'spoken_short' => "sube el control de tracción de {$tc} a {$nextTc}",
                ];
            }
        }

        // 4. Aerodynamic Bottoming Detection (RideHeight) & Wing Balance
        $minFrontRide = (float) ($setup['min_front_ride_mm'] ?? 0.0);
        $minRearRide = (float) ($setup['min_rear_ride_mm'] ?? 0.0);
        if ($minFrontRide > 0.0 && $minFrontRide <= 4.0) {
            $currRideVal = isset($setup['lf_ride_mm']) ? (float) $setup['lf_ride_mm'] : 0.0;
            if ($currRideVal > 10.0) {
                $cInt = (int) round($currRideVal);
                $sInt = $cInt + 2;
                $currRide = "{$cInt} mm";
                $sugRide = "{$sInt} mm";
                $spokenRide = "sube la altura delantera de {$cInt} a {$sInt} milímetros por bottoming";
            } else {
                $currRide = 'Actual';
                $sugRide = '+2 mm';
                $spokenRide = 'sube dos milímetros la altura delantera porque haces tope en compresión';
            }
            $recs[] = [
                'priority' => $prio++,
                'category' => 'Alturas / Bottoming',
                'parameter' => 'Front Ride Height',
                'current' => $currRide,
                'suggested' => $sugRide,
                'reason_es' => "El splitter delantero baja hasta {$minFrontRide} mm en compresión y hace tope (bottoming); subir 2 mm evita perder apoyo en rápida.",
                'spoken_short' => $spokenRide,
            ];
        } elseif ($minRearRide > 0.0 && $minRearRide <= 5.0) {
            $currRideVal = isset($setup['lr_ride_mm']) ? (float) $setup['lr_ride_mm'] : 0.0;
            if ($currRideVal > 10.0) {
                $cInt = (int) round($currRideVal);
                $sInt = $cInt + 2;
                $currRide = "{$cInt} mm";
                $sugRide = "{$sInt} mm";
                $spokenRide = "sube la altura trasera de {$cInt} a {$sInt} milímetros por bottoming";
            } else {
                $currRide = 'Actual';
                $sugRide = '+2 mm';
                $spokenRide = 'sube dos milímetros la altura trasera para evitar bottoming';
            }
            $recs[] = [
                'priority' => $prio++,
                'category' => 'Alturas / Bottoming',
                'parameter' => 'Rear Ride Height',
                'current' => $currRide,
                'suggested' => $sugRide,
                'reason_es' => "El difusor trasero cae hasta {$minRearRide} mm; subir 2 mm estabiliza el paso por compresiones rápidas.",
                'spoken_short' => $spokenRide,
            ];
        }

        $wing = trim((string) ($setup['wing_setting'] ?? ''));
        $maxSpeed = (float) ($setup['max_speed_kmh'] ?? 0.0);
        if ($wing !== '') {
            if ($wantsMoreTraction || ($metrics['late_traction_ratio'] >= 0.45 && $maxSpeed >= 260.0)) {
                $wShift = $this->shiftNumericSetting($wing, 1.0, 0);
                $recs[] = [
                    'priority' => $prio++,
                    'category' => 'Aerodinámica',
                    'parameter' => 'Rear Wing (Alerón trasero)',
                    'current' => $wing,
                    'suggested' => $wShift !== null ? $wShift['suggested'] : '+1° / +1 clic',
                    'reason_es' => 'Pérdida de apoyo trasero saliendo de curva con buena punta; +1 clic de ala estabiliza la trasera.',
                    'spoken_short' => $wShift !== null
                        ? "sube el alerón trasero de {$wShift['curr_spoken']} a {$wShift['sug_spoken']}"
                        : 'sube un punto el alerón trasero para ganar apoyo',
                ];
            } elseif ($wantsMoreTurnIn && $maxSpeed > 0.0 && $maxSpeed <= 252.0) {
                $wShift = $this->shiftNumericSetting($wing, -1.0, 0);
                $recs[] = [
                    'priority' => $prio++,
                    'category' => 'Aerodinámica',
                    'parameter' => 'Rear Wing (Alerón trasero)',
                    'current' => $wing,
                    'suggested' => $wShift !== null ? $wShift['suggested'] : '-1° / -1 clic',
                    'reason_es' => "Velocidad punta contenida ({$maxSpeed} km/h) y subviraje; bajar 1 clic de ala libera el morro y da recta.",
                    'spoken_short' => $wShift !== null
                        ? "baja el alerón trasero de {$wShift['curr_spoken']} a {$wShift['sug_spoken']}"
                        : 'baja un clic de alerón trasero para liberar el morro y ganar punta',
                ];
            }
        }

        if ($recs === [] && $bb > 30.0) {
            $bbCurr = number_format($bb, 1, ',', '').' %';
            $recs[] = [
                'priority' => 1,
                'category' => 'Balance Base',
                'parameter' => 'Setup equilibrado',
                'current' => $bbCurr,
                'suggested' => 'Mantener base',
                'reason_es' => 'La telemetría de tus vueltas limpias no muestra saturación de ABS ni subviraje crónico; trabaja referencias antes de tocar muelles.',
                'spoken_short' => 'el coche está equilibrado, mantén este setup base y céntrate en referencias',
            ];
        }

        return [
            'setup' => $setup,
            'has_abs' => $hasAbs,
            'has_tc' => $hasTc,
            'tyre_imo_summary' => $tyreSummary,
            'recommendations' => array_slice($recs, 0, 4),
        ];
    }

    /**
     * Format top 2-3 Practice garage clicks into a concise Spanish radio response.
     *
     * @param  array<string, mixed>  $analysis
     */
    public function formatSpokenPracticeRecommendations(string $callsign, array $analysis): string
    {
        $recs = $analysis['recommendations'] ?? [];
        if ($recs === []) {
            return "Aún necesito un par de vueltas limpias {$callsign} para darte ajustes fiables de garaje.";
        }

        $phrases = array_map(
            static fn (array $r) => $r['spoken_short'],
            array_slice($recs, 0, 3)
        );

        return "Propuesta de garaje {$callsign}: ".implode(', y ', $phrases).'.';
    }

    /**
     * @param  array<int, float|int>  $imo
     * @return array<string, array{inner: float, middle: float, outer: float}>
     */
    private function parseTyreImo(array $imo): array
    {
        if (count($imo) < 12) {
            return [];
        }

        $map = [
            'lf' => [(float) $imo[0], (float) $imo[1], (float) $imo[2]],
            'rf' => [(float) $imo[3], (float) $imo[4], (float) $imo[5]],
            'lr' => [(float) $imo[6], (float) $imo[7], (float) $imo[8]],
            'rr' => [(float) $imo[9], (float) $imo[10], (float) $imo[11]],
        ];

        $out = [];
        foreach ($map as $k => [$l, $m, $r]) {
            if ($l > 20.0 && $m > 20.0 && $r > 20.0) {
                $out[$k] = [
                    'inner' => round($l, 1),
                    'middle' => round($m, 1),
                    'outer' => round($r, 1),
                ];
            }
        }

        return $out;
    }

    /**
     * Shift a numeric setup string like "5 deg" or "4" by $delta while preserving its unit suffix.
     *
     * @return array{suggested: string, curr_spoken: string, sug_spoken: string}|null
     */
    private function shiftNumericSetting(string $raw, float $delta, int $decimals = 0): ?array
    {
        if ($raw === '' || ! preg_match('/^(-?\d+(?:[.,]\d+)?)\s*(.*)$/', $raw, $m)) {
            return null;
        }
        $curr = (float) str_replace(',', '.', $m[1]);
        $suffix = trim($m[2]);
        $next = max(0.0, $curr + $delta);

        $currNum = number_format($curr, $decimals, ',', '');
        $nextNum = number_format($next, $decimals, ',', '');
        $suggested = $suffix !== '' ? "{$nextNum} {$suffix}" : $nextNum;

        return [
            'suggested' => $suggested,
            'curr_spoken' => $currNum,
            'sug_spoken' => $nextNum,
        ];
    }

    /**
     * @return array{heavy_abs_ratio: float, avg_understeer_deg: float, late_traction_ratio: float}
     */
    private function aggregateSessionCornerTelemetry(DrivingSession $session): array
    {
        $laps = Lap::query()
            ->where('driving_session_id', $session->id)
            ->where('is_complete', true)
            ->where('is_clean', true)
            ->orderByDesc('id')
            ->limit(6)
            ->get();

        $totalCorners = 0;
        $heavyAbsCorners = 0;
        $lateTractionCorners = 0;
        $understeerSum = 0.0;
        $understeerCount = 0;

        foreach ($laps as $lap) {
            foreach (($lap->corner_metrics ?? []) as $cm) {
                $totalCorners++;
                if (((float) ($cm['abs_active_ratio'] ?? 0.0)) >= 0.42) {
                    $heavyAbsCorners++;
                }
                if (((float) ($cm['late_throttle_m'] ?? 0.0)) >= 10.0) {
                    $lateTractionCorners++;
                }
                if (isset($cm['understeer_deg'])) {
                    $understeerSum += (float) $cm['understeer_deg'];
                    $understeerCount++;
                }
            }
        }

        return [
            'heavy_abs_ratio' => $totalCorners > 0 ? ($heavyAbsCorners / $totalCorners) : 0.0,
            'avg_understeer_deg' => $understeerCount > 0 ? ($understeerSum / $understeerCount) : 0.0,
            'late_traction_ratio' => $totalCorners > 0 ? ($lateTractionCorners / $totalCorners) : 0.0,
        ];
    }
}
