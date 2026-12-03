<?php
declare(strict_types=1);

// === НАСТРОЙКИ СФЕРА БАНКА ===
$vkToken         = getenv('VK_TOKEN') ?: 'ВСТАВЬТЕ_СЮДА_ТОКЕН_СООБЩЕСТВА';
$confirmationKey = getenv('VK_CONFIRMATION') ?: 'ВСТАВЬТЕ_СТРОКУ_ПОДТВЕРЖДЕНИЯ_ИЗ_CALLBACK_API';
$groupId         = (int)(getenv('VK_GROUP_ID') ?: 243934840);
$requireMember   = false; // true — пускать только участников сообщества
$currency        = 'СФР';
$dbPath          = __DIR__ . '/bank.sqlite';

// Читаем входящий запрос от ВКонтакте
$rawInput = file_get_contents('php://input');
$data = json_decode($rawInput ?: '', true);

if (!is_array($data) || empty($data['type'])) {
    http_response_code(400);
    echo 'Bad request';
    exit;
}

// 1. Подтверждение сервера для Callback API
if ($data['type'] === 'confirmation') {
    header('Content-Type: text/plain; charset=utf-8');
    echo $confirmationKey;
    exit;
}

// 2. Все остальные события должны начинаться с ответа "ok"
if ($data['type'] !== 'message_new') {
    header('Content-Type: text/plain; charset=utf-8');
    echo 'ok';
    exit;
}

$msg = $data['object']['message'] ?? ($data['object'] ?? []);
$vkId = (int)($msg['from_id'] ?? 0);
$text = trim((string)($msg['text'] ?? ''));

if ($vkId <= 0) {
    header('Content-Type: text/plain; charset=utf-8');
    echo 'ok';
    exit;
}

// Подключаемся к SQLite
$pdo = new PDO('sqlite:' . $dbPath, null, null, [
    PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
]);
$pdo->exec('PRAGMA busy_timeout = 5000;');

$pdo->exec("
    CREATE TABLE IF NOT EXISTS users (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        vk_id INTEGER NOT NULL UNIQUE,
        full_name TEXT NOT NULL,
        card_number TEXT NOT NULL UNIQUE,
        balance TEXT NOT NULL DEFAULT '100.00',
        is_blocked INTEGER NOT NULL DEFAULT 0,
        dialog_step TEXT DEFAULT NULL,
        dialog_target TEXT DEFAULT NULL,
        created_at TEXT DEFAULT CURRENT_TIMESTAMP
    );

    CREATE TABLE IF NOT EXISTS transactions (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        from_vk_id INTEGER DEFAULT NULL,
        to_vk_id INTEGER DEFAULT NULL,
        amount TEXT NOT NULL,
        type TEXT NOT NULL,
        comment TEXT DEFAULT NULL,
        created_at TEXT DEFAULT CURRENT_TIMESTAMP
    );
");

// --- Вспомогательные функции ---

function vkApi(string $method, array $params, string $token): array
{
    $params['access_token'] = $token;
    $params['v'] = '5.199';

    $ch = curl_init('https://api.vk.com/method/' . $method);
    curl_setopt_array($ch, [
        CURLOPT_POST           => true,
        CURLOPT_POSTFIELDS     => http_build_query($params),
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => 10,
    ]);
    $res = curl_exec($ch);
    curl_close($ch);

    $decoded = json_decode((string)$res, true);
    return is_array($decoded) ? $decoded : [];
}

function sendVkMessage(int $userId, string $message, string $token, ?array $keyboard = null): void
{
    $params = [
        'user_id'   => $userId,
        'message'   => $message,
        'random_id' => random_int(1, 2147483647),
    ];
    if ($keyboard !== null) {
        $params['keyboard'] = json_encode($keyboard, JSON_UNESCAPED_UNICODE);
    }
    vkApi('messages.send', $params, $token);
}

function mainKeyboard(): array
{
    return [
        'one_time' => false,
        'buttons'  => [
            [
                ['action' => ['type' => 'text', 'label' => 'Мой счёт'], 'color' => 'primary'],
                ['action' => ['type' => 'text', 'label' => 'Перевести'], 'color' => 'positive'],
            ],
            [
                ['action' => ['type' => 'text', 'label' => 'История'], 'color' => 'secondary'],
            ],
        ],
    ];
}

function cancelKeyboard(): array
{
    return [
        'one_time' => true,
        'buttons'  => [
            [
                ['action' => ['type' => 'text', 'label' => 'Отмена'], 'color' => 'negative'],
            ],
        ],
    ];
}

function generateCardNumber(PDO $pdo): string
{
    $stmt = $pdo->prepare('SELECT id FROM users WHERE card_number = ?');
    while (true) {
        $digits = '';
        for ($i = 0; $i < 16; $i++) {
            $digits .= (string)random_int(0, 9);
        }
        $card = implode(' ', str_split($digits, 4));
        $stmt->execute([$card]);
        if (!$stmt->fetch()) {
            return $card;
        }
    }
}

function getOrCreateUser(PDO $pdo, int $vkId, string $token): array
{
    $stmt = $pdo->prepare('SELECT * FROM users WHERE vk_id = ?');
    $stmt->execute([$vkId]);
    $user = $stmt->fetch();
    if ($user) {
        return $user;
    }

    $info = vkApi('users.get', ['user_ids' => $vkId], $token);
    $first = $info['response'][0]['first_name'] ?? '';
    $last  = $info['response'][0]['last_name'] ?? '';
    $fullName = trim($first . ' ' . $last);
    if ($fullName === '') {
        $fullName = 'ID ' . $vkId;
    }

    $card = generateCardNumber($pdo);

    $pdo->beginTransaction();
    try {
        $insUser = $pdo->prepare(
            'INSERT INTO users (vk_id, full_name, card_number, balance) VALUES (?, ?, ?, ?)'
        );
        $insUser->execute([$vkId, $fullName, $card, '100.00']);

        $insTx = $pdo->prepare(
            'INSERT INTO transactions (from_vk_id, to_vk_id, amount, type, comment) VALUES (?, ?, ?, ?, ?)'
        );
        $insTx->execute([null, $vkId, '100.00', 'deposit', 'Приветственный бонус Сфера Банка']);
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }

    $stmt->execute([$vkId]);
    return $stmt->fetch();
}

function formatMoney(string $raw): string
{
    $clean = str_replace(',', '.', trim($raw));
    if (!is_numeric($clean)) {
        return '0.00';
    }
    return number_format((float)$clean, 2, '.', '');
}

function isValidAmount(string $raw): bool
{
    $clean = str_replace(',', '.', trim($raw));
    if (!preg_match('/^\d+(?:[.,]\d{1,2})?$/', trim($raw))) {
        return false;
    }
    return (float)$clean > 0.0;
}

function formatAccount(array $user, string $currency): string
{
    $status = ((int)$user['is_blocked'] === 1) ? 'Заблокирован' : 'Активен';
    $bal = formatMoney((string)$user['balance']);
    return "🏦 Сфера Банк — Ваш счёт\n"
         . "Клиент: {$user['full_name']}\n"
         . "Карта: {$user['card_number']}\n"
         . "Баланс: {$bal} {$currency}\n"
         . "Статус: {$status}";
}

function formatHistory(PDO $pdo, int $vkId, string $currency): string
{
    $stmt = $pdo->prepare(
        'SELECT * FROM transactions WHERE from_vk_id = ? OR to_vk_id = ? ORDER BY id DESC LIMIT 7'
    );
    $stmt->execute([$vkId, $vkId]);
    $rows = $stmt->fetchAll();

    if (!$rows) {
        return 'История операций пока пуста.';
    }

    $lines = ['📜 Последние операции:'];
    foreach ($rows as $r) {
        $amt = formatMoney((string)$r['amount']);
        if ($r['type'] === 'transfer') {
            if ((int)$r['from_vk_id'] === $vkId) {
                $lines[] = "• −{$amt} {$currency} → ID {$r['to_vk_id']}";
            } else {
                $lines[] = "• +{$amt} {$currency} ← ID {$r['from_vk_id']}";
            }
        } elseif ($r['type'] === 'deposit') {
            $lines[] = "• +{$amt} {$currency} (пополнение)";
        } elseif ($r['type'] === 'withdraw') {
            $lines[] = "• −{$amt} {$currency} (списание)";
        }
    }
    return implode("\n", $lines);
}

function setDialogState(PDO $pdo, int $vkId, ?string $step, ?string $target = null): void
{
    $stmt = $pdo->prepare('UPDATE users SET dialog_step = ?, dialog_target = ? WHERE vk_id = ?');
    $stmt->execute([$step, $target, $vkId]);
}

function processTransfer(PDO $pdo, int $senderVkId, string $targetRaw, string $amountRaw, string $token, string $currency): string
{
    if (!isValidAmount($amountRaw)) {
        return 'Введите корректную сумму больше нуля, например: 50 или 12.50';
    }

    $amountFloat = (float)str_replace(',', '.', trim($amountRaw));
    $amountStr = number_format($amountFloat, 2, '.', '');
    $targetDigits = preg_replace('/\D+/', '', $targetRaw) ?? '';

    $pdo->beginTransaction();
    try {
        $stmt = $pdo->prepare('SELECT * FROM users WHERE vk_id = ?');
        $stmt->execute([$senderVkId]);
        $sender = $stmt->fetch();

        if (!$sender || (int)$sender['is_blocked'] === 1) {
            $pdo->rollBack();
            return 'Ваш счёт заблокирован или не найден.';
        }

        if (strlen($targetDigits) === 16) {
            $formattedCard = implode(' ', str_split($targetDigits, 4));
            $recStmt = $pdo->prepare('SELECT * FROM users WHERE card_number = ?');
            $recStmt->execute([$formattedCard]);
        } elseif ($targetDigits !== '') {
            $recStmt = $pdo->prepare('SELECT * FROM users WHERE vk_id = ?');
            $recStmt->execute([(int)$targetDigits]);
        } else {
            $pdo->rollBack();
            return 'Укажите номер карты (16 цифр) или VK ID получателя.';
        }

        $receiver = $recStmt->fetch();
        if (!$receiver) {
            $pdo->rollBack();
            return 'Получатель не найден в базе Сфера Банка.';
        }
        if ((int)$receiver['vk_id'] === $senderVkId) {
            $pdo->rollBack();
            return 'Нельзя перевести средства самому себе.';
        }
        if ((int)$receiver['is_blocked'] === 1) {
            $pdo->rollBack();
            return 'Счёт получателя заблокирован.';
        }

        $senderBal = (float)$sender['balance'];
        $receiverBal = (float)$receiver['balance'];
        if ($senderBal + 1e-9 < $amountFloat) {
            $pdo->rollBack();
            $curBal = number_format($senderBal, 2, '.', '');
            return "Недостаточно средств. На балансе: {$curBal} {$currency}.";
        }

        $newSenderBal = number_format($senderBal - $amountFloat, 2, '.', '');
        $newReceiverBal = number_format($receiverBal + $amountFloat, 2, '.', '');

        $upd = $pdo->prepare('UPDATE users SET balance = ? WHERE vk_id = ?');
        $upd->execute([$newSenderBal, $senderVkId]);
        $upd->execute([$newReceiverBal, (int)$receiver['vk_id']]);

        $tx = $pdo->prepare(
            'INSERT INTO transactions (from_vk_id, to_vk_id, amount, type, comment) VALUES (?, ?, ?, ?, ?)'
        );
        $tx->execute([$senderVkId, (int)$receiver['vk_id'], $amountStr, 'transfer', 'Перевод через бота']);

        $pdo->commit();

        sendVkMessage(
            (int)$receiver['vk_id'],
            "💸 Вам поступил перевод: +{$amountStr} {$currency}\nОт: {$sender['full_name']} (ID {$senderVkId})",
            $token,
            mainKeyboard()
        );

        return "✅ Перевод выполнен!\n"
             . "Получатель: {$receiver['full_name']} ({$receiver['card_number']})\n"
             . "Сумма: {$amountStr} {$currency}";
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }
}

// --- Основная логика ---

if ($requireMember) {
    $memberCheck = vkApi('groups.isMember', ['group_id' => $groupId, 'user_id' => $vkId], $vkToken);
    if (empty($memberCheck['response'])) {
        sendVkMessage(
            $vkId,
            'Доступ к Сфера Банку открыт только участникам сообщества. Вступите в группу и напишите снова.',
            $vkToken
        );
        header('Content-Type: text/plain; charset=utf-8');
        echo 'ok';
        exit;
    }
}

$user = getOrCreateUser($pdo, $vkId, $vkToken);

if ((int)$user['is_blocked'] === 1) {
    sendVkMessage($vkId, 'Ваш счёт временно заблокирован.', $vkToken);
    header('Content-Type: text/plain; charset=utf-8');
    echo 'ok';
    exit;
}

$lower = mb_strtolower($text, 'UTF-8');

if ($lower === 'отмена') {
    setDialogState($pdo, $vkId, null, null);
    sendVkMessage($vkId, 'Действие отменено.', $vkToken, mainKeyboard());
    header('Content-Type: text/plain; charset=utf-8');
    echo 'ok';
    exit;
}

if ($user['dialog_step'] === 'wait_target') {
    setDialogState($pdo, $vkId, 'wait_amount', $text);
    sendVkMessage($vkId, "Введите сумму перевода в {$currency}:", $vkToken, cancelKeyboard());
    header('Content-Type: text/plain; charset=utf-8');
    echo 'ok';
    exit;
}

if ($user['dialog_step'] === 'wait_amount') {
    $target = (string)($user['dialog_target'] ?? '');
    setDialogState($pdo, $vkId, null, null);
    $result = processTransfer($pdo, $vkId, $target, $text, $vkToken, $currency);
    sendVkMessage($vkId, $result, $vkToken, mainKeyboard());
    header('Content-Type: text/plain; charset=utf-8');
    echo 'ok';
    exit;
}

if (in_array($lower, ['начать', 'старт', 'меню', 'мой счёт', 'мой счет', 'баланс'], true)) {
    sendVkMessage($vkId, formatAccount($user, $currency), $vkToken, mainKeyboard());
} elseif (in_array($lower, ['перевести', 'перевод'], true)) {
    setDialogState($pdo, $vkId, 'wait_target', null);
    sendVkMessage($vkId, 'Введите номер карты (16 цифр) или VK ID получателя:', $vkToken, cancelKeyboard());
} elseif (in_array($lower, ['история', 'выписка'], true)) {
    sendVkMessage($vkId, formatHistory($pdo, $vkId, $currency), $vkToken, mainKeyboard());
} else {
    sendVkMessage(
        $vkId,
        "Выберите действие на клавиатуре:\n• «Мой счёт» — карта и баланс\n• «Перевести» — перевод другому клиенту\n• «История» — последние операции",
        $vkToken,
        mainKeyboard()
    );
}

header('Content-Type: text/plain; charset=utf-8');
echo 'ok';
