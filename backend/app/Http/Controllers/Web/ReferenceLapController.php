<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Models\Lap;
use App\Models\ReferenceLap;
use App\Models\Track;
use App\Services\Coaching\CommunityKnowledgeService;
use App\Services\Garage61\Garage61ClientService;
use App\Services\Garage61\Garage61CsvParserService;
use App\Services\Garage61\Garage61ImporterService;
use App\Services\Garage61\Garage61OAuthService;
use App\Services\Telemetry\IbtFileParserService;
use App\Services\Telemetry\TelemetryNormalizerService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use InvalidArgumentException;
use RuntimeException;

class ReferenceLapController extends Controller
{
    public function __construct(
        private readonly IbtFileParserService $ibtParser,
        private readonly Garage61CsvParserService $g61CsvParser,
        private readonly Garage61ClientService $g61Client,
        private readonly Garage61OAuthService $g61OAuth,
        private readonly TelemetryNormalizerService $normalizer,
        private readonly Garage61ImporterService $g61Importer,
        private readonly CommunityKnowledgeService $communityKnowledge,
    ) {}

    public function index(Request $request): Response
    {
        $user = $request->user();

        $references = ReferenceLap::query()
            ->with('track:id,name,slug,length_km')
            ->where(static function ($q) use ($user) {
                $q->where('user_id', $user->id)->orWhereNull('user_id');
            })
            ->orderByRaw('CASE WHEN is_pinned THEN 0 ELSE 1 END')
            ->orderByRaw('CASE WHEN user_id IS NULL THEN 1 ELSE 0 END')
            ->orderBy('track_temp_c')
            ->get()
            ->map(static fn (ReferenceLap $r) => [
                'id' => $r->id,
                'is_owned' => $r->user_id === $user->id,
                'is_pinned' => (bool) $r->is_pinned,
                'label' => $r->label ?: "{$r->car_name} ({$r->track_temp_c} °C)",
                'car_name' => $r->car_name,
                'driver_name' => $r->driver_name,
                'lap_time_ms' => $r->lap_time_ms,
                'track_temp_c' => $r->track_temp_c,
                'air_temp_c' => $r->air_temp_c,
                'is_wet' => $r->is_wet,
                'source' => $r->source,
                'external_id' => $r->external_id,
                'track' => $r->track,
                'created_at' => $r->created_at?->toIso8601String(),
            ]);

        $g61Tracks = [];
        $g61Cars = [];
        $g61Analyses = [];

        if (filled($user->garage61_token)) {
            try {
                $token = $this->g61OAuth->resolveValidAccessToken($user);
                $g61Tracks = array_map(static fn (array $t) => [
                    'id' => $t['id'],
                    'label' => trim(($t['name'] ?? '').(! empty($t['variant']) ? ' — '.$t['variant'] : '')),
                ], $this->g61Client->listTracks($token));
                usort($g61Tracks, static fn (array $a, array $b) => strcmp($a['label'], $b['label']));

                $g61Cars = array_map(static fn (array $c) => [
                    'id' => $c['id'],
                    'name' => $c['name'] ?? '',
                ], $this->g61Client->listCars($token));
                usort($g61Cars, static fn (array $a, array $b) => strcmp($a['name'], $b['name']));

                $g61Analyses = $this->g61Client->listAnalyses($token);
            } catch (\Throwable) {
                // Non-fatal if G61 catalog temporarily unavailable
            }
        }

        return Inertia::render('References/Index', [
            'references' => $references,
            'tracks' => Track::query()->orderBy('name')->get(['id', 'slug', 'name']),
            'garage61Connected' => filled($user->garage61_token),
            'g61Tracks' => $g61Tracks,
            'g61Cars' => $g61Cars,
            'g61Analyses' => $g61Analyses,
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'telemetry_file' => ['required', 'file', 'max:51200'],
            'track_id' => ['nullable', 'integer', 'exists:tracks,id'],
            'car_name' => ['nullable', 'string', 'max:160'],
            'lap_time_override' => ['nullable', 'string', 'max:24'],
            'label' => ['nullable', 'string', 'max:180'],
            'track_temp_override' => ['nullable', 'numeric', 'min:-10', 'max:75'],
            'air_temp_override' => ['nullable', 'numeric', 'min:-20', 'max:60'],
            'is_wet' => ['nullable', 'boolean'],
        ]);

        $file = $request->file('telemetry_file');
        $rawContent = (string) file_get_contents($file->getRealPath());
        $originalName = $file->getClientOriginalName();
        $isCsv = strtolower($file->getClientOriginalExtension()) === 'csv' || $this->looksLikeGarage61Csv($rawContent);

        if ($isCsv) {
            if (empty($validated['track_id']) || empty(trim((string) ($validated['car_name'] ?? '')))) {
                return back()->withErrors([
                    'telemetry_file' => 'Para subir un CSV de Garage 61 selecciona el Circuito y escribe el nombre del Coche.',
                ]);
            }

            $track = Track::query()->findOrFail((int) $validated['track_id']);
            try {
                $csvParsed = $this->g61CsvParser->parseUploadedFile($rawContent, $track->length_km);
            } catch (InvalidArgumentException $e) {
                return back()->withErrors(['telemetry_file' => $e->getMessage()]);
            }

            $overrideMs = $this->parseLapTimeStringToMs($validated['lap_time_override'] ?? null);
            $parsed = [
                'track_slug' => $track->slug,
                'track_name' => $track->name,
                'track_length_km' => $track->length_km,
                'car_name' => trim((string) $validated['car_name']),
                'lap_time_ms' => $overrideMs ?? $csvParsed['inferred_lap_time_ms'],
                'track_temp_c' => $csvParsed['track_temp_c'],
                'air_temp_c' => $csvParsed['air_temp_c'],
                'is_wet' => false,
                'source' => 'g61_csv_upload',
                'samples' => $csvParsed['samples'],
            ];
        } else {
            try {
                $parsed = $this->ibtParser->parseContent($rawContent, $originalName);
            } catch (InvalidArgumentException $e) {
                return back()->withErrors(['telemetry_file' => $e->getMessage()]);
            }

            $track = ! empty($validated['track_id'])
                ? Track::query()->findOrFail((int) $validated['track_id'])
                : Track::resolveOrCreateCurated(
                    $parsed['track_slug'],
                    $parsed['track_name'],
                    $parsed['track_length_km']
                );

            if (! empty(trim((string) ($validated['car_name'] ?? '')))) {
                $parsed['car_name'] = trim((string) $validated['car_name']);
            }
            if ($overrideMs = $this->parseLapTimeStringToMs($validated['lap_time_override'] ?? null)) {
                $parsed['lap_time_ms'] = $overrideMs;
            }
        }

        $trackTemp = isset($validated['track_temp_override']) && $validated['track_temp_override'] !== null
            ? (float) $validated['track_temp_override']
            : (float) $parsed['track_temp_c'];

        $airTemp = isset($validated['air_temp_override']) && $validated['air_temp_override'] !== null
            ? (float) $validated['air_temp_override']
            : (float) $parsed['air_temp_c'];

        $isWet = $request->has('is_wet') ? $request->boolean('is_wet') : (bool) $parsed['is_wet'];

        $normalized = $this->normalizer->normalizeSamples($parsed['samples']);
        $baselines = $this->normalizer->extractCornerBaselines($parsed['samples'], $track->corners ?? [], $parsed['lap_time_ms'], $track->length_km, true);
        $sectorSplits = $this->normalizer->extractSectorMetrics($parsed['samples'], $track->effectiveSectors(), $parsed['lap_time_ms'], $track->length_km, true);

        $createdRef = ReferenceLap::query()->create([
            'user_id' => $request->user()->id,
            'track_id' => $track->id,
            'car_name' => $parsed['car_name'],
            'label' => $validated['label'] ?: "{$originalName} ({$trackTemp} °C)",
            'lap_time_ms' => $parsed['lap_time_ms'],
            'track_temp_c' => $trackTemp,
            'air_temp_c' => $airTemp,
            'is_wet' => $isWet,
            'fuel_level_l' => $parsed['fuel_level_l'] ?? null,
            'fuel_used_l' => $parsed['fuel_used_l'] ?? null,
            'source' => $parsed['source'],
            'normalized_points' => $normalized,
            'corner_baselines' => $baselines,
            'sector_splits_ms' => $sectorSplits,
        ]);

        $this->communityKnowledge->seedFromReferenceLap($createdRef, $track);

        return back()->with('success', "Vuelta de referencia cargada para {$track->name} ({$trackTemp} °C asfalto).");
    }

    private function looksLikeGarage61Csv(string $raw): bool
    {
        $firstLine = strtolower((string) strtok(ltrim($raw, "\xEF\xBB\xBF \t\r\n"), "\r\n"));
        return str_contains($firstLine, ',') && str_contains($firstLine, 'lapdistpct') && str_contains($firstLine, 'speed');
    }

    private function parseLapTimeStringToMs(?string $input): ?int
    {
        $s = trim((string) $input);
        if ($s === '') {
            return null;
        }
        // Format M:SS.mmm (e.g. 2:17.450)
        if (preg_match('/^(\d+):(\d{1,2})(?:[.,](\d{1,3}))?$/', $s, $m)) {
            $minutes = (int) $m[1];
            $seconds = (int) $m[2];
            $millis = isset($m[3]) ? (int) str_pad($m[3], 3, '0') : 0;
            return ($minutes * 60000) + ($seconds * 1000) + $millis;
        }
        // Seconds float (e.g. 137.450)
        if (is_numeric($s) && (float) $s > 5.0) {
            return (int) round(((float) $s) * 1000.0);
        }
        return null;
    }

    public function importGarage61Url(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'g61_input' => ['required', 'string', 'max:1000'],
        ]);

        try {
            $imported = $this->g61Importer->importFromUrlOrIds($request->user(), $validated['g61_input']);
        } catch (RuntimeException|InvalidArgumentException $e) {
            return back()->withErrors(['g61_input' => $e->getMessage()]);
        }

        $count = count($imported);
        return back()->with('success', "Se importaron {$count} vuelta(s) de referencia desde Garage 61.");
    }

    public function searchGarage61(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'track_id' => ['nullable', 'integer', 'exists:tracks,id'],
            'g61_track_id' => ['nullable', 'integer', 'min:1'],
            'g61_car_id' => ['nullable', 'integer', 'min:1'],
            'car_name' => ['nullable', 'string', 'max:160'],
            'track_temp_c' => ['nullable', 'numeric', 'min:-10', 'max:75'],
            'only_team' => ['nullable', 'boolean'],
        ]);

        $track = ! empty($validated['track_id']) ? Track::query()->find((int) $validated['track_id']) : null;

        try {
            $items = $this->g61Importer->searchForPanel(
                $request->user(),
                $track,
                (string) ($validated['car_name'] ?? ''),
                isset($validated['track_temp_c']) && $validated['track_temp_c'] !== '' ? (float) $validated['track_temp_c'] : null,
                (bool) ($validated['only_team'] ?? false),
                ! empty($validated['g61_track_id']) ? (int) $validated['g61_track_id'] : null,
                ! empty($validated['g61_car_id']) ? (int) $validated['g61_car_id'] : null,
            );
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json(['items' => $items]);
    }

    public function importGarage61Lap(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'lap_id' => ['required', 'string', 'max:96'],
            'track_id' => ['nullable', 'integer', 'exists:tracks,id'],
            'car_name' => ['nullable', 'string', 'max:160'],
        ]);

        $track = ! empty($validated['track_id']) ? Track::query()->find((int) $validated['track_id']) : null;

        try {
            $ref = $this->g61Importer->importSingleLap(
                $request->user(),
                $validated['lap_id'],
                'garage61_manual',
                $track,
                $validated['car_name'] ?? null
            );
        } catch (RuntimeException|InvalidArgumentException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('success', "Referencia G61 importada: {$ref->label}.");
    }

    public function promoteFromLap(Request $request, Lap $lap): RedirectResponse
    {
        abort_unless($lap->user_id === $request->user()->id, 403);

        if (! $lap->is_clean) {
            return back()->with('error', 'Solo se pueden promocionar vueltas limpias como referencia.');
        }

        $lap->loadMissing('track');
        $normalized = $this->normalizer->normalizeSamples($lap->samples ?? []);
        $baselines = $this->normalizer->extractCornerBaselines(
            $lap->samples ?? [],
            $lap->track->corners ?? [],
            $lap->lap_time_ms,
            $lap->track->length_km,
            true
        );
        $sectorSplits = $this->normalizer->extractSectorMetrics(
            $lap->samples ?? [],
            $lap->track->effectiveSectors(),
            $lap->lap_time_ms,
            $lap->track->length_km,
            true
        );

        ReferenceLap::query()->create([
            'user_id' => $request->user()->id,
            'track_id' => $lap->track_id,
            'car_name' => $lap->car_name,
            'label' => "Vuelta #{$lap->lap_number} propia ({$lap->track_temp_c} °C)",
            'lap_time_ms' => $lap->lap_time_ms,
            'track_temp_c' => $lap->track_temp_c,
            'air_temp_c' => $lap->air_temp_c,
            'is_wet' => $lap->is_wet,
            'fuel_level_l' => $lap->fuel_level_l,
            'fuel_used_l' => $lap->fuel_used_l,
            'source' => 'promoted_lap',
            'normalized_points' => $normalized,
            'corner_baselines' => $baselines,
            'sector_splits_ms' => $sectorSplits,
        ]);

        return back()->with('success', "Vuelta #{$lap->lap_number} guardada en tu biblioteca de referencias ({$lap->track_temp_c} °C).");
    }

    public function togglePin(Request $request, ReferenceLap $referenceLap): RedirectResponse
    {
        abort_unless($referenceLap->user_id === $request->user()->id, 403);

        $referenceLap->update(['is_pinned' => ! $referenceLap->is_pinned]);
        $msg = $referenceLap->is_pinned
            ? "Referencia fijada (📌): el coach la priorizará sobre el resto."
            : 'Referencia desfijada.';

        return back()->with('success', $msg);
    }

    public function pruneStale(Request $request): RedirectResponse
    {
        $mode = (string) $request->input('mode', 'autopilot');
        $query = ReferenceLap::query()
            ->where('user_id', $request->user()->id)
            ->where('is_pinned', false);

        if ($mode === 'older_90d') {
            $query->where('created_at', '<', now()->subDays(90));
            $deleted = $query->delete();
            return back()->with('success', "Se limpiaron {$deleted} referencias antiguas (> 90 días, no fijadas).");
        }

        $query->where('source', 'garage61_autopilot');
        $deleted = $query->delete();

        return back()->with('success', "Se limpiaron {$deleted} referencias auto-cacheadas por Autopilot.");
    }

    public function destroy(Request $request, ReferenceLap $referenceLap): RedirectResponse
    {
        abort_unless($referenceLap->user_id === $request->user()->id, 403);
        $referenceLap->delete();

        return back()->with('success', 'Vuelta de referencia eliminada.');
    }
}
