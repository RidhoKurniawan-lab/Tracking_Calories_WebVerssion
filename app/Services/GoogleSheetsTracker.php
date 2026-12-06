<?php

namespace App\Services;

use Carbon\Carbon;
use Google\Client;
use Google\Service\Drive;
use Google\Service\Sheets;
use Google\Service\Sheets\ValueRange;
use Illuminate\Support\Facades\Cache;
use RuntimeException;

class GoogleSheetsTracker
{
    private const CACHE_KEY = 'tracker_dashboard_data';

    private ?Sheets $sheetsService = null;

    private ?Drive $driveService = null;

    private ?string $spreadsheetId = null;

    /**
     * Parse numeric input safely, supporting multiline strings and comma decimals (mirrors bot.py).
     */
    public static function parseNumber(mixed $val, float $default = 0.0): float
    {
        if ($val === null || $val === '') {
            return $default;
        }

        if (is_int($val) || is_float($val)) {
            return round((float) $val, 3);
        }

        if (is_string($val)) {
            $lines = preg_split('/\r\n|\r|\n/', $val) ?: [];
            $nums = [];

            foreach ($lines as $line) {
                $clean = str_replace(',', '.', trim($line));
                if ($clean !== '' && is_numeric($clean)) {
                    $nums[] = (float) $clean;
                }
            }

            if ($nums !== []) {
                $nonZero = array_values(array_filter($nums, fn (float $n) => $n !== 0.0));
                $chosen = $nonZero !== [] ? end($nonZero) : end($nums);

                return round((float) $chosen, 3);
            }
        }

        return $default;
    }

    /**
     * Normalize steps to a non-negative integer.
     */
    public static function normalizeSteps(mixed $raw): int
    {
        return max(0, (int) round(self::parseNumber($raw, 0.0)));
    }

    /**
     * Normalize distance to km (3 decimals), converting raw meters (> 100) to km.
     */
    public static function normalizeDistanceKm(mixed $raw): float
    {
        $val = max(0.0, self::parseNumber($raw, 0.0));

        if ($val > 100.0) {
            $val /= 1000.0;
        }

        return round($val, 3);
    }

    /**
     * Fetch dashboard summary and sheet logs with short-lived cache.
     */
    public function getDashboardData(bool $forceRefresh = false): array
    {
        if ($forceRefresh) {
            Cache::forget(self::CACHE_KEY);
        }

        $ttl = max(5, (int) config('tracker.cache_ttl', 60));

        return Cache::remember(self::CACHE_KEY, now()->addSeconds($ttl), function (): array {
            $sheetIn = config('tracker.sheet_in', 'IN');
            $sheetOut = config('tracker.sheet_out', 'OUT');

            $inRows = $this->readRange("{$sheetIn}!A:B");
            $outRows = $this->readRange("{$sheetOut}!A:C");

            $inLogs = [];
            $dailyCalories = [];

            foreach (array_slice($inRows, 1) as $idx => $row) {
                $rawTime = trim((string) ($row[0] ?? ''));
                if ($rawTime === '') {
                    continue;
                }

                $date = substr($rawTime, 0, 10);
                $calories = (int) round(self::parseNumber($row[1] ?? 0, 0.0));

                $inLogs[] = [
                    'row' => $idx + 2,
                    'timestamp' => $rawTime,
                    'date' => $date,
                    'calories' => $calories,
                ];

                $dailyCalories[$date] = ($dailyCalories[$date] ?? 0) + $calories;
            }

            $outLogs = [];
            $dailyWorkouts = [];

            foreach (array_slice($outRows, 1) as $idx => $row) {
                $rawTime = trim((string) ($row[0] ?? ''));
                if ($rawTime === '') {
                    continue;
                }

                $date = substr($rawTime, 0, 10);
                $steps = self::normalizeSteps($row[1] ?? 0);
                $distanceKm = self::normalizeDistanceKm($row[2] ?? 0.0);

                $outLogs[] = [
                    'row' => $idx + 2,
                    'timestamp' => $rawTime,
                    'date' => $date,
                    'steps' => $steps,
                    'distance_km' => $distanceKm,
                ];

                $dailyWorkouts[$date] = [
                    'timestamp' => $rawTime,
                    'steps' => $steps,
                    'distance_km' => $distanceKm,
                ];
            }

            $allDates = array_unique(array_merge(array_keys($dailyCalories), array_keys($dailyWorkouts)));
            rsort($allDates);

            $dailySummary = [];
            foreach ($allDates as $date) {
                $workout = $dailyWorkouts[$date] ?? null;
                $dailySummary[] = [
                    'date' => $date,
                    'calories_in' => $dailyCalories[$date] ?? 0,
                    'steps' => $workout['steps'] ?? 0,
                    'distance_km' => $workout['distance_km'] ?? 0.0,
                    'workout_updated_at' => $workout['timestamp'] ?? null,
                ];
            }

            $today = Carbon::now('Asia/Jakarta')->format('Y-m-d');
            $todaySummary = [
                'date' => $today,
                'calories_in' => $dailyCalories[$today] ?? 0,
                'steps' => $dailyWorkouts[$today]['steps'] ?? 0,
                'distance_km' => $dailyWorkouts[$today]['distance_km'] ?? 0.0,
            ];

            $recent7 = array_slice($dailySummary, 0, 7);
            $count7 = max(1, count($recent7));
            $avg7 = [
                'calories_in' => (int) round(array_sum(array_column($recent7, 'calories_in')) / $count7),
                'steps' => (int) round(array_sum(array_column($recent7, 'steps')) / $count7),
                'distance_km' => round(array_sum(array_column($recent7, 'distance_km')) / $count7, 2),
                'days' => count($recent7),
            ];

            usort($inLogs, fn (array $a, array $b) => strcmp($b['timestamp'], $a['timestamp']));
            usort($outLogs, fn (array $a, array $b) => strcmp($b['timestamp'], $a['timestamp']));

            return [
                'spreadsheet_name' => config('tracker.spreadsheet_name', 'OMAD_Tracker'),
                'today' => $todaySummary,
                'avg_7d' => $avg7,
                'daily_summary' => $dailySummary,
                'in_logs' => $inLogs,
                'out_logs' => $outLogs,
                'fetched_at' => Carbon::now('Asia/Jakarta')->format('Y-m-d H:i:s'),
            ];
        });
    }

    /**
     * Upsert daily workout row in OUT sheet (1 row per YYYY-MM-DD date, skip if unchanged).
     */
    public function upsertWorkout(mixed $stepsRaw, mixed $distanceRaw, ?string $date = null): array
    {
        $now = Carbon::now('Asia/Jakarta');
        $targetDate = $date ?: $now->format('Y-m-d');
        $timestamp = $targetDate === $now->format('Y-m-d')
            ? $now->format('Y-m-d H:i')
            : "{$targetDate} 12:00";

        $stepsVal = self::normalizeSteps($stepsRaw);
        $distanceVal = self::normalizeDistanceKm($distanceRaw);

        $sheetOut = config('tracker.sheet_out', 'OUT');
        $existingRows = $this->readRange("{$sheetOut}!A:C");

        $targetRowIdx = null;
        foreach (array_slice($existingRows, 1) as $idx => $row) {
            if (! empty($row[0]) && str_starts_with((string) $row[0], $targetDate)) {
                $targetRowIdx = $idx + 2;
                $existingSteps = (string) self::normalizeSteps($row[1] ?? 0);
                $existingDist = (string) self::normalizeDistanceKm($row[2] ?? 0.0);

                if ($existingSteps === (string) $stepsVal && $existingDist === (string) $distanceVal) {
                    return [
                        'status' => 'no_change',
                        'tanggal' => $targetDate,
                        'steps' => $stepsVal,
                        'distance_km' => $distanceVal,
                    ];
                }
                break;
            }
        }

        $body = new ValueRange([
            'values' => [[$timestamp, $stepsVal, $distanceVal]],
        ]);

        if ($targetRowIdx !== null) {
            $this->sheets()->spreadsheets_values->update(
                $this->resolveSpreadsheetId(),
                "{$sheetOut}!A{$targetRowIdx}:C{$targetRowIdx}",
                $body,
                ['valueInputOption' => 'USER_ENTERED']
            );
            $actionStatus = 'updated';
        } else {
            $this->sheets()->spreadsheets_values->append(
                $this->resolveSpreadsheetId(),
                "{$sheetOut}!A:C",
                $body,
                ['valueInputOption' => 'USER_ENTERED']
            );
            $actionStatus = 'inserted';
        }

        Cache::forget(self::CACHE_KEY);

        return [
            'status' => $actionStatus,
            'tanggal' => $timestamp,
            'steps' => $stepsVal,
            'distance_km' => $distanceVal,
        ];
    }

    /**
     * Append a 2-column calorie intake entry [timestamp, calories] to the IN sheet (mirrors bot.py).
     */
    public function appendCalories(int $calories, ?string $datetime = null): array
    {
        $timestamp = $datetime
            ? Carbon::parse($datetime, 'Asia/Jakarta')->format('Y-m-d H:i')
            : Carbon::now('Asia/Jakarta')->format('Y-m-d H:i');

        $sheetIn = config('tracker.sheet_in', 'IN');
        $body = new ValueRange([
            'values' => [[$timestamp, max(0, $calories)]],
        ]);

        $this->sheets()->spreadsheets_values->append(
            $this->resolveSpreadsheetId(),
            "{$sheetIn}!A:B",
            $body,
            ['valueInputOption' => 'USER_ENTERED']
        );

        Cache::forget(self::CACHE_KEY);

        return [
            'status' => 'inserted',
            'timestamp' => $timestamp,
            'calories' => max(0, $calories),
        ];
    }

    private function readRange(string $range): array
    {
        $response = $this->sheets()->spreadsheets_values->get(
            $this->resolveSpreadsheetId(),
            $range
        );

        return $response->getValues() ?? [];
    }

    private function sheets(): Sheets
    {
        if ($this->sheetsService === null) {
            $client = $this->buildGoogleClient();
            $this->sheetsService = new Sheets($client);
            $this->driveService = new Drive($client);
        }

        return $this->sheetsService;
    }

    private function resolveSpreadsheetId(): string
    {
        if ($this->spreadsheetId !== null) {
            return $this->spreadsheetId;
        }

        $configuredId = config('tracker.spreadsheet_id');
        if (is_string($configuredId) && trim($configuredId) !== '') {
            return $this->spreadsheetId = trim($configuredId);
        }

        $name = (string) config('tracker.spreadsheet_name', 'OMAD_Tracker');
        $cacheKey = 'tracker_spreadsheet_id_'.md5($name);

        $id = Cache::remember($cacheKey, now()->addHours(12), function () use ($name): string {
            $this->sheets();
            $escaped = str_replace("'", "\\'", $name);
            $files = $this->driveService->files->listFiles([
                'q' => "name = '{$escaped}' and mimeType = 'application/vnd.google-apps.spreadsheet' and trashed = false",
                'fields' => 'files(id, name)',
                'pageSize' => 1,
            ]);

            $list = $files->getFiles();
            if (empty($list)) {
                throw new RuntimeException("Spreadsheet '{$name}' tidak ditemukan di Google Drive.");
            }

            return $list[0]->getId();
        });

        return $this->spreadsheetId = $id;
    }

    private function buildGoogleClient(): Client
    {
        $clientSecretRaw = config('tracker.google_client_secret');
        $authorizedUserRaw = config('tracker.google_authorized_user');

        if (! $clientSecretRaw && file_exists(base_path('client_secret.json'))) {
            $clientSecretRaw = file_get_contents(base_path('client_secret.json')) ?: null;
        }
        if (! $authorizedUserRaw && file_exists(base_path('authorized_user.json'))) {
            $authorizedUserRaw = file_get_contents(base_path('authorized_user.json')) ?: null;
        }

        if (! $clientSecretRaw || ! $authorizedUserRaw) {
            throw new RuntimeException(
                'Kredensial Google Sheets belum dikonfigurasi. Isi GOOGLE_CLIENT_SECRET dan GOOGLE_AUTHORIZED_USER di .env.'
            );
        }

        $clientCfg = json_decode((string) $clientSecretRaw, true);
        if (! is_array($clientCfg)) {
            throw new RuntimeException('GOOGLE_CLIENT_SECRET bukan JSON yang valid.');
        }

        $oauthCreds = $clientCfg['installed'] ?? $clientCfg['web'] ?? $clientCfg;
        $authUser = json_decode((string) $authorizedUserRaw, true);
        if (! is_array($authUser)) {
            throw new RuntimeException('GOOGLE_AUTHORIZED_USER bukan JSON yang valid.');
        }

        // Normalize gspread authorized_user.json ("token" -> "access_token")
        if (! isset($authUser['access_token']) && isset($authUser['token'])) {
            $authUser['access_token'] = $authUser['token'];
        }

        $client = new Client();
        $client->setApplicationName(config('app.name', 'Calories Tracker'));
        $client->setClientId($oauthCreds['client_id'] ?? $authUser['client_id'] ?? '');
        $client->setClientSecret($oauthCreds['client_secret'] ?? $authUser['client_secret'] ?? '');
        $client->setAccessType('offline');
        $client->setScopes([
            Sheets::SPREADSHEETS,
            Drive::DRIVE_METADATA_READONLY,
        ]);

        $refreshToken = $authUser['refresh_token'] ?? null;
        $cachedToken = Cache::get('tracker_google_access_token');

        if (is_array($cachedToken) && ! empty($cachedToken['access_token'])) {
            $client->setAccessToken($cachedToken);
        } elseif (! empty($authUser['access_token'])) {
            $client->setAccessToken($authUser);
        }

        if ($client->getAccessToken() === null || $client->isAccessTokenExpired()) {
            $refreshToken = $refreshToken ?? $client->getRefreshToken();
            if (! $refreshToken) {
                throw new RuntimeException('Access token Google tidak tersedia atau kedaluwarsa dan refresh_token kosong.');
            }
            $newToken = $client->fetchAccessTokenWithRefreshToken($refreshToken);
            if (isset($newToken['error'])) {
                throw new RuntimeException('Gagal refresh token Google: '.($newToken['error_description'] ?? $newToken['error']));
            }
            Cache::put('tracker_google_access_token', $client->getAccessToken(), now()->addMinutes(50));
        }

        return $client;
    }
}
