<?php

namespace Tests\Feature;

use App\Services\GoogleSheetsTracker;
use App\Services\NutritionParserService;
use Illuminate\Support\Facades\Http;
use Mockery;
use Tests\TestCase;

class TrackerTest extends TestCase
{
    public function test_number_and_distance_normalization(): void
    {
        $this->assertSame(8500, GoogleSheetsTracker::normalizeSteps("0\n8500"));
        $this->assertSame(6.25, GoogleSheetsTracker::normalizeDistanceKm('6,25'));
        $this->assertSame(4.52, GoogleSheetsTracker::normalizeDistanceKm(4520));
        $this->assertSame(0.0, GoogleSheetsTracker::normalizeDistanceKm('invalid'));
    }

    public function test_workout_webhook_requires_valid_api_key(): void
    {
        config(['tracker.shortcut_secret_key' => 'secret-123']);

        $this->postJson('/api/workout', ['Steps' => 5000, 'Distance' => 3.5])
            ->assertStatus(401);

        $this->postJson('/workout', ['Steps' => 5000, 'Distance' => 3.5], ['X-API-Key' => 'wrong'])
            ->assertStatus(401);
    }

    public function test_workout_webhook_upserts_via_tracker_service(): void
    {
        config(['tracker.shortcut_secret_key' => 'secret-123']);

        $mock = Mockery::mock(GoogleSheetsTracker::class);
        $mock->shouldReceive('upsertWorkout')
            ->once()
            ->with('8200', '5.8', null)
            ->andReturn([
                'status' => 'inserted',
                'tanggal' => '2026-12-06 14:45',
                'steps' => 8200,
                'distance_km' => 5.8,
            ]);

        $this->app->instance(GoogleSheetsTracker::class, $mock);

        $this->postJson('/api/workout', [
            'Steps' => '8200',
            'Distance' => '5.8',
        ], [
            'X-API-Key' => 'secret-123',
        ])->assertOk()->assertJson([
            'status' => 'inserted',
            'steps' => 8200,
            'distance_km' => 5.8,
        ]);
    }

    public function test_dashboard_renders_with_tracker_data(): void
    {
        $mock = Mockery::mock(GoogleSheetsTracker::class);
        $mock->shouldReceive('getDashboardData')
            ->once()
            ->with(false)
            ->andReturn([
                'spreadsheet_name' => 'OMAD_Tracker',
                'today' => [
                    'date' => '2026-12-06',
                    'calories_in' => 1400,
                    'steps' => 8200,
                    'distance_km' => 5.8,
                ],
                'avg_7d' => [
                    'calories_in' => 1400,
                    'steps' => 8200,
                    'distance_km' => 5.8,
                    'days' => 1,
                ],
                'daily_summary' => [],
                'in_logs' => [],
                'out_logs' => [],
                'fetched_at' => '2026-12-06 14:45:00',
            ]);

        $this->app->instance(GoogleSheetsTracker::class, $mock);

        $this->get('/')->assertOk();
    }

    public function test_nutrition_parser_parses_openrouter_json_and_manual_format(): void
    {
        $parser = new NutritionParserService();

        $manual = $parser->parse('MANUAL: Nasi Ayam | 750');
        $this->assertSame(750, $manual['total_kalori']);
        $this->assertSame('Nasi Ayam', $manual['makanan_parsed']);

        config(['services.openrouter.key' => 'or-test-key']);
        Http::fake([
            'https://openrouter.ai/api/v1/chat/completions' => Http::response([
                'choices' => [[
                    'message' => [
                        'content' => "```json\n{\"makanan_parsed\":\"Nasi + Dada Ayam + Telur\",\"total_kalori\":680}\n```",
                    ],
                ]],
            ], 200),
        ]);

        $ai = $parser->parse('nasi putih 200g, dada ayam 150g, 2 telur');
        $this->assertSame(680, $ai['total_kalori']);
        $this->assertSame('Nasi + Dada Ayam + Telur', $ai['makanan_parsed']);
    }

    public function test_food_ai_endpoint_saves_parsed_calories_to_sheet(): void
    {
        config(['tracker.shortcut_secret_key' => 'secret-123']);

        $parserMock = Mockery::mock(NutritionParserService::class);
        $parserMock->shouldReceive('parse')
            ->once()
            ->with('nasi putih 200g, dada ayam 150g')
            ->andReturn([
                'makanan_parsed' => 'Nasi + Dada Ayam',
                'total_kalori' => 540,
                'model' => 'openrouter/free',
            ]);
        $this->app->instance(NutritionParserService::class, $parserMock);

        $sheetMock = Mockery::mock(GoogleSheetsTracker::class);
        $sheetMock->shouldReceive('appendCalories')
            ->once()
            ->with(540, null)
            ->andReturn([
                'status' => 'inserted',
                'timestamp' => '2026-12-06 15:23',
                'calories' => 540,
            ]);
        $this->app->instance(GoogleSheetsTracker::class, $sheetMock);

        $this->postJson('/api/calories/ai', [
            'description' => 'nasi putih 200g, dada ayam 150g',
        ], [
            'X-API-Key' => 'secret-123',
        ])->assertOk()->assertJson([
            'status' => 'inserted',
            'total_kalori' => 540,
            'makanan_parsed' => 'Nasi + Dada Ayam',
        ]);
    }

    public function test_workout_webhook_sends_telegram_notification_and_ignores_failures(): void
    {
        config([
            'tracker.shortcut_secret_key' => 'secret-123',
            'services.telegram.token' => 'bot-token-123',
            'services.telegram.chat_id' => '999888',
        ]);

        Http::fake([
            'https://api.telegram.org/*' => Http::response(['ok' => false], 500),
        ]);

        $mock = Mockery::mock(GoogleSheetsTracker::class);
        $mock->shouldReceive('upsertWorkout')
            ->once()
            ->andReturn([
                'status' => 'updated',
                'tanggal' => '2026-12-06 15:47',
                'steps' => 9100,
                'distance_km' => 6.4,
            ]);
        $this->app->instance(GoogleSheetsTracker::class, $mock);

        $this->postJson('/workout', [
            'Steps' => 9100,
            'Distance' => 6.4,
        ], [
            'X-API-Key' => 'secret-123',
        ])->assertOk()->assertJson([
            'status' => 'updated',
            'steps' => 9100,
            'distance_km' => 6.4,
        ]);

        Http::assertSent(fn ($request) => $request->url() === 'https://api.telegram.org/botbot-token-123/sendMessage'
            && $request['chat_id'] === '999888'
            && str_contains($request['text'], 'Diperbarui')
            && str_contains($request['text'], '9100'));
    }

    public function test_telegram_webhook_parses_food_and_logs_calories(): void
    {
        config([
            'services.telegram.token' => 'bot-token-123',
            'services.telegram.chat_id' => '999888',
        ]);

        Http::fake([
            'https://api.telegram.org/*' => Http::response(['ok' => true], 200),
        ]);

        $parserMock = Mockery::mock(NutritionParserService::class);
        $parserMock->shouldReceive('parse')
            ->once()
            ->with('2 telur rebus dan dada ayam')
            ->andReturn([
                'makanan_parsed' => '2 Telur Rebus + Dada Ayam',
                'total_kalori' => 420,
                'model' => 'openrouter/free',
            ]);
        $this->app->instance(NutritionParserService::class, $parserMock);

        $sheetMock = Mockery::mock(GoogleSheetsTracker::class);
        $sheetMock->shouldReceive('appendCalories')
            ->once()
            ->with(420)
            ->andReturn([
                'status' => 'inserted',
                'timestamp' => '2026-12-06 16:08',
                'calories' => 420,
            ]);
        $this->app->instance(GoogleSheetsTracker::class, $sheetMock);

        $this->postJson('/api/telegram/webhook', [
            'message' => [
                'chat' => ['id' => 999888],
                'text' => '2 telur rebus dan dada ayam',
            ],
        ])->assertOk()->assertJson(['ok' => true]);

        Http::assertSent(fn ($request) => $request->url() === 'https://api.telegram.org/botbot-token-123/sendMessage'
            && $request['chat_id'] === '999888'
            && str_contains($request['text'], '420 kcal'));
    }
}
