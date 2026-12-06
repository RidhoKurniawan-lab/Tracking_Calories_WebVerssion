<?php

namespace App\Console\Commands;

use App\Services\TelegramBotService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Http;
use Throwable;

class TelegramPollCommand extends Command
{
    protected $signature = 'telegram:poll {--once : Jalankan satu siklus polling lalu berhenti}';

    protected $description = 'Polling pesan masuk Telegram untuk mencatat kalori makanan ke tab IN';

    public function handle(TelegramBotService $bot): int
    {
        $token = trim((string) config('services.telegram.token', ''));
        if ($token === '') {
            $this->error('TELEGRAM_TOKEN belum diisi di .env.');

            return self::FAILURE;
        }

        $this->info('Memulai polling Telegram untuk log makanan...');
        $offset = 0;

        do {
            try {
                $response = Http::timeout(35)->get("https://api.telegram.org/bot{$token}/getUpdates", [
                    'offset' => $offset,
                    'timeout' => 25,
                    'allowed_updates' => ['message'],
                ]);

                if ($response->successful()) {
                    $updates = $response->json('result') ?? [];
                    foreach ($updates as $update) {
                        $offset = max($offset, ((int) ($update['update_id'] ?? 0)) + 1);
                        $bot->handleUpdate($update);
                    }
                }
            } catch (Throwable $e) {
                $this->warn('Polling error: '.$e->getMessage());
                sleep(2);
            }
        } while (! $this->option('once'));

        return self::SUCCESS;
    }
}
