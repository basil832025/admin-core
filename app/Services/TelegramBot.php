<?php

namespace App\Services;

use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Throwable;

final class TelegramBot
{
    public const TEMPLATE = "{event} №{number}\n{status} · {payment}\n{items}\nРазом: {total} грн\n{url}";
    public const EVENTS = [
        'new' => 'Нове замовлення', 'paid' => 'Отримано оплату',
        'cancel' => 'Замовлення скасовано', 'status' => 'Зміна статусу',
    ];

    private function path(string $name): string
    {
        $scope = hash('sha256', config('project.name').'|'.config('database.connections.'.config('database.default').'.database'));
        return storage_path("app/private/telegram/$scope/$name");
    }

    public function settings(): array
    {
        $file = $this->path('settings');
        return is_file($file)
            ? json_decode(Crypt::decryptString(File::get($file)), true, flags: JSON_THROW_ON_ERROR)
            : ['enabled' => false, 'token' => '', 'username' => '', 'targets' => [], 'template' => self::TEMPLATE];
    }

    public function save(array $settings): void
    {
        $file = $this->path('settings');
        File::ensureDirectoryExists(dirname($file), 0700);
        File::replace($file, Crypt::encryptString(json_encode($settings, JSON_THROW_ON_ERROR)), 0600);
    }

    public function history(): array
    {
        $path = $this->path('history');
        return is_file($path) ? json_decode(File::get($path), true) ?: [] : [];
    }

    private function request(#[\SensitiveParameter] string $token, string $method, array $data = []): array
    {
        if (! preg_match('/^\d+:[A-Za-z0-9_-]{20,}$/D', $token)) {
            throw new RuntimeException('Введіть повний токен від BotFather, включно з цифрами перед двокрапкою.');
        }
        for ($i = 0; $i < 2; $i++) {
            try {
                $response = Http::withoutRedirecting()->connectTimeout(3)->timeout(6)
                    ->post("https://api.telegram.org/bot{$token}/{$method}", $data);
            } catch (Throwable) {
                throw new RuntimeException('Не вдалося підключитися до Telegram. Перевірте доступ сервера до api.telegram.org.');
            }
            if ($response->successful() && $response->json('ok') === true) {
                return $response->json('result');
            }
            $delay = (int) $response->json('parameters.retry_after', 1);
            if ($i === 0 && ($response->serverError() || $response->status() === 429) && $delay <= 2) {
                sleep(max(1, $delay));
                continue;
            }
            throw new RuntimeException(match ($response->status()) {
                401, 404 => 'Telegram відхилив токен бота.',
                403 => 'Додайте бота до групи й дозвольте йому писати.',
                409 => 'Бот уже використовує webhook або інший обробник. Введіть ID групи вручну.',
                429 => 'Ліміт Telegram. Спробуйте пізніше.',
                default => 'Помилка Telegram '.$response->status().'. Перевірте ID групи та теми.',
            });
        }
        throw new RuntimeException('Помилка Telegram.');
    }

    public function identity(#[\SensitiveParameter] string $token): string
    {
        $bot = $this->request($token, 'getMe');
        return '@'.$bot['username'].' · ID '.$bot['id'];
    }

    public function findGroup(#[\SensitiveParameter] string $token, string $command): array
    {
        foreach (array_reverse($this->request($token, 'getUpdates', ['limit' => 100, 'timeout' => 0])) as $update) {
            $m = $update['message'] ?? [];
            if (in_array($m['chat']['type'] ?? '', ['group', 'supergroup'], true)
                && explode('@', trim($m['text'] ?? ''))[0] === $command) {
                return ['chat' => (string) $m['chat']['id'], 'name' => $m['chat']['title'],
                    'topic' => ! empty($m['is_topic_message']) ? (string) $m['message_thread_id'] : null];
            }
        }
        throw new RuntimeException('Команду не знайдено. Надішліть її у групу з ботом або введіть ID вручну.');
    }

    public function send(#[\SensitiveParameter] string $token, array $target, string $text, string $event): void
    {
        $result = 'Надіслано';
        try {
            $payload = ['chat_id' => $target['chat'], 'text' => mb_substr($text, 0, 4096),
                'link_preview_options' => ['is_disabled' => true]];
            if (! empty($target['topic'])) {
                $payload['message_thread_id'] = (int) $target['topic'];
            }
            $this->request($token, 'sendMessage', $payload);
        } catch (RuntimeException $e) {
            $result = $e->getMessage();
            throw $e;
        } finally {
            try {
                $path = $this->path('history');
                File::ensureDirectoryExists(dirname($path), 0700);
                $line = now()->format('d.m H:i').' · '.$target['name'].' · '.$event.' · '.$result;
                File::replace($path, json_encode(array_slice([$line, ...$this->history()], 0, 30), JSON_THROW_ON_ERROR), 0600);
            } catch (Throwable) {
                logger()->warning('Telegram history unavailable');
            }
        }
    }
}
