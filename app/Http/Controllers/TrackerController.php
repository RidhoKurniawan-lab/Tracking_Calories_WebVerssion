<?php

namespace App\Http\Controllers;

use App\Services\GoogleSheetsTracker;
use App\Services\NutritionParserService;
use App\Services\TelegramBotService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Throwable;

class TrackerController extends Controller
{
    public function __construct(
        private readonly GoogleSheetsTracker $tracker,
        private readonly NutritionParserService $nutritionParser,
        private readonly TelegramBotService $telegramBot,
    ) {}

    public function index(Request $request): Response
    {
        $forceRefresh = $request->boolean('refresh');
        $error = null;
        $data = [
            'spreadsheet_name' => config('tracker.spreadsheet_name', 'OMAD_Tracker'),
            'today' => [
                'date' => now()->format('Y-m-d'),
                'calories_in' => 0,
                'steps' => 0,
                'distance_km' => 0.0,
            ],
            'avg_7d' => [
                'calories_in' => 0,
                'steps' => 0,
                'distance_km' => 0.0,
                'days' => 0,
            ],
            'daily_summary' => [],
            'in_logs' => [],
            'out_logs' => [],
            'fetched_at' => null,
        ];

        try {
            $data = $this->tracker->getDashboardData($forceRefresh);
        } catch (Throwable $e) {
            $error = $e->getMessage();
        }

        return Inertia::render('Dashboard', [
            'tracker' => $data,
            'configError' => $error,
        ]);
    }

    public function refresh(): RedirectResponse
    {
        return redirect()->route('dashboard', ['refresh' => 1]);
    }

    public function storeWorkout(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'date' => ['nullable', 'date_format:Y-m-d'],
            'steps' => ['required', 'numeric', 'min:0'],
            'distance_km' => ['required', 'numeric', 'min:0'],
        ]);

        try {
            $res = $this->tracker->upsertWorkout(
                $validated['steps'],
                $validated['distance_km'],
                $validated['date'] ?? null
            );

            $msg = match ($res['status']) {
                'no_change' => "Workout {$res['tanggal']}: tidak ada perubahan.",
                'updated' => "Workout diperbarui ({$res['steps']} steps, {$res['distance_km']} km).",
                default => "Workout dicatat ({$res['steps']} steps, {$res['distance_km']} km).",
            };

            return redirect()->route('dashboard')->with('status', $msg);
        } catch (Throwable $e) {
            return redirect()->route('dashboard')->with('error', $e->getMessage());
        }
    }

    public function storeCalories(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'calories' => ['required', 'integer', 'min:0', 'max:20000'],
            'datetime' => ['nullable', 'string', 'max:32'],
        ]);

        try {
            $res = $this->tracker->appendCalories(
                (int) $validated['calories'],
                $validated['datetime'] ?? null
            );

            return redirect()->route('dashboard')->with(
                'status',
                "Kalori dicatat: {$res['calories']} kcal pada {$res['timestamp']}."
            );
        } catch (Throwable $e) {
            return redirect()->route('dashboard')->with('error', $e->getMessage());
        }
    }

    public function storeFoodAi(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'description' => ['required', 'string', 'max:500'],
            'datetime' => ['nullable', 'string', 'max:32'],
        ]);

        try {
            $parsed = $this->nutritionParser->parse($validated['description']);

            $res = $this->tracker->appendCalories(
                $parsed['total_kalori'],
                $validated['datetime'] ?? null
            );

            return redirect()->route('dashboard')->with(
                'status',
                "Log OMAD terekam: {$parsed['makanan_parsed']} ({$res['calories']} kcal) pada {$res['timestamp']}."
            );
        } catch (Throwable $e) {
            return redirect()->route('dashboard')->with('error', $e->getMessage());
        }
    }

    public function webhookFoodAi(Request $request): JsonResponse
    {
        $expectedKey = (string) config('tracker.shortcut_secret_key', '');
        $providedKey = (string) ($request->header('X-API-Key') ?? '');

        if ($expectedKey === '' || ! hash_equals($expectedKey, $providedKey)) {
            return response()->json(['detail' => 'Unauthorized'], 401);
        }

        $text = (string) ($request->input('description') ?? $request->input('text') ?? '');

        try {
            $parsed = $this->nutritionParser->parse($text);

            $saved = $this->tracker->appendCalories(
                $parsed['total_kalori'],
                $request->input('datetime')
            );

            return response()->json([
                'status' => 'inserted',
                'timestamp' => $saved['timestamp'],
                'makanan_parsed' => $parsed['makanan_parsed'],
                'total_kalori' => $parsed['total_kalori'],
                'model' => $parsed['model'],
            ]);
        } catch (Throwable $e) {
            return response()->json(['detail' => $e->getMessage()], 422);
        }
    }

    /**
     * Webhook endpoint compatible with iOS Shortcuts (mirrors bot.py POST /workout).
     */
    public function webhookWorkout(Request $request): JsonResponse
    {
        $expectedKey = (string) config('tracker.shortcut_secret_key', '');
        $providedKey = (string) ($request->header('X-API-Key') ?? '');

        if ($expectedKey === '' || ! hash_equals($expectedKey, $providedKey)) {
            return response()->json(['detail' => 'Unauthorized'], 401);
        }

        $body = $request->all();
        $stepsRaw = $body['Steps'] ?? $body['steps'] ?? 0;
        $distanceRaw = $body['Distance'] ?? $body['distance_km'] ?? $body['distance'] ?? 0.0;
        $dateRaw = $body['date'] ?? null;

        try {
            $result = $this->tracker->upsertWorkout(
                $stepsRaw,
                $distanceRaw,
                is_string($dateRaw) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateRaw) ? $dateRaw : null
            );

            if (in_array($result['status'] ?? '', ['inserted', 'updated'], true)) {
                $this->notifyTelegramWorkout($result);
            }

            return response()->json($result);
        } catch (Throwable $e) {
            return response()->json(['detail' => $e->getMessage()], 500);
        }
    }

    public function webhookTelegram(Request $request): JsonResponse
    {
        $this->telegramBot->handleUpdate($request->all());

        return response()->json(['ok' => true]);
    }

    private function notifyTelegramWorkout(array $result): void
    {
        $chatId = trim((string) config('services.telegram.chat_id', ''));
        if ($chatId === '') {
            return;
        }

        $label = ($result['status'] ?? '') === 'updated' ? 'Diperbarui' : 'Dicatat';
        $text = "🏃 *Aktivitas Harian {$label} (Sheet 2)*\n"
            ."• Waktu: `{$result['tanggal']}`\n"
            ."• Steps: *{$result['steps']}*\n"
            ."• Distance: *{$result['distance_km']} km*";

        $this->telegramBot->sendMessage($chatId, $text);
    }
}
