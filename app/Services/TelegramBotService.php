<?php

namespace App\Services;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class TelegramBotService
{
    private string $token;
    private string $baseUrl;

    public function __construct()
    {
        $this->token = config('services.telegram.bot_token') ?? '';
        $this->baseUrl = "https://api.telegram.org/bot{$this->token}";
    }

    public function sendMessage(int|string $chatId, string $text, string $parseMode = 'HTML'): bool
    {
        // A Telegram outage must never break the action that triggered the message
        // (e.g. confirming a group task), so connection errors are logged, not thrown.
        try {
            $response = Http::post("{$this->baseUrl}/sendMessage", [
                'chat_id' => $chatId,
                'text' => $text,
                'parse_mode' => $parseMode,
            ]);
        } catch (ConnectionException $e) {
            Log::warning('Telegram sendMessage connection failed', [
                'chat_id' => $chatId,
                'error' => $this->token !== '' ? str_replace($this->token, '***', $e->getMessage()) : $e->getMessage(),
            ]);
            return false;
        }

        if (!$response->successful()) {
            Log::error('Telegram sendMessage failed', [
                'chat_id' => $chatId,
                'status' => $response->status(),
                'body' => $response->body(),
            ]);
            return false;
        }

        return true;
    }

    public function setWebhook(string $url, ?string $secretToken = null): array
    {
        $params = ['url' => $url];

        if ($secretToken) {
            $params['secret_token'] = $secretToken;
        }

        $response = Http::post("{$this->baseUrl}/setWebhook", $params);

        return $response->json();
    }

    public function deleteWebhook(): array
    {
        $response = Http::post("{$this->baseUrl}/deleteWebhook");

        return $response->json();
    }

    public function getMe(): array
    {
        $response = Http::post("{$this->baseUrl}/getMe");

        return $response->json();
    }
}
