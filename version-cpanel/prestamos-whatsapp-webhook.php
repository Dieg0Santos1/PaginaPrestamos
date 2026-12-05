<?php
declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    exit('{"error":"method"}');
}

$configPath = dirname(__DIR__, 2).'/prestamos-config.php';
$config = is_readable($configPath) ? require $configPath : [];
$secret = $config['wasender_webhook_secret'] ?? '';
$signature = $_SERVER['HTTP_X_WEBHOOK_SIGNATURE'] ?? '';
if (!is_string($secret) || strlen($secret) < 16 || !is_string($signature)
    || !hash_equals($secret, $signature)) {
    http_response_code(403);
    exit('{"error":"signature"}');
}

$raw = file_get_contents('php://input', false, null, 0, 65537);
if (!is_string($raw) || strlen($raw) > 65536) {
    http_response_code(413);
    exit('{"error":"size"}');
}
$event = json_decode($raw, true);
$eventType = is_array($event) ? ($event['event'] ?? '') : '';
if (!in_array($eventType, ['messages.received', 'messages.upsert', 'message.sent'], true)) {
    exit('{"received":true}');
}
$message = $eventType === 'message.sent'
    ? ['key'=>$event['data']['key'] ?? [],
        'messageBody'=>$event['data']['message']['conversation'] ?? $event['data']['text'] ?? '']
    : ($event['data']['messages'] ?? null);
if ($eventType === 'message.sent' && ($event['data']['success'] ?? false) !== true) {
    exit('{"received":true}');
}
if (is_array($message) && array_is_list($message)) {
    $message = count($message) === 1 ? $message[0] : null;
}
if (!is_array($message)) {
    exit('{"received":true}');
}
$fromMe = !empty($message['key']['fromMe']);
if (($eventType === 'messages.received' && $fromMe)
    || ($eventType === 'message.sent' && !$fromMe)) exit('{"received":true}');
$outgoing = $fromMe && $eventType !== 'messages.received';
$body = $message['messageBody'] ?? $message['message']['conversation']
    ?? $message['message']['extendedTextMessage']['text'] ?? '';
$command = is_string($body) ? strtolower(trim($body)) : '';
$adminDigits = preg_replace('/\D+/', '', (string) ($config['whatsapp_bot_admin_phone'] ?? '+51929961290'));
$adminPhone = preg_match('/^(?:51)?9\d{8}$/D', $adminDigits)
    ? '+'.(strlen($adminDigits) === 9 ? '51'.$adminDigits : $adminDigits) : null;
if ($outgoing && !in_array($command, ['bot on', 'bot off'], true)) {
    exit('{"received":true}');
}
$id = $message['key']['id'] ?? null;
$sender = $message['key']['cleanedSenderPn'] ?? $message['key']['senderPn'] ?? null;
$sender = is_string($sender) ? explode('@', $sender, 2)[0] : null;
$digits = $outgoing ? $adminDigits
    : (is_string($sender) ? preg_replace('/\D+/', '', $sender) : '');
if (!is_string($id) || $id === '' || strlen($id) > 187
    || !preg_match('/^(?:51)?9\d{8}$/D', $digits)) {
    exit('{"received":true}');
}
$phone = '+'.(strlen($digits) === 9 ? '51'.$digits : $digits);
require_once __DIR__.'/prestamos-whatsapp-bot.php';

try {
    $db = new PDO('mysql:host='.$config['host'].';dbname='.$config['database'].';charset=utf8mb4',
        $config['user'], $config['password'],
        [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES=>false]);
    $db->beginTransaction();
    $key = hash('sha256', 'bot:'.$id);
    if ($phone === $adminPhone && in_array($command, ['bot on', 'bot off'], true)) {
        $control = $db->query('SELECT enabled FROM whatsapp_bot_control WHERE id=1 FOR UPDATE');
        if ($control->fetchColumn() === false) throw new RuntimeException('Falta el estado del bot');
        $seen = $db->prepare('SELECT id FROM whatsapp_outbox WHERE message_key=?');
        $seen->execute([$key]);
        if (!$seen->fetchColumn()) {
            $enabled = $command === 'bot on' ? 1 : 0;
            $db->prepare('UPDATE whatsapp_bot_control SET enabled=? WHERE id=1')->execute([$enabled]);
            $reply = $enabled ? 'Bot de préstamos activado.' : 'Bot de préstamos desactivado.';
            $enqueue = $db->prepare("INSERT INTO whatsapp_outbox
                (message_key, kind, loan_id, recipient, message_text)
                VALUES (?, 'bot', ?, ?, ?)");
            $enqueue->execute([$key, 'bot:'.$id, $phone, $reply]);
        }
        $db->commit();
        exit('{"received":true}');
    }
    $enabled = (int) $db->query('SELECT enabled FROM whatsapp_bot_control WHERE id=1')->fetchColumn();
    if ($enabled !== 1 && !isset($message['message']['imageMessage'])) {
        $existing = $db->prepare('SELECT step FROM whatsapp_bot_sessions WHERE phone=?');
        $existing->execute([$phone]);
        $currentStep = $existing->fetchColumn();
        if (!in_array($currentStep, ['proof_loan', 'proof_amount', 'proof_image'], true)) {
            $db->commit();
            exit('{"received":true}');
        }
    }
    $row = $db->query('SELECT datos FROM registro WHERE id=1 FOR UPDATE')->fetch(PDO::FETCH_ASSOC);
    $data = json_decode($row['datos'] ?? '{}', true, 512, JSON_THROW_ON_ERROR);
    $client = null;
    foreach ($data['friends'] ?? [] as $friend) {
        $known = preg_replace('/\D+/', '', (string) ($friend['phone'] ?? ''));
        if ($known === $digits || (strlen($known) === 9 && '51'.$known === $digits)
            || (strlen($digits) === 9 && '51'.$digits === $known)) {
            if ($client !== null) {
                $db->commit();
                exit('{"received":true}');
            }
            $client = $friend;
            $client['phone'] = $phone;
        }
    }
    if ($client === null || !preg_match('/^\d{8}$/D', (string) ($client['dni'] ?? ''))) {
        $db->commit();
        exit('{"received":true}');
    }
    $db->prepare("INSERT IGNORE INTO whatsapp_bot_sessions (phone, step, payload)
        VALUES (?, 'menu', '{}')")->execute([$phone]);
    $session = $db->prepare('SELECT step, payload, updated_at FROM whatsapp_bot_sessions WHERE phone=? FOR UPDATE');
    $session->execute([$phone]);
    $state = $session->fetch(PDO::FETCH_ASSOC);
    $seen = $db->prepare('SELECT id FROM whatsapp_outbox WHERE message_key=?');
    $seen->execute([$key]);
    if ($seen->fetchColumn()) {
        $db->commit();
        exit('{"received":true}');
    }
    $expired = strtotime((string) $state['updated_at']) < time() - 3600;
    if ($expired) $db->prepare('DELETE FROM whatsapp_bot_media WHERE phone=?')->execute([$phone]);
    $step = $expired && $state['step'] !== 'closed' ? 'menu' : (string) $state['step'];
    $payload = $expired ? [] : json_decode($state['payload'], true, 512, JSON_THROW_ON_ERROR);
    if ($enabled !== 1 && isset($message['message']['imageMessage'])
        && !in_array($step, ['proof_loan', 'proof_amount', 'proof_image'], true)) {
        $step = 'menu';
        $payload = [];
    }
    [$nextStep, $nextPayload, $reply] = botProcess($db, $config, $message, $client,
        $step, $payload, $data);
    $saveState = $db->prepare('UPDATE whatsapp_bot_sessions SET step=?, payload=?, updated_at=NOW() WHERE phone=?');
    $saveState->execute([$nextStep, json_encode($nextPayload, JSON_THROW_ON_ERROR), $phone]);
    $enqueue = $db->prepare("INSERT IGNORE INTO whatsapp_outbox
        (message_key, kind, loan_id, recipient, message_text, status)
        VALUES (?, 'bot', ?, ?, ?, ?)");
    $enqueue->execute([$key, 'bot:'.$id, $phone, $reply,
        $reply === null ? 'skipped' : 'pending']);
    $db->commit();
    echo '{"received":true}';
} catch (Throwable $error) {
    if (isset($db) && $db->inTransaction()) $db->rollBack();
    error_log('WhatsApp bot: '.get_class($error));
    http_response_code(503);
    echo '{"error":"unavailable"}';
}
