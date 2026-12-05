<?php
declare(strict_types=1);

require_once __DIR__.'/prestamos-yape-service.php';

function botMoney(string $value): int {
    if (!preg_match('/^\d{1,8}(?:[.,]\d{1,2})?$/D', $value)) return 0;
    $parts = preg_split('/[.,]/', $value);
    return (int) $parts[0] * 100 + (int) str_pad($parts[1] ?? '0', 2, '0');
}

function botImage(array $message, array $config): ?array {
    $media = $message['message']['imageMessage'] ?? null;
    if (!is_array($media) || !in_array($media['mimetype'] ?? '', ['image/jpeg', 'image/png'], true)
        || (int) ($media['fileLength'] ?? 0) > 4000000) return null;
    $apiKey = $config['wasender_api_key'] ?? '';
    if (!is_string($apiKey) || $apiKey === '') return null;
    $request = ['data'=>['messages'=>['key'=>['id'=>$message['key']['id']],
        'message'=>['imageMessage'=>$media]]]];
    $handle = curl_init('https://www.wasenderapi.com/api/decrypt-media');
    curl_setopt_array($handle, [CURLOPT_POST=>true, CURLOPT_RETURNTRANSFER=>true,
        CURLOPT_HTTPHEADER=>['Authorization: Bearer '.$apiKey, 'Content-Type: application/json'],
        CURLOPT_POSTFIELDS=>json_encode($request, JSON_THROW_ON_ERROR),
        CURLOPT_CONNECTTIMEOUT=>5, CURLOPT_TIMEOUT=>20]);
    $response = curl_exec($handle);
    $status = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
    curl_close($handle);
    $result = is_string($response) ? json_decode($response, true) : null;
    $url = $result['publicUrl'] ?? null;
    $host = is_string($url) ? parse_url($url, PHP_URL_HOST) : null;
    if ($status < 200 || $status >= 300 || ($result['success'] ?? false) !== true
        || !is_string($host) || parse_url($url, PHP_URL_SCHEME) !== 'https'
        || ($host !== 'wasenderapi.com' && !str_ends_with($host, '.wasenderapi.com'))) return null;
    $download = curl_init($url);
    curl_setopt_array($download, [CURLOPT_RETURNTRANSFER=>true, CURLOPT_FOLLOWLOCATION=>false,
        CURLOPT_CONNECTTIMEOUT=>5, CURLOPT_TIMEOUT=>20, CURLOPT_MAXFILESIZE=>4000000]);
    $image = curl_exec($download);
    $status = (int) curl_getinfo($download, CURLINFO_RESPONSE_CODE);
    curl_close($download);
    if (!is_string($image) || $status !== 200 || strlen($image) < 1 || strlen($image) > 4000000
        || getimagesizefromstring($image) === false) return null;
    $type = (new finfo(FILEINFO_MIME_TYPE))->buffer($image);
    return in_array($type, ['image/jpeg', 'image/png'], true) ? [$image, $type] : null;
}

function botActiveLoans(array $data, string $person): array {
    $active = [];
    foreach ($data['loans'] ?? [] as $loan) {
        if (($loan['person'] ?? '') !== $person) continue;
        $paid = 0;
        foreach ($loan['payments'] ?? [] as $payment) {
            if (($payment['kind'] ?? '') !== 'interest-renewal') $paid += (int) ($payment['amount'] ?? 0);
        }
        $balance = max(0, (int) ($loan['amount'] ?? 0) * (int) ($loan['count'] ?? 0) - $paid);
        if ($balance > 0) $active[] = ['id'=>(string) $loan['id'], 'balance'=>$balance];
    }
    return $active;
}

function botLoanChoices(array $active): string {
    $lines = [];
    foreach ($active as $index=>$loan) {
        $lines[] = ($index + 1).'. Préstamo con saldo S/ '.number_format($loan['balance']/100, 2);
    }
    return implode("\n", $lines);
}

function botSaveRequest(PDO $db, array $data, array $client, array $payload): string {
    $dni = $client['dni'];
    $kind = $payload['kind'];
    $amount = $payload['amount'];
    $active = botActiveLoans($data, $client['person']);
    if ($kind === 'nuevo' && count($active) >= 2) return 'Ya tienes dos préstamos activos. Escribe MENÚ para volver.';
    $deduction = 0;
    if ($kind === 'refinanciar') {
        foreach ($active as $loan) {
            if ($loan['id'] === $payload['loan']) $deduction = $loan['balance'];
        }
        if ($deduction < 1 || $amount <= $deduction) return 'El monto debe superar el saldo del préstamo a refinanciar. Escribe MENÚ para volver.';
    }
    $pending = $db->prepare("SELECT id FROM solicitudes_prestamo WHERE dni=? AND tipo=? AND estado='pendiente' LIMIT 1");
    $pending->execute([$dni, $kind]);
    if ($pending->fetchColumn()) return 'Ya tienes una solicitud de este tipo pendiente de revisión.';
    $qr = $db->prepare('SELECT imagen, imagen_tipo FROM cliente_qr WHERE dni=? AND medio=?');
    $qr->execute([$dni, $payload['medium']]);
    $image = $qr->fetch(PDO::FETCH_ASSOC);
    if (!$image) return 'Falta tu QR de '.ucfirst($payload['medium']).'. Envíalo como imagen para continuar.';
    $insert = $db->prepare('INSERT INTO solicitudes_prestamo
        (dni, nombre_cliente, tipo, frecuencia, prestamo_id, monto_centimos, saldo_descontar_centimos,
        diferencia_centimos, deposito_medio, qr_imagen, qr_imagen_tipo)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
    $insert->execute([$dni, $client['person'], $kind, $payload['frequency'],
        $kind === 'refinanciar' ? $payload['loan'] : null, $amount, $deduction,
        $amount - $deduction, $payload['medium'], $image['imagen'], $image['imagen_tipo']]);
    $requestId = (int) $db->lastInsertId();
    $notify = $db->prepare("INSERT IGNORE INTO whatsapp_outbox
        (message_key, kind, loan_id, recipient) VALUES (?, 'request', ?, ?)");
    foreach (['51929961290', '51942480155'] as $recipient) {
        $notify->execute([hash('sha256', 'loan-request:'.$requestId.':'.$recipient),
            'request:'.$requestId, '+'.$recipient]);
    }
    return 'Recibimos tu solicitud. La revisaremos antes de confirmar el préstamo.';
}

function botSaveProof(PDO $db, array $config, array $data, array $client,
    array $payload, array $active, array $file): ?string {
    $loanValid = false;
    foreach ($active as $loan) if ($loan['id'] === $payload['loan']) $loanValid = true;
    if (!$loanValid) return 'El préstamo ya no tiene saldo pendiente.';
    $amount = (int) $payload['amount'];
    $uploadedAt = (int) ($payload['uploaded_at'] ?? time());
    $duplicate = $db->prepare('SELECT id FROM comprobantes_yape WHERE SHA2(imagen, 256)=? LIMIT 1');
    $duplicate->execute([hash('sha256', $file[0])]);
    if ($duplicate->fetchColumn()) return 'Este comprobante ya fue enviado. Revisa su estado antes de volver a subirlo.';
    $analysis = null;
    $automaticReviewFailed = false;
    if (!empty($config['yape_auto_ia_enabled'])) {
        try {
            $analysis = analyzeYapeVoucher($config, ['imagen'=>$file[0], 'imagen_tipo'=>$file[1]]);
            $paymentAt = yapeImageTimestamp($analysis);
            if ($paymentAt === null) return 'La captura debe mostrar claramente la fecha y hora del pago.';
            if ($paymentAt > $uploadedAt) return 'La fecha u hora del comprobante es posterior al envío. Revísala.';
            if ($uploadedAt - $paymentAt > 600) return 'Pasaron más de 10 minutos desde el pago. No se aceptó la captura.';
            if (!is_string($analysis['amount'] ?? null)) return 'No se pudo leer el monto del comprobante. Envía una captura más clara.';
            if ((int) str_replace('.', '', $analysis['amount']) !== $amount) {
                return 'El monto leído no coincide con el monto que declaraste. Revisa el monto antes de enviarlo.';
            }
        } catch (Throwable $error) {
            error_log('Comprobante WhatsApp: '.get_class($error));
            $analysis = null;
            $automaticReviewFailed = true;
        }
    }
    $fingerprint = $analysis ? yapeVoucherFingerprint($analysis) : null;
    if ($fingerprint !== null) {
        foreach ($data['loans'] ?? [] as $loan) {
            foreach ($loan['payments'] ?? [] as $payment) {
                if (($payment['voucherFingerprint'] ?? null) === $fingerprint) {
                    return 'Este comprobante ya tiene un abono registrado.';
                }
            }
        }
    }
    if ($analysis && is_string($analysis['receipt'] ?? null)) {
        $receipt = voucherReferenceKey($analysis['receipt']);
        if (strlen($receipt) >= 6) {
            foreach ($data['loans'] ?? [] as $loan) {
                foreach ($loan['payments'] ?? [] as $payment) {
                    if (voucherReferenceKey((string) ($payment['voucherReference'] ?? '')) === $receipt) {
                        return 'Ese número de operación ya está registrado. No vuelvas a subir el comprobante.';
                    }
                }
            }
        }
    }
    $save = $db->prepare('INSERT INTO comprobantes_yape
        (dni, prestamo_id, monto_centimos, imagen, imagen_tipo) VALUES (?, ?, ?, ?, ?)');
    $save->execute([$client['dni'], $payload['loan'], $amount, $file[0], $file[1]]);
    $proofId = (int) $db->lastInsertId();
    if ($analysis && yapeImageMatches($analysis, $amount, $uploadedAt,
        (string) ($config['yape_recipient_prefix'] ?? 'Diego San'))) {
        try {
            registerYapePayment($db, $config, $proofId, $amount, $analysis['date'],
                $analysis['receipt'], $analysis['sender'] ?? '', true, $fingerprint,
                voucherMethod($analysis) ?? 'yape');
            return !empty($client['whatsappConsent']) ? null
                : 'Tu captura pasó la revisión automática y registramos el abono. Revisa tu saldo actualizado.';
        } catch (Throwable $error) {
            error_log('Comprobante WhatsApp: '.get_class($error));
            $automaticReviewFailed = true;
        }
    }
    return $automaticReviewFailed
        ? 'Recibimos tu captura. La revisión automática no terminó; la revisaremos manualmente.'
        : 'Recibimos tu captura. Está pendiente de revisión.';
}

function botProcess(PDO $db, array $config, array $message, array $client, string $step,
    array $payload, array $data): array {
    $body = $message['messageBody'] ?? '';
    $input = is_string($body) ? strtolower(trim($body)) : '';
    $imageMessage = isset($message['message']['imageMessage']);
    $active = botActiveLoans($data, $client['person']);
    if (in_array($input, ['hola', 'menu', 'menú', 'cancelar'], true)) {
        $db->prepare('DELETE FROM whatsapp_bot_media WHERE phone=?')->execute([$client['phone']]);
        $step = 'menu';
    }
    if ($imageMessage && !in_array($step, ['qr_image', 'proof_image'], true)) {
        if (!$active) return ['closed', [], 'No tienes préstamos activos para enviar un comprobante.'];
        $file = botImage($message, $config);
        if (!$file) return [$step, $payload, 'No pude leer la captura. Envía una imagen JPG o PNG de hasta 4 MB.'];
        $save = $db->prepare('INSERT INTO whatsapp_bot_media (phone, imagen, imagen_tipo)
            VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE imagen=VALUES(imagen), imagen_tipo=VALUES(imagen_tipo), actualizado=NOW()');
        $save->execute([$client['phone'], $file[0], $file[1]]);
        return ['proof_loan', ['image_first'=>true, 'uploaded_at'=>time()],
            "Elige el préstamo para tu comprobante:\n".botLoanChoices($active)];
    }
    if ($step === 'closed') return ['closed', [], null];
    if ($step === 'menu') {
        if ($input === '1' || str_contains($input, 'comprobante') || str_contains($input, 'yape')) {
            return $active ? ['proof_loan', [], "Elige el préstamo para tu comprobante:\n".botLoanChoices($active)]
                : ['menu', [], 'No tienes préstamos activos para enviar un comprobante.'];
        }
        if ($input === '2' || str_contains($input, 'solicitar')) {
            return count($active) < 2 ? ['request_amount', ['kind'=>'nuevo'], '¿Qué monto total solicitas? Escribe solo el número en soles.']
                : ['menu', [], 'Ya tienes dos préstamos activos.'];
        }
        if ($input === '3' || str_contains($input, 'refinanc') || str_contains($input, 'renovar')) {
            return $active ? ['refi_loan', [], "Elige el préstamo a refinanciar:\n".botLoanChoices($active)]
                : ['menu', [], 'No tienes préstamos activos para refinanciar.'];
        }
        return ['menu', [], "Hola. Responde con una opción:\n1. Enviar comprobante de Yape o Plin\n2. Solicitar préstamo\n3. Refinanciar préstamo"];
    }
    if ($step === 'proof_loan' || $step === 'refi_loan') {
        $selected = ctype_digit($input) ? ($active[(int) $input - 1] ?? null) : null;
        if (!$selected) return [$step, $payload, "Elige un número de la lista:\n".botLoanChoices($active)];
        if ($step === 'proof_loan') {
            $proofPayload = ['loan'=>$selected['id']];
            if (!empty($payload['image_first'])) {
                $proofPayload['image_first'] = true;
                $proofPayload['uploaded_at'] = $payload['uploaded_at'];
            }
            return ['proof_amount', $proofPayload, '¿Cuánto pagaste? Escribe el monto en soles.'];
        }
        return ['request_amount', ['kind'=>'refinanciar', 'loan'=>$selected['id']],
            'Saldo actual S/ '.number_format($selected['balance']/100, 2).'. ¿Cuál será el monto total del nuevo préstamo?'];
    }
    if ($step === 'proof_amount' || $step === 'request_amount') {
        $amount = botMoney($input);
        if ($amount < 1) return [$step, $payload, 'Escribe un monto válido en soles, por ejemplo 120.50.'];
        $payload['amount'] = $amount;
        if ($step === 'proof_amount') {
            if (!empty($payload['image_first'])) {
                $stored = $db->prepare('SELECT imagen, imagen_tipo FROM whatsapp_bot_media WHERE phone=?');
                $stored->execute([$client['phone']]);
                $file = $stored->fetch(PDO::FETCH_NUM);
                if (!$file) return ['closed', [], 'La captura ya no está disponible. Envía la imagen otra vez para comenzar.'];
                $reply = botSaveProof($db, $config, $data, $client, $payload, $active, $file);
                $db->prepare('DELETE FROM whatsapp_bot_media WHERE phone=?')->execute([$client['phone']]);
                return ['closed', [], $reply];
            }
            return ['proof_image', $payload, 'Ahora envía la captura de Yape o Plin como imagen.'];
        }
        return ['request_frequency', $payload, '¿Cómo pagarás? Responde 1 para semanal o 2 para mensual.'];
    }
    if ($step === 'request_frequency') {
        if (!in_array($input, ['1','2'], true)) return [$step, $payload, 'Responde 1 para semanal o 2 para mensual.'];
        $payload['frequency'] = $input === '1' ? 'week' : 'month';
        return ['request_medium', $payload, '¿Dónde recibirás el desembolso? Responde 1 para Yape o 2 para Plin.'];
    }
    if ($step === 'request_medium') {
        if (!in_array($input, ['1','2'], true)) return [$step, $payload, 'Responde 1 para Yape o 2 para Plin.'];
        $payload['medium'] = $input === '1' ? 'yape' : 'plin';
        $qr = $db->prepare('SELECT 1 FROM cliente_qr WHERE dni=? AND medio=?');
        $qr->execute([$client['dni'], $payload['medium']]);
        if (!$qr->fetchColumn()) return ['qr_image', $payload, 'Envía tu código QR de '.ucfirst($payload['medium']).' como imagen.'];
        return ['closed', [], botSaveRequest($db, $data, $client, $payload)];
    }
    if ($step === 'qr_image' || $step === 'proof_image') {
        if (!$imageMessage) return [$step, $payload, 'Envía una imagen JPG o PNG. Escribe CANCELAR para volver al menú.'];
        $file = botImage($message, $config);
        if (!$file) return [$step, $payload, 'No pude leer la imagen. Envía otra captura JPG o PNG de hasta 4 MB.'];
        if ($step === 'qr_image') {
            if (strlen($file[0]) > 2000000) return [$step, $payload, 'El código QR debe pesar menos de 2 MB.'];
            $save = $db->prepare('INSERT INTO cliente_qr (dni, medio, imagen, imagen_tipo)
                VALUES (?, ?, ?, ?) ON DUPLICATE KEY UPDATE imagen=VALUES(imagen), imagen_tipo=VALUES(imagen_tipo)');
            $save->execute([$client['dni'], $payload['medium'], $file[0], $file[1]]);
            return ['closed', [], botSaveRequest($db, $data, $client, $payload)];
        }
        return ['closed', [], botSaveProof($db, $config, $data, $client, $payload, $active, $file)];
    }
    return ['menu', [], 'Escribe HOLA para ver las opciones.'];
}
