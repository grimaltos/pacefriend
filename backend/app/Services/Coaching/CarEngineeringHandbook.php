<?php

namespace App\Services\Coaching;

class CarEngineeringHandbook
{
    /**
     * Resolve car-specific iRacing engineering traits, optimal tyre thermal windows,
     * electronic aid ranges (GT3 / Porsche 992.2 Cup), and setup/balance tendencies.
     *
     * @param  array<string, mixed>  $setup
     * @return array<string, mixed>
     */
    public static function forCar(string $carName, array $setup = []): array
    {
        $low = strtolower(trim($carName));
        $hasAbs = (float) ($setup['abs_level'] ?? 0.0) > 0.0;
        $hasTc = (float) ($setup['tc_level'] ?? 0.0) > 0.0;

        if (str_contains($low, 'cup')) {
            if (! $hasAbs && ! $hasTc && ! str_contains($low, '992.2')) {
                return [
                    'class' => 'Porsche Cup (Sin ayudas / Raw Spec)',
                    'optimal_tyre_temp_c' => '75–92 °C',
                    'brake_bias_window' => '51.5–55.5 %',
                    'traits' => 'Motor trasero; sin ABS ni TC activos. Muy sensible a bloqueo delantero con depósito lleno y sobreviraje al vaciarse. Modula freno progresivo (trail-brake suave) y retrasa Brake Bias si bloqueas delante.',
                ];
            }

            return [
                'class' => 'Porsche 911 GT3 Cup (992.2)',
                'optimal_tyre_temp_c' => '75–92 °C',
                'brake_bias_window' => '51.5–55.5 %',
                'aids_range' => 'ABS 0–11, TC 0–11 (0 = desactivado)',
                'traits' => 'Motor trasero con ABS y TC 0–11. Abusar del ABS provoca vibración (chatter) y alarga frenada; pisar gas demasiado pronto apoyándose en el TC genera subviraje a la salida. Muy buena tracción trasera natural.',
            ];
        }

        if (str_contains($low, 'porsche') && str_contains($low, 'gt3')) {
            return [
                'class' => 'Porsche 911 GT3 R (992)',
                'optimal_tyre_temp_c' => '75–94 °C',
                'brake_bias_window' => '52.0–56.0 %',
                'traits' => 'Motor trasero: gran tracción en salida y frenada estable, pero eje delantero ligero en curva rápida. Sensible a altura delantera (rake) y ARB delantera si subvira en apoyo rápido.',
            ];
        }

        if (str_contains($low, 'ferrari') && str_contains($low, '296')) {
            return [
                'class' => 'Ferrari 296 GT3',
                'optimal_tyre_temp_c' => '75–95 °C',
                'brake_bias_window' => '53.0–57.0 %',
                'traits' => 'Motor central muy equilibrado y sensible a la altura aerodinámica delantera. Si pierde giro en rápida, ablanda ARB delantera o baja un clic el reparto de frenada.',
            ];
        }

        if (str_contains($low, 'bmw') && str_contains($low, 'm4')) {
            return [
                'class' => 'BMW M4 GT3',
                'optimal_tyre_temp_c' => '75–95 °C',
                'brake_bias_window' => '53.5–57.5 %',
                'traits' => 'Motor delantero: muy estable en pianos y frenada fuerte, tiende a subvirar en mitad de curva si entras con demasiada velocidad. Cuida temperatura delantera izquierda en circuitos de derechas.',
            ];
        }

        if (str_contains($low, 'mercedes') || str_contains($low, 'amg')) {
            return [
                'class' => 'Mercedes-AMG GT3',
                'optimal_tyre_temp_c' => '75–95 °C',
                'brake_bias_window' => '53.5–58.0 %',
                'traits' => 'Motor delantero con gran par y estabilidad en pianos; protege las gomas delanteras en curvas largas de apoyo evitando exceso de ángulo de volante.',
            ];
        }

        if (str_contains($low, 'mclaren') || str_contains($low, 'lamborghini') || str_contains($low, 'audi') || str_contains($low, 'corvette') || str_contains($low, 'mustang') || str_contains($low, 'aston') || str_contains($low, 'gt3')) {
            return [
                'class' => 'GT3',
                'optimal_tyre_temp_c' => '75–95 °C',
                'brake_bias_window' => '52.5–57.0 %',
                'traits' => 'Clase GT3 con ABS y TC activos. Busca usar el 80–90 % de freno sin saturar ABS en el vértice, y modula el gas para que el TC no corte potencia en salida.',
            ];
        }

        return [
            'class' => $carName !== '' ? $carName : 'iRacing Race Car',
            'optimal_tyre_temp_c' => '75–95 °C',
            'traits' => 'Prioriza estabilidad en frenada, paso limpio por vértice sin exceso de ángulo de volante y tracción progresiva.',
        ];
    }
}
