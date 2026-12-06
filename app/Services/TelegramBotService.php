<?php

namespace App\Services;

use Illuminate\Support\Facades\Http;
use Throwable;

class TelegramBotService
{
    public function __construct(
        private readonly NutritionParserService $nutritionParser,
        private readonly GoogleSheetsTracker $tracker,
    ) {}

    public function handleUpdate(array $update): void
    {
        $message = $update['message'] ?? null;
        if (! is_array($message) || empty($message['text'])) {
            return;
        }

        $chatId = (string) ($message['chat']['id'] ?? '');
        $text = trim((string) $message['text']);

        if ($chatId === '' || $text === '' || str_starts_with($text, '/')) {
            return;
        }

        $allowedChatId = trim((string) config('services.telegram.chat_id', ''));
        if ($allowedChatId !== '' && $chatId !== $allowedChatId) {
            return;
        }

        try {
            $parsed = $this->nutritionParser->parse($text);
            $this->tracker->appendCalories($parsed['total_kalori']);

            if ($parsed['model'] === 'manual') {
                $reply = "*Data Manual Tersimpan!*\n\n• Menu: {$parsed['makanan_parsed']}\n• Kalori: {$parsed['total_kalori']} kcal";
            } else {
                $reply = "*Log OMAD Terekam!*\n\n• Menu: {$parsed['makanan_parsed']}\n• Kalori: *{$parsed['total_kalori']} kcal*";
            }

            $this->sendMessage($chatId, $reply);
        } catch (Throwable) {
            $this->sendMessage(
                $chatId,
                "Gagal membaca data dari AI OpenRouter.\n\n"
                ."Gunakan format input manual sementara:\n"
                .'`MANUAL: Nama Makanan | Kalori`'
            );
        }
    }

    public function sendMessage(string|int $chatId, string $text): void
    {
        $token = trim((string) config('services.telegram.token', ''));
        if ($token === '' || (string) $chatId === '') {
            return;
        }

        try {
            Http::timeout(5)->post("https://api.telegram.org/bot{$token}/sendMessage", [
                'chat_id' => $chatId,
                'text' => $text,
                'parse_mode' => 'Markdown',
            ]);
        } catch (Throwable) {
            // Jangan gagalkan alur utama jika Telegram lambat/error
        }
    }
}
