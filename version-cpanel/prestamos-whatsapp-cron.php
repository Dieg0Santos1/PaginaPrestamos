<?php
declare(strict_types=1);

// Subir este archivo al directorio principal de cPanel, junto a prestamos-config.php.
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
date_default_timezone_set('America/Lima');

$configPath = __DIR__.'/prestamos-config.php';
if (!is_readable($configPath)) { fwrite(STDERR, "Falta prestamos-config.php\n"); exit(1); }
$config = require $configPath;
if (empty($config['whatsapp_auto_enabled'])) exit(0);
$apiKey = $config['wasender_api_key'] ?? '';
if (!is_string($apiKey) || $apiKey === '' || str_starts_with($apiKey, 'REEMPLAZAR')) {
    fwrite(STDERR, "Configura wasender_api_key en el archivo privado.\n");
    exit(1);
}
if (!function_exists('curl_init')) { fwrite(STDERR, "Falta la extensión PHP cURL.\n"); exit(1); }

function validPhone(string $value): ?string {
    $digits = preg_replace('/\D+/', '', $value);
    if (preg_match('/^9\d{8}$/', $digits)) return '+51'.$digits;
    if (preg_match('/^519\d{8}$/', $digits)) return '+'.$digits;
    return null;
}

function dueDate(string $first, string $frequency, int $index): string {
    $date = new DateTimeImmutable($first, new DateTimeZone('UTC'));
    if ($frequency === 'week') return $date->modify('+'.($index * 7).' days')->format('Y-m-d');
    if ($frequency === 'fortnight') return $date->modify('+'.($index * 15).' days')->format('Y-m-d');
    $day = (int) $date->format('j');
    $month = $date->modify('first day of this month')->modify('+'.$index.' months');
    return $month->setDate((int) $month->format('Y'), (int) $month->format('n'),
        min($day, (int) $month->format('t')))->format('Y-m-d');
}

function installments(object $loan): array {
    $paid = 0;
    foreach ($loan->payments ?? [] as $payment) if (($payment->kind ?? '') !== 'interest-renewal') $paid += (int) ($payment->amount ?? 0);
    $rows = [];
    for ($i = 0; $i < (int) ($loan->count ?? 0) && $i < 120; $i++) {
        $amount = (int) ($loan->amount ?? 0);
        $due = dueDate((string) $loan->first, (string) $loan->frequency, $i);
        foreach ($loan->payments ?? [] as $payment) {
            if (($payment->renewalMode ?? '') === 'weekly-extension' && $i >= $payment->extensionFrom) {
                $due = (new DateTimeImmutable($due))->modify('+7 days')->format('Y-m-d');
            }
        }
        $rows[$i] = ['date'=>$due,
            'left'=>max($amount - $paid, 0)];
        $paid = max($paid - $amount, 0);
    }
    return $rows;
}

function money(int $cents): string { return 'S/ '.number_format($cents / 100, 2, '.', ','); }

function finish(PDO $db, int $id, string $status, ?string $phone, ?string $message, ?string $error): void {
    $db->prepare("UPDATE whatsapp_outbox SET status=?, recipient=?, message_text=?, last_error=?,
        accepted_at=IF(?='accepted', NOW(), accepted_at), claimed_at=NULL WHERE id=?")
        ->execute([$status, $phone, $message, $error, $status, $id]);
}

try {
    $db = new PDO('mysql:host='.$config['host'].';dbname='.$config['database'].';charset=utf8mb4',
        $config['user'], $config['password'],
        [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES=>false]);
    $lockName = 'prestamos_wa_'.substr(hash('sha256', $config['database']), 0, 20);
    if ((int) $db->query('SELECT GET_LOCK('.$db->quote($lockName).', 0)')->fetchColumn() !== 1) exit(0);
    try {
        $db->exec("UPDATE whatsapp_outbox SET status='unknown', last_error='Proceso interrumpido; revisar antes de reenviar',
            claimed_at=NULL WHERE status='sending' AND claimed_at < NOW() - INTERVAL 10 MINUTE");
        $raw = $db->query('SELECT datos FROM registro WHERE id=1')->fetchColumn();
        if (!is_string($raw)) throw new RuntimeException('Registro ausente');
        $data = json_decode($raw, false, 512, JSON_THROW_ON_ERROR);
        $loans = [];
        foreach ($data->loans ?? [] as $loan) {
            if (is_string($loan->id ?? null)) $loans[$loan->id] = $loan;
        }
        $friends = [];
        foreach ($data->friends ?? [] as $friend) {
            if (is_string($friend->person ?? null)) $friends[$friend->person] = $friend;
        }
        $now = new DateTimeImmutable('now', new DateTimeZone('America/Lima'));
        $today = $now->format('Y-m-d');
        $hour = (int) $now->format('G');
        if ($hour >= 9 && $hour < 20) {
            $enqueue = $db->prepare("INSERT IGNORE INTO whatsapp_outbox
                (message_key, kind, loan_id, installment_index, due_date)
                VALUES (?, 'due', ?, ?, ?)");
            foreach ($loans as $loan) {
                $friend = $friends[$loan->person ?? ''] ?? null;
                if (($friend->whatsappConsent ?? false) !== true
                    || !validPhone((string) ($friend->phone ?? ''))) continue;
                foreach (installments($loan) as $index=>$part) {
                    if ($part['date'] === $today && $part['left'] > 0) {
                        $key = hash('sha256', 'due:'.$loan->id.':'.$index.':'.$today);
                        $enqueue->execute([$key, $loan->id, $index, $today]);
                    }
                }
            }
        }
        $db->beginTransaction();
        $job = $db->query("SELECT * FROM whatsapp_outbox WHERE status='pending'
            AND next_attempt_at <= NOW() ORDER BY id LIMIT 1 FOR UPDATE")->fetch(PDO::FETCH_ASSOC);
        if (!$job) { $db->commit(); exit(0); }
        $db->prepare("UPDATE whatsapp_outbox SET status='sending', attempts=attempts+1,
            claimed_at=NOW() WHERE id=?")->execute([$job['id']]);
        $db->commit();

        $mediaUrl = null;
        if ($job['kind'] === 'bot') {
            $phone = validPhone((string) ($job['recipient'] ?? ''));
            $message = trim((string) ($job['message_text'] ?? ''));
            $authorized = $phone !== null && $phone === validPhone(
                (string) ($config['whatsapp_bot_admin_phone'] ?? '+51929961290'));
            foreach ($data->friends ?? [] as $friend) {
                if (preg_match('/^\d{8}$/D', (string) ($friend->dni ?? ''))
                    && validPhone((string) ($friend->phone ?? '')) === $phone) {
                    $authorized = true;
                    break;
                }
            }
            if (!$phone || !$authorized || $message === '') {
                finish($db, (int) $job['id'], 'skipped', null, null, 'Respuesta del bot no disponible');
                exit(0);
            }
        } elseif ($job['kind'] === 'request') {
            $requestId = str_starts_with((string) $job['loan_id'], 'request:')
                ? substr((string) $job['loan_id'], 8) : '';
            $phone = (string) ($job['recipient'] ?? '');
            if (!ctype_digit($requestId) || !in_array($phone, ['+51929961290', '+51942480155'], true)) {
                finish($db, (int) $job['id'], 'failed', $phone, null, 'Aviso de solicitud inválido');
                exit(1);
            }
            $requestQuery = $db->prepare('SELECT nombre_cliente, dni, tipo, frecuencia, prestamo_id,
                monto_centimos, saldo_descontar_centimos, diferencia_centimos, deposito_medio,
                qr_imagen, qr_imagen_tipo, creado
                FROM solicitudes_prestamo WHERE id=?');
            $requestQuery->execute([$requestId]);
            $request = $requestQuery->fetch(PDO::FETCH_ASSOC);
            if (!$request) {
                finish($db, (int) $job['id'], 'skipped', $phone, null, 'La solicitud ya no existe');
                exit(0);
            }
            $name = trim(preg_replace('/[\r\n]+/', ' ', (string) $request['nombre_cliente']));
            $frequency = ['week'=>'semanal', 'month'=>'mensual'][(string) $request['frecuencia']] ?? 'no indicada';
            $message = ($request['tipo'] === 'refinanciar' ? 'Nueva solicitud de refinanciamiento' : 'Nueva solicitud de préstamo')
                ."\nCliente: ".$name."\nDNI: ".$request['dni']
                ."\nMonto solicitado: ".money((int) $request['monto_centimos'])
                ."\nPago: ".$frequency;
            if ($request['tipo'] === 'refinanciar') {
                $message .= "\nSaldo a descontar al solicitar: ".money((int) $request['saldo_descontar_centimos'])
                    ."\nDiferencia estimada: ".money((int) $request['diferencia_centimos']);
            }
            $message .= "\nDepósito solicitado por: ".strtoupper((string) $request['deposito_medio']);
            $message .= "\nRecibida: ".(new DateTimeImmutable($request['creado']))->format('d/m/Y H:i')
                ."\nRevisar en la pestaña Solicitudes del panel.";
            if (!in_array($request['deposito_medio'], ['yape', 'plin'], true)
                || !in_array($request['qr_imagen_tipo'], ['image/jpeg', 'image/png'], true)
                || !is_string($request['qr_imagen']) || strlen($request['qr_imagen']) < 1
                || strlen($request['qr_imagen']) > 2000000) {
                finish($db, (int) $job['id'], 'failed', $phone, $message, 'Código QR de solicitud inválido');
                exit(1);
            }
            $upload = curl_init('https://wasenderapi.com/api/upload');
            curl_setopt_array($upload, [CURLOPT_POST=>true, CURLOPT_RETURNTRANSFER=>true,
                CURLOPT_HTTPHEADER=>['Authorization: Bearer '.$apiKey, 'Content-Type: '.$request['qr_imagen_tipo']],
                CURLOPT_POSTFIELDS=>$request['qr_imagen'], CURLOPT_CONNECTTIMEOUT=>5, CURLOPT_TIMEOUT=>30]);
            $uploaded = curl_exec($upload);
            $uploadHttp = (int) curl_getinfo($upload, CURLINFO_RESPONSE_CODE);
            curl_close($upload);
            $uploadResult = is_string($uploaded) ? json_decode($uploaded, true) : null;
            $candidateUrl = $uploadResult['publicUrl'] ?? null;
            $host = is_string($candidateUrl) ? parse_url($candidateUrl, PHP_URL_HOST) : null;
            if ($uploadHttp < 200 || $uploadHttp >= 300 || ($uploadResult['success'] ?? false) !== true
                || !is_string($candidateUrl) || !is_string($host)
                || !str_starts_with($candidateUrl, 'https://')
                || ($host !== 'wasenderapi.com' && !str_ends_with($host, '.wasenderapi.com'))) {
                if (($uploadHttp === 0 || $uploadHttp === 429 || $uploadHttp >= 500) && (int) $job['attempts'] < 2) {
                    $db->prepare("UPDATE whatsapp_outbox SET status='pending', claimed_at=NULL,
                        next_attempt_at=DATE_ADD(NOW(), INTERVAL 60 SECOND), last_error=? WHERE id=?")
                        ->execute(['Error temporal al subir QR (HTTP '.$uploadHttp.')', $job['id']]);
                    exit(0);
                }
                finish($db, (int) $job['id'], 'failed', $phone, $message, 'No se pudo subir el QR');
                exit(1);
            }
            $mediaUrl = $candidateUrl;
        } elseif ($job['kind'] === 'access') {
            $dni = str_starts_with($job['loan_id'], 'client:') ? substr($job['loan_id'], 7) : '';
            $friend = null;
            foreach ($data->friends ?? [] as $candidate) {
                if (($candidate->dni ?? '') === $dni) { $friend = $candidate; break; }
            }
            $phone = $friend ? validPhone((string) ($friend->phone ?? '')) : null;
            $account = $db->prepare('SELECT nombre_cliente FROM cliente_accesos WHERE dni=?');
            $account->execute([$dni]);
            if (!preg_match('/^\d{8}$/D', $dni) || !$friend || !$phone
                || ($friend->whatsappConsent ?? false) !== true
                || $account->fetchColumn() !== ($friend->person ?? null)) {
                finish($db, (int) $job['id'], 'skipped', null, null, 'Acceso, permiso o teléfono no disponible');
                exit(0);
            }
            $secret = $friend->accessSecret ?? null;
            $raw = is_string($secret) && str_starts_with($secret, 'v1:')
                ? base64_decode(substr($secret, 3), true) : false;
            if (!is_string($raw) || strlen($raw) < 29) {
                finish($db, (int) $job['id'], 'failed', null, null, 'Clave de acceso no disponible');
                exit(1);
            }
            $key = hash_hkdf('sha256', (string) $config['password'], 32, 'prestamos-client-access-v1');
            $passwordClient = openssl_decrypt(substr($raw, 28), 'aes-256-gcm', $key,
                OPENSSL_RAW_DATA, substr($raw, 0, 12), substr($raw, 12, 16));
            if (!is_string($passwordClient) || $passwordClient === '') {
                finish($db, (int) $job['id'], 'failed', null, null, 'No se pudo leer la clave de acceso');
                exit(1);
            }
            $person = trim(preg_replace('/[\r\n]+/', ' ', (string) $friend->person));
            $message = 'Hola '.$person.', ya puedes consultar tus préstamos.'
                ."\nUsuario (DNI): ".$dni
                ."\nClave de acceso: ".$passwordClient
                ."\nIngresa aquí: https://prestamos.dadtvplay.com/cliente.php";
        } else {
            $loan = $loans[$job['loan_id']] ?? null;
            $friend = $loan ? ($friends[$loan->person ?? ''] ?? null) : null;
            $phone = $friend ? validPhone((string) ($friend->phone ?? '')) : null;
            if (!$loan || ($friend->whatsappConsent ?? false) !== true || !$phone) {
                finish($db, (int) $job['id'], 'skipped', null, null, 'Préstamo, permiso o teléfono no disponible');
                exit(0);
            }
            $person = trim((string) $loan->person);
            if ($job['kind'] === 'created') {
                $name = trim(str_replace('*', '', preg_replace('/[\r\n]+/', ' ', $person)));
                $principal = ($loan->type ?? '') === 'old' && is_int($loan->originalPrincipal ?? null)
                    ? $loan->originalPrincipal : (int) ($loan->principal ?? 0);
                if (isset($loan->refinance)) {
                    $previousId = (string) ($loan->refinance->fromLoanId ?? '');
                    $previousNumber = 0;
                    foreach ($data->loans ?? [] as $index=>$candidate) {
                        if (($candidate->id ?? null) === $previousId) { $previousNumber = $index + 1; break; }
                    }
                    $message = 'Hola *'.$name."*:\n"
                        .'Registramos tu refinanciamiento. Nuevo préstamo: '.money($principal).".\n"
                        .'Saldo pendiente del préstamo anterior'.($previousNumber ? ' N.º '.$previousNumber : '')
                        .' compensado: '.money((int) $loan->refinance->settled).".\n"
                        .'Importe enviado por Yape o Plin: '.money((int) $loan->refinance->disbursed).".\n"
                        .'El saldo anterior quedó cancelado mediante esta compensación; no es un pago adicional que hayas enviado.'
                        ."\nNuevo plan: ".(int) $loan->count.' cuota(s) de '.money((int) $loan->amount)
                        .'. Primera cuota: '.date('d/m/Y', strtotime((string) $loan->first)).'. Gracias.';
                } else {
                    $message = 'Hola *'.$name."*:\n"
                        .'Registramos tu préstamo de '.money($principal).' con '.(int) $loan->count
                        .' cuota(s) de '.money((int) $loan->amount).".\n"
                        .'La primera vence el '.date('d/m/Y', strtotime((string) $loan->first)).'. Gracias.';
                }
                $voucherQuery = $db->prepare('SELECT imagen, imagen_tipo, medio FROM comprobantes_desembolso WHERE prestamo_id=?');
                $voucherQuery->execute([$loan->id]);
                $voucher = $voucherQuery->fetch(PDO::FETCH_ASSOC);
                if ($voucher) {
                    if (isset($loan->refinance)) {
                        $message = str_replace('Yape o Plin', $voucher['medio'] === 'plin' ? 'Plin' : 'Yape', $message);
                    }
                    if (!in_array($voucher['imagen_tipo'], ['image/jpeg','image/png'], true)
                        || !is_string($voucher['imagen']) || strlen($voucher['imagen']) > 4000000) {
                        finish($db, (int) $job['id'], 'failed', $phone, $message, 'Imagen de desembolso inválida');
                        exit(1);
                    }
                    $upload = curl_init('https://wasenderapi.com/api/upload');
                    curl_setopt_array($upload, [CURLOPT_POST=>true, CURLOPT_RETURNTRANSFER=>true,
                        CURLOPT_HTTPHEADER=>['Authorization: Bearer '.$apiKey,
                            'Content-Type: '.$voucher['imagen_tipo']],
                        CURLOPT_POSTFIELDS=>$voucher['imagen'], CURLOPT_CONNECTTIMEOUT=>5, CURLOPT_TIMEOUT=>30]);
                    $uploaded = curl_exec($upload);
                    $uploadHttp = (int) curl_getinfo($upload, CURLINFO_RESPONSE_CODE);
                    curl_close($upload);
                    $uploadResult = is_string($uploaded) ? json_decode($uploaded, true) : null;
                    $candidateUrl = $uploadResult['publicUrl'] ?? null;
                    $host = is_string($candidateUrl) ? parse_url($candidateUrl, PHP_URL_HOST) : null;
                    if ($uploadHttp < 200 || $uploadHttp >= 300 || ($uploadResult['success'] ?? false) !== true
                        || !is_string($candidateUrl) || !is_string($host)
                        || !str_starts_with($candidateUrl, 'https://')
                        || ($host !== 'wasenderapi.com' && !str_ends_with($host, '.wasenderapi.com'))) {
                        if (($uploadHttp === 0 || $uploadHttp === 429 || $uploadHttp >= 500)
                            && (int) $job['attempts'] < 2) {
                            $db->prepare("UPDATE whatsapp_outbox SET status='pending', claimed_at=NULL,
                                next_attempt_at=DATE_ADD(NOW(), INTERVAL 60 SECOND),
                                last_error=? WHERE id=?")
                                ->execute(['Error temporal al subir el comprobante (HTTP '.$uploadHttp.')', $job['id']]);
                            exit(0);
                        }
                        finish($db, (int) $job['id'], 'failed', $phone, $message,
                            'No se pudo subir el comprobante (HTTP '.$uploadHttp.')');
                        exit(1);
                    }
                    $mediaUrl = $candidateUrl;
                }
            } elseif ($job['kind'] === 'due') {
                if ($hour < 9 || $hour >= 20) {
                    finish($db, (int) $job['id'], 'skipped', null, null, 'Fuera del horario de recordatorios');
                    exit(0);
                }
                $index = (int) $job['installment_index'];
                $part = installments($loan)[$index] ?? null;
                if (!$part || $part['date'] !== $today || $part['left'] <= 0) {
                    finish($db, (int) $job['id'], 'skipped', null, null, 'La cuota ya no está pendiente hoy');
                    exit(0);
                }
                $message = 'Hola '.$person.', hoy vence tu cuota. Saldo pendiente: '
                    .money($part['left']).'. Gracias.';
            } elseif ($job['kind'] === 'payment') {
                $message = trim((string) ($job['message_text'] ?? ''));
                if ($message === '') {
                    finish($db, (int) $job['id'], 'failed', null, null, 'Comprobante de abono vacío');
                    exit(1);
                }
            } elseif ($job['kind'] === 'renewal') {
                $clientBalance = 0;
                foreach ($loans as $candidate) {
                    if (($candidate->person ?? '') !== $person) continue;
                    $left = (int) ($candidate->amount ?? 0) * (int) ($candidate->count ?? 0);
                    foreach ($candidate->payments ?? [] as $paid) if (($paid->kind ?? '') !== 'interest-renewal') $left -= (int) ($paid->amount ?? 0);
                    $clientBalance += max(0, $left);
                }
                if ($clientBalance !== 0) {
                    finish($db, (int) $job['id'], 'skipped', null, null, 'El cliente tiene saldo pendiente');
                    exit(0);
                }
                $name = trim(str_replace('*', '', preg_replace('/[\r\n]+/', ' ', $person)));
                $message = 'Hola *'.$name.'*, ¡felicitaciones! Terminaste de pagar tus préstamos y tu saldo pendiente es S/ 0.00.'
                    ."\n\n¿Te gustaría renovar con un nuevo préstamo? Si te interesa, responde *QUIERO RENOVAR* "
                    .'y dinos cuánto necesitas. Antes de confirmarlo te compartiremos el monto de cada cuota, '
                    .'las fechas de pago y el total a devolver. Si prefieres esperar, no tienes que hacer nada. '
                    .'¡Gracias por confiar en nosotros!';
            } else {
                finish($db, (int) $job['id'], 'failed', null, null, 'Tipo de aviso inválido');
                exit(1);
            }
        }

        $payload = ['to'=>$phone, 'text'=>$message];
        if ($mediaUrl !== null) $payload['imageUrl'] = $mediaUrl;
        $handle = curl_init('https://www.wasenderapi.com/api/send-message');
        curl_setopt_array($handle, [
            CURLOPT_POST=>true,
            CURLOPT_HTTPHEADER=>['Authorization: Bearer '.$apiKey, 'Content-Type: application/json'],
            CURLOPT_POSTFIELDS=>json_encode($payload, JSON_THROW_ON_ERROR),
            CURLOPT_RETURNTRANSFER=>true,
            CURLOPT_CONNECTTIMEOUT=>5,
            CURLOPT_TIMEOUT=>20,
        ]);
        $response = curl_exec($handle);
        $http = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
        curl_close($handle);
        if ($response === false || $http === 0) {
            finish($db, (int) $job['id'], 'unknown', $phone,
                $job['kind'] === 'access' ? null : $message, 'Sin respuesta del proveedor; revisar antes de reenviar');
            exit(1);
        }
        $result = json_decode($response, true);
        if ($http >= 200 && $http < 300 && ($result['success'] ?? false) === true) {
            finish($db, (int) $job['id'], 'accepted', $phone, $job['kind'] === 'access' ? null : $message, null);
            exit(0);
        }
        if ($http === 429) {
            $retry = max(60, min(600, (int) ($result['retry_after'] ?? 60)));
            $db->prepare("UPDATE whatsapp_outbox SET status='pending', claimed_at=NULL,
                next_attempt_at=DATE_ADD(NOW(), INTERVAL ? SECOND), last_error='Límite temporal del proveedor' WHERE id=?")
                ->execute([$retry, $job['id']]);
            exit(0);
        }
        finish($db, (int) $job['id'], $http >= 500 ? 'unknown' : 'failed', $phone,
            $job['kind'] === 'access' ? null : $message,
            'Proveedor HTTP '.$http);
        exit(1);
    } finally {
        $db->query('SELECT RELEASE_LOCK('.$db->quote($lockName).')');
    }
} catch (Throwable $error) {
    if (isset($db) && $db->inTransaction()) $db->rollBack();
    error_log('Mis préstamos WhatsApp: '.get_class($error).' '.$error->getMessage());
    exit(1);
}
