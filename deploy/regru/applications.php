<?php

declare(strict_types=1);

namespace ITRoom;

function reply(int $status, array $body): void
{
    http_response_code($status);
    echo json_encode($body, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    exit;
}

function field(array $input, string $key): string
{
    $value = $input[$key] ?? null;
    return is_string($value) ? preg_replace('/^[\s\x{FEFF}]+|[\s\x{FEFF}]+$/u', '', $value) : '';
}

function invalidText(string $value, int $limit): bool
{
    $length = strlen(mb_convert_encoding($value, 'UTF-16LE', 'UTF-8')) / 2;
    return $length > $limit || preg_match('/[\p{Cc}\p{Cf}]/u', $value) === 1;
}

function validContact(string $value): bool
{
    if (preg_match('~^(?:@|(?:https?://)?t\.me/)[a-z0-9][a-z0-9_]{0,31}/?$~iD', $value)) {
        return true;
    }
    $digits = strlen(preg_replace('/[^0-9]/', '', $value));
    return $digits >= 7 && $digits <= 15 && preg_match('/^\+?[0-9\s().-]+$/uD', $value) === 1;
}

function changeApplicationState(string $directory, callable $update)
{
    if (!is_dir($directory) && !@mkdir($directory, 0700) && !is_dir($directory)) {
        throw new \RuntimeException('Cannot create application state directory.');
    }

    $lock = @fopen($directory . '/lock', 'c');
    if ($lock === false) {
        throw new \RuntimeException('Cannot open application state lock.');
    }

    $temporary = false;
    try {
        if (!flock($lock, LOCK_EX)) {
            throw new \RuntimeException('Cannot lock application state.');
        }

        $path = $directory . '/state.json';
        $previous = file_exists($path)
            ? json_decode((string) @file_get_contents($path), true, 16, JSON_THROW_ON_ERROR)
            : ['attempts' => [], 'recent' => []];
        $state = $previous;
        $result = $update($state);
        if ($state === $previous) {
            return $result;
        }

        $json = json_encode($state, JSON_THROW_ON_ERROR);
        $temporary = @tempnam($directory, 'state-');
        if ($temporary === false || dirname($temporary) !== $directory
            || @file_put_contents($temporary, $json) !== strlen($json)
            || !@rename($temporary, $path)) {
            throw new \RuntimeException('Cannot save application state.');
        }
        $temporary = false;
        return $result;
    } finally {
        if ($temporary !== false) {
            @unlink($temporary);
        }
        fclose($lock);
    }
}

function reserveApplication(string $directory, string $key, string $client): array
{
    return changeApplicationState($directory, static function (array &$state) use ($key, $client): array {
        $now = time();
        $state['attempts'] = array_values(array_filter($state['attempts'], static function (array $attempt) use ($now): bool {
            return $attempt['time'] > $now - 300;
        }));
        $state['recent'] = array_filter($state['recent'], static function (array $entry) use ($now): bool {
            return $entry['expires'] > $now;
        });
        $previous = $state['recent'][$key] ?? null;
        if ($previous['delivered'] ?? false) {
            return ['delivered' => true];
        }

        $fromClient = array_values(array_filter($state['attempts'], static function (array $attempt) use ($client): bool {
            return $attempt['client'] === $client;
        }));
        $fromEveryone = array_values(array_filter($state['attempts'], static function (array $attempt) use ($now): bool {
            return $attempt['time'] > $now - 60;
        }));
        $retryAt = max(
            $previous['expires'] ?? 0,
            count($fromClient) >= 5 ? $fromClient[0]['time'] + 300 : 0,
            count($fromEveryone) >= 20 ? $fromEveryone[0]['time'] + 60 : 0
        );
        if ($retryAt > $now) {
            return ['retry' => $retryAt - $now, 'pending' => $previous !== null];
        }

        $ticket = bin2hex(random_bytes(12));
        $state['attempts'][] = ['time' => $now, 'client' => $client];
        $state['recent'][$key] = ['expires' => $now + 15, 'delivered' => false, 'ticket' => $ticket];
        return ['ticket' => $ticket];
    });
}

function finishApplication(string $directory, string $key, string $ticket, bool $delivered): void
{
    changeApplicationState($directory, static function (array &$state) use ($key, $ticket, $delivered): void {
        if (($state['recent'][$key]['ticket'] ?? null) !== $ticket) {
            return;
        }
        if ($delivered) {
            $state['recent'][$key] = ['expires' => time() + 300, 'delivered' => true];
        } else {
            unset($state['recent'][$key]);
        }
    });
}

function deliverApplication(string $botToken, string $chatId, string $text): bool
{
    $request = curl_init('https://api.telegram.org/bot' . $botToken . '/sendMessage');
    if ($request === false) {
        return false;
    }

    curl_setopt_array($request, [
        CURLOPT_POST => true,
        CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
        CURLOPT_POSTFIELDS => json_encode([
            'chat_id' => $chatId,
            'text' => $text,
            'link_preview_options' => ['is_disabled' => true],
        ], JSON_THROW_ON_ERROR),
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_IPRESOLVE => CURL_IPRESOLVE_V6,
        CURLOPT_CONNECTTIMEOUT => 4,
        CURLOPT_TIMEOUT => 8,
    ]);
    $response = curl_exec($request);
    $status = curl_getinfo($request, CURLINFO_RESPONSE_CODE);
    $result = is_string($response) ? json_decode($response, true) : null;
    return $status >= 200 && $status < 300 && ($result['ok'] ?? false) === true;
}

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header("Content-Security-Policy: default-src 'none'; frame-ancestors 'none'");

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    header('Allow: POST');
    reply(405, ['message' => 'Используйте метод POST.']);
}

$invalidJson = ['message' => 'Отправьте данные формы в формате JSON.'];
$contentType = strtolower(trim(explode(';', $_SERVER['CONTENT_TYPE'] ?? '', 2)[0]));
if ($contentType !== 'application/json') {
    reply(400, $invalidJson);
}
$rawBody = file_get_contents('php://input', false, null, 0, 4097);
if ($rawBody === false) {
    reply(400, $invalidJson);
}
if (strlen($rawBody) > 4096) {
    reply(413, ['message' => 'Данные заявки слишком длинные.']);
}
try {
    $input = json_decode($rawBody, true, 32, JSON_THROW_ON_ERROR);
} catch (\JsonException $error) {
    reply(400, $invalidJson);
}
if (!is_array($input)) {
    reply(400, $invalidJson);
}

$groups = ['men' => 'Мужская', 'women' => 'Женская', 'children' => 'Детская'];
$formats = ['online' => 'Онлайн', 'offline' => 'Офлайн'];
$name = field($input, 'name');
$contact = field($input, 'contact');
$group = field($input, 'group');
$format = field($input, 'format');
$forChild = $group === 'children';
$errors = [];

if ($name === '') {
    $errors['name'] = $forChild ? 'Укажите имя родителя.' : 'Укажите ваше имя.';
} elseif (invalidText($name, 80) || !preg_match("/^\\p{L}[\\p{L}\\p{M}\\p{Zs}'’ʼ‐‑-]*$/uD", $name)) {
    $errors['name'] = 'Используйте буквы, пробелы, дефисы и апострофы. Максимум 80 символов.';
}
if ($contact === '') {
    $errors['contact'] = $forChild ? 'Укажите контакт родителя.' : 'Укажите телефон или Telegram.';
} elseif (invalidText($contact, 100) || !validContact($contact)) {
    $errors['contact'] = 'Введите номер телефона или Telegram в формате @имя_пользователя.';
}
if (!isset($groups[$group])) {
    $errors['group'] = 'Выберите группу.';
}
if (!isset($formats[$format])) {
    $errors['format'] = 'Выберите предпочтительный формат.';
}
if ($errors) {
    reply(400, ['message' => 'Проверьте поля формы.', 'errors' => $errors]);
}

$sendError = ['message' => 'Не удалось отправить заявку. Попробуйте ещё раз.'];
$configPath = dirname(__DIR__, 2) . '/.itroomschool-telegram.php';
$config = is_readable($configPath) ? require $configPath : [];
$botToken = trim((string) ($config['bot_token'] ?? ''));
$chatId = trim((string) ($config['chat_id'] ?? ''));
if (!preg_match('/^[0-9]+:[A-Za-z0-9_-]+$/D', $botToken) || $chatId === '') {
    reply(503, $sendError);
}

$stateDirectory = dirname(__DIR__, 2) . '/.itroomschool-application-state';
$normalizedName = mb_strtolower(preg_replace('/\p{Zs}+/u', ' ', $name), 'UTF-8');
$normalizedContact = preg_match('~^(?:@|(?:https?://)?t\.me/)([a-z0-9_]+)/?$~iD', $contact, $telegram)
    ? 'telegram:' . strtolower($telegram[1])
    : 'phone:' . preg_replace('/[^0-9]/', '', $contact);
$key = hash_hmac('sha256', json_encode([$normalizedName, $normalizedContact, $group, $format], JSON_THROW_ON_ERROR), $botToken);
$ip = @inet_pton($_SERVER['REMOTE_ADDR'] ?? '');
if ($ip !== false && strlen($ip) === 16) {
    $ipv4Mapped = substr($ip, 0, 12) === str_repeat("\0", 10) . "\xff\xff";
    $ip = $ipv4Mapped ? substr($ip, 12) : substr($ip, 0, 8);
}
$client = hash_hmac('sha256', $ip === false ? 'unknown' : $ip, $botToken);

try {
    $reservation = reserveApplication($stateDirectory, $key, $client);
} catch (\Throwable $error) {
    error_log('IT Room: could not reserve application.');
    reply(503, $sendError);
}
if ($reservation['delivered'] ?? false) {
    reply(201, ['ok' => true]);
}
if (isset($reservation['retry'])) {
    header('Retry-After: ' . $reservation['retry']);
    $message = $reservation['pending']
        ? 'Эта заявка уже отправляется. Попробуйте чуть позже.'
        : 'Слишком много заявок. Попробуйте чуть позже.';
    reply(429, ['message' => $message]);
}

$text = implode("\n", [
    'Новая заявка на курс IT Room',
    ($forChild ? 'Имя родителя' : 'Имя') . ': ' . $name,
    ($forChild ? 'Контакт родителя' : 'Контакт') . ': ' . $contact,
    'Группа: ' . $groups[$group],
    'Формат: ' . $formats[$format],
]);
$delivered = false;
try {
    $delivered = deliverApplication($botToken, $chatId, $text);
} catch (\Throwable $error) {
    error_log('IT Room: could not send application to Telegram.');
}
try {
    finishApplication($stateDirectory, $key, $reservation['ticket'], $delivered);
} catch (\Throwable $error) {
    error_log('IT Room: could not update application delivery state.');
}
if (!$delivered) {
    reply(502, $sendError);
}
reply(201, ['ok' => true]);
