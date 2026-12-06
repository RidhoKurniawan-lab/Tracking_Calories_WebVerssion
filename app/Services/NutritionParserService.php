<?php

namespace App\Services;

use Illuminate\Support\Facades\Http;
use RuntimeException;

class NutritionParserService
{
    /**
     * Fallback models matching bot.py FREE_OPENROUTER_MODELS.
     */
    private const FREE_OPENROUTER_MODELS = [
        'openrouter/free',
        'google/gemma-2-9b-it:free',
        'qwen/qwen-2.5-72b-instruct:free',
        'meta-llama/llama-3-8b-instruct:free',
    ];

    /**
     * Parse natural-language food input into food summary and total calories (mirrors bot.py).
     *
     * @return array{makanan_parsed: string, total_kalori: int, model: string}
     */
    public function parse(string $userInput): array
    {
        $trimmed = trim($userInput);
        if ($trimmed === '') {
            throw new RuntimeException('Deskripsi makanan tidak boleh kosong.');
        }

        // Support bot.py manual format: "MANUAL: Nama Makanan | Kalori"
        if (str_starts_with(strtoupper($trimmed), 'MANUAL:')) {
            $parts = explode(':', $trimmed, 2);
            $items = array_map('trim', explode('|', $parts[1] ?? ''));
            if (count($items) >= 2 && is_numeric($items[1])) {
                return [
                    'makanan_parsed' => $items[0] !== '' ? $items[0] : $trimmed,
                    'total_kalori' => max(0, (int) round((float) $items[1])),
                    'model' => 'manual',
                ];
            }
            throw new RuntimeException('Format manual salah. Gunakan: MANUAL: Nama Makanan | Kalori');
        }

        $apiKey = (string) config('services.openrouter.key', '');
        if ($apiKey === '') {
            throw new RuntimeException('OPENROUTER_API_KEY belum dikonfigurasi di .env.');
        }

        $systemInstruction = 'Kamu adalah asisten pengenal gizi nutrisi makanan. '
            .'Tugasmu adalah menganalisis makanan dan mengembalikan hasilnya HANYA dalam format JSON murni '
            .'tanpa kata-kata pengantar, tanpa teks penjelas, dan tanpa tanda markdown seperti ```json.';

        $userPrompt = "Hitung perkiraan total nutrisi dari porsi makanan berikut: {$trimmed}\n\n"
            ."Kembalikan persis dengan struktur JSON seperti berikut:\n"
            ."{\n"
            ."  \"makanan_parsed\": \"Ringkasan nama makanan\",\n"
            ."  \"total_kalori\": 1000\n"
            .'}';

        foreach (self::FREE_OPENROUTER_MODELS as $modelName) {
            try {
                $response = Http::timeout(25)
                    ->withToken($apiKey)
                    ->post('https://openrouter.ai/api/v1/chat/completions', [
                        'model' => $modelName,
                        'messages' => [
                            ['role' => 'system', 'content' => $systemInstruction],
                            ['role' => 'user', 'content' => $userPrompt],
                        ],
                        'temperature' => 0.1,
                    ]);

                if (! $response->successful()) {
                    continue;
                }

                $rawText = trim((string) ($response->json('choices.0.message.content') ?? ''));
                if ($rawText === '') {
                    continue;
                }

                if (preg_match('/\{.*\}/s', $rawText, $matches)) {
                    $rawText = $matches[0];
                }

                $data = json_decode($rawText, true);
                if (! is_array($data)) {
                    continue;
                }

                $makanan = trim((string) ($data['makanan_parsed'] ?? $trimmed));
                $kalori = max(0, (int) round((float) ($data['total_kalori'] ?? 0)));

                return [
                    'makanan_parsed' => $makanan !== '' ? $makanan : $trimmed,
                    'total_kalori' => $kalori,
                    'model' => $modelName,
                ];
            } catch (\Throwable) {
                continue;
            }
        }

        throw new RuntimeException('Seluruh model gratisan OpenRouter sedang tidak tersedia.');
    }
}
