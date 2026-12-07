<?php
declare(strict_types=1);

require_once __DIR__.'/prestamos-yape-service.php';

function botNormalize(string $value): string {
    $value = preg_replace('/[\x{200B}-\x{200F}\x{202A}-\x{202E}\x{2060}-\x{2069}\x{FEFF}]/u', '', $value) ?? $value;
    $value = strtr($value, ['á'=>'a', 'é'=>'e', 'í'=>'i', 'ó'=>'o', 'ú'=>'u',
        'Á'=>'a', 'É'=>'e', 'Í'=>'i', 'Ó'=>'o', 'Ú'=>'u']);
    $collapsed = preg_replace('/\s+/u', ' ', $value);
    $normalized = strtolower(trim($collapsed ?? $value));
    return preg_replace('/^[¿¡]+\s*|\s*[?!]+$/u', '', $normalized) ?? $normalized;
}

function botUnwrapMessage(array $message): array {
    for ($depth = 0; $depth < 5; $depth++) {
        $content = $message['message'] ?? [];
        $nested = null;
        foreach (['ephemeralMessage', 'viewOnceMessage', 'viewOnceMessageV2', 'documentWithCaptionMessage'] as $wrapper) {
            if (is_array($content[$wrapper]['message'] ?? null)) {
                $nested = $content[$wrapper]['message'];
                break;
            }
        }
        if ($nested === null) break;
        $message['message'] = $nested;
    }
    return $message;
}

function botMessageText(array $message): string {
    $message = botUnwrapMessage($message);
    foreach ([$message['messageBody'] ?? null, $message['message']['conversation'] ?? null,
        $message['message']['extendedTextMessage']['text'] ?? null] as $candidate) {
        if (!is_string($candidate) && !is_int($candidate)) continue;
        $text = (string) $candidate;
        if (botNormalize($text) !== '') return $text;
    }
    return '';
}

function botMoney(string $value): int {
    $value = botNormalize($value);
    // Tolerate trailing chat punctuation, without extracting numbers from ambiguous text.
    $value = preg_replace('/\s*[-–—.!?]+\s*$/u', '', $value) ?? $value;
    if (strlen($value) > 100 || !preg_match('/^(?:(?:ya\s+)?(?:pague|pago|abone|envie|mande|deposite|solicito|quiero|necesito)\s+|(?:el|mi)\s+(?:monto|pago|abono)\s+(?:es|fue|de)\s+)?(?:s\/\.?\s*)?(\d{1,8}(?:[.,]\d{1,2})?)\s*(?:sol(?:es)?|pen)?(?:\s+(?:por|con)\s+(?:yape|plin))?$/D', $value, $match)) return 0;
    $value = $match[1];
    $parts = preg_split('/[.,]/', $value);
    return (int) $parts[0] * 100 + (int) str_pad($parts[1] ?? '0', 2, '0');
}

function botChoice(string $input): ?int {
    return preg_match('/^(?:(?:el|la)\s+)?(?:(?:prestamo|opcion|numero)\s+)?([1-9]\d?)$/D', $input, $match)
        ? (int) $match[1] : null;
}

function botStartsMenu(string $input): bool {
    return in_array($input, ['prestamo', 'prestamos', 'prestamo(s)'], true);
}

function botAcceptsMessage(bool $enabled, string $step, string $input, bool $image): bool {
    // The administrator switch must not make casual messages start a session.
    return $image || botStartsMenu($input) || $step !== 'closed';
}

function botNeedsHelp(string $input): bool {
    return preg_match('/\b(?:ayuda|ayudame|me ayudas|puedes ayudarme|no entiendo|no entendi|no comprendo|no se(?: como| que)?|que hago|que debo hacer|como (?:hago|hacerlo|funciona|se hace|pago|envio|mando))\b/u', $input) === 1;
}

function botHelp(string $step, array $active, array $payload = []): string {
    if ($step === 'proof_loan' || $step === 'refi_loan') {
        return "Responde con el número del préstamo, por ejemplo «1» o «préstamo 1»:\n"
            .botLoanChoices($active)."\n\nEscribe CANCELAR para salir o MENÚ para volver al inicio.";
    }
    if ($step === 'proof_amount') {
        return 'Dime cuánto pagaste. Puedes escribir «20», «20 soles» o «pagué 20 soles». '
            .(!empty($payload['image_first']) ? 'Ya tengo tu captura; no necesitas enviarla otra vez. ' : 'Después te pediré la captura. ')
            .'Escribe CANCELAR para salir o MENÚ para volver al inicio.';
    }
    if ($step === 'request_amount') {
        return 'Dime el monto total del préstamo que deseas solicitar, por ejemplo «100 soles». Si refinancias, debe superar lo que aún debes. Escribe CANCELAR para salir o MENÚ para volver al inicio.';
    }
    if ($step === 'request_frequency') return '¿Prefieres pagar cada semana o cada mes? Responde «semanal» o «mensual». Escribe CANCELAR para salir o MENÚ para volver al inicio.';
    if ($step === 'request_medium') return '¿Dónde quieres recibir el dinero? Responde «Yape» o «Plin». Escribe CANCELAR para salir o MENÚ para volver al inicio.';
    if ($step === 'qr_image') return 'Abre Yape o Plin y busca tu QR para recibir dinero. Guarda o toma una captura del QR y adjúntala aquí como foto JPG o PNG de menos de 2 MB. Escribe CANCELAR para salir o MENÚ para volver al inicio.';
    if ($step === 'proof_image') return 'Abre el detalle del pago en Yape o Plin y toma una captura donde se vean destinatario, monto, fecha, hora y código de operación. En este chat toca adjuntar o +, elige la captura y envíala como foto JPG o PNG de hasta 4 MB. Escribe CANCELAR para salir o MENÚ para volver al inicio.';
    return "Hola. Puedo ayudarte con estas opciones:\n1. Ver préstamos\n2. Enviar comprobante de Yape o Plin\n3. Solicitar préstamo\n4. Refinanciar préstamo\n5. Cancelar\nResponde con el número o escribe lo que quieres hacer. Si no sabes cómo continuar, escribe AYUDA o NO ENTIENDO.";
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

function botProofValidationError(array $analysis, array $config, int $amount, int $uploadedAt): ?string {
    if (voucherMethod($analysis) === null) return 'La captura no corresponde a un pago de Yape o Plin.';
    $recipient = trim((string) ($config['yape_recipient_prefix'] ?? ''));
    if ($recipient === '') return 'Falta configurar el destinatario de los pagos. No se registró ningún abono.';
    $paymentAt = yapeImageTimestamp($analysis);
    if ($paymentAt === null) return 'La captura debe mostrar claramente la fecha y hora del pago.';
    if ($paymentAt > $uploadedAt) return 'La fecha u hora del comprobante es posterior al envío. Revísala.';
    if ($uploadedAt - $paymentAt > 600) return 'Pasaron más de 10 minutos desde el pago. No se aceptó la captura.';
    if (!is_string($analysis['amount'] ?? null)) return 'No se pudo leer el monto del comprobante. Envía una captura más clara.';
    if ((int) str_replace('.', '', $analysis['amount']) !== $amount) {
        return 'El monto leído no coincide con el monto que declaraste. Revisa el monto antes de enviarlo.';
    }
    if (!yapeImageMatches($analysis, $amount, $uploadedAt, $recipient)) {
        return 'El destinatario o los datos del comprobante no coinciden con la configuración de pagos. No se registró ningún abono. Revisa la captura de Yape o Plin.';
    }
    return null;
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
    try {
        $analysis = analyzeYapeVoucher($config, ['imagen'=>$file[0], 'imagen_tipo'=>$file[1]]);
        $validationError = botProofValidationError($analysis, $config, $amount, $uploadedAt);
        if ($validationError !== null) return $validationError;
    } catch (Throwable $error) {
        error_log('Comprobante WhatsApp: '.get_class($error));
        $analysis = null;
        $automaticReviewFailed = true;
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
        (string) ($config['yape_recipient_prefix'] ?? ''))) {
        try {
            registerYapePayment($db, $config, $proofId, $amount, $analysis['date'],
                $analysis['receipt'], $analysis['sender'] ?? '', true, $fingerprint,
                voucherMethod($analysis) ?? 'yape');
            return !empty($config['whatsapp_auto_enabled']) && !empty($client['whatsappConsent']) ? null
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
    $message = botUnwrapMessage($message);
    $input = botNormalize(botMessageText($message));
    $imageMessage = isset($message['message']['imageMessage']);
    if ($input === '' && !$imageMessage) return [$step, $payload, null];
    if (!$imageMessage && in_array($input, ['hola', 'buenos dias', 'buenas tardes', 'buenas noches'], true)) {
        return [$step, $payload, null];
    }
    if (!botAcceptsMessage(false, $step, $input, $imageMessage)) return [$step, $payload, null];
    $active = botActiveLoans($data, $client['person']);
    if ($input === 'cancelar' || ($step === 'menu' && $input === '5')) {
        $db->prepare('DELETE FROM whatsapp_bot_media WHERE phone=?')->execute([$client['phone']]);
        return ['closed', [], 'Atención cancelada. Escribe PRÉSTAMOS para volver a abrir el menú.'];
    }
    if (botStartsMenu($input) || ($step !== 'closed' && in_array($input, ['menu', 'inicio'], true))) {
        $db->prepare('DELETE FROM whatsapp_bot_media WHERE phone=?')->execute([$client['phone']]);
        return ['menu', [], botHelp('menu', $active)];
    }
    if (botNeedsHelp($input)) {
        return $step === 'closed' ? ['menu', [], botHelp('menu', $active)]
            : [$step, $payload, botHelp($step, $active, $payload)];
    }
    if (($step === 'menu' && $input === '1') || in_array($input, ['saldo', 'cuanto debo', 'cuanto me falta', 'mi deuda', 'mis prestamos', 'ver prestamos', 'ver mis prestamos'], true)) {
        $balances = $active ? "Estos son tus préstamos con saldo pendiente:\n".botLoanChoices($active)
            : 'No tienes préstamos con saldo pendiente.';
        return [$step, $payload, $balances."\n\nPara ver las fechas y cuotas, entra a https://prestamos.dadtvplay.com/cliente.php. Escribe MENÚ para otra operación."];
    }
    if ($imageMessage && !in_array($step, ['qr_image', 'proof_image'], true)) {
        $file = botImage($message, $config);
        if (!$file) return [$step, $payload, null];
        $uploadedAt = time();
        try {
            $analysis = analyzeYapeVoucher($config, ['imagen'=>$file[0], 'imagen_tipo'=>$file[1]]);
        } catch (Throwable $error) {
            error_log('Identificación de comprobante WhatsApp: '.get_class($error));
            return [$step, $payload, null];
        }
        if (voucherMethod($analysis) === null) {
            return [$step, $payload, null];
        }
        if (!$active) return ['closed', [], 'No tienes préstamos activos para enviar un comprobante.'];
        $save = $db->prepare('INSERT INTO whatsapp_bot_media (phone, imagen, imagen_tipo)
            VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE imagen=VALUES(imagen), imagen_tipo=VALUES(imagen_tipo), actualizado=NOW()');
        $save->execute([$client['phone'], $file[0], $file[1]]);
        return ['proof_loan', ['image_first'=>true, 'uploaded_at'=>$uploadedAt],
            "Recibí tu comprobante de ".ucfirst(voucherMethod($analysis)).". ¿Qué préstamo deseas cancelar o abonar?\n".botLoanChoices($active)."\n\nResponde con su número o escribe CANCELAR para salir."];
    }
    if ($step === 'closed') return ['closed', [], null];
    if ($step === 'menu') {
        if ($input === '4' || str_contains($input, 'refinanc') || str_contains($input, 'renovar')) {
            return $active ? ['refi_loan', [], "Te ayudo con el refinanciamiento. ¿Qué préstamo quieres renovar?\n".botLoanChoices($active)]
                : ['menu', [], 'No tienes préstamos activos para refinanciar. Puedes responder 3 para solicitar uno nuevo.'];
        }
        if ($input === '3' || str_contains($input, 'solicitar') || str_contains($input, 'nuevo prestamo')
            || str_contains($input, 'quiero un prestamo') || str_contains($input, 'necesito un prestamo')) {
            return count($active) < 2 ? ['request_amount', ['kind'=>'nuevo'], 'Claro. ¿Qué monto total deseas solicitar? Puedes escribir «100 soles».']
                : ['menu', [], 'Ya tienes dos préstamos activos. Si quieres renovar uno, responde 4.'];
        }
        if ($input === '2' || str_contains($input, 'comprobante') || str_contains($input, 'yape')
            || str_contains($input, 'plin') || str_contains($input, 'pague')
            || str_contains($input, 'pagar') || str_contains($input, 'pago')
            || str_contains($input, 'abono')) {
            return $active ? ['proof_loan', [], "Claro, te ayudo a registrar tu pago. ¿A cuál préstamo corresponde?\n".botLoanChoices($active)."\n\nResponde con su número."]
                : ['menu', [], 'No tienes préstamos activos para enviar un comprobante. Si necesitas otro préstamo, responde 3.'];
        }
        return ['menu', [], botHelp('menu', $active)];
    }
    if ($step === 'proof_loan' || $step === 'refi_loan') {
        $choice = botChoice($input);
        $selected = $choice === null ? null : ($active[$choice - 1] ?? null);
        if (!$selected) return [$step, $payload, 'No encontré ese préstamo. '.botHelp($step, $active)];
        if ($step === 'proof_loan') {
            $proofPayload = ['loan'=>$selected['id']];
            if (!empty($payload['image_first'])) {
                $proofPayload['image_first'] = true;
                $proofPayload['uploaded_at'] = $payload['uploaded_at'];
            }
            return ['proof_amount', $proofPayload, '¿Cuánto pagaste? Puedes escribir «20», «20 soles» o «pagué S/ 20».'];
        }
        return ['request_amount', ['kind'=>'refinanciar', 'loan'=>$selected['id']],
            'Saldo actual S/ '.number_format($selected['balance']/100, 2).'. ¿Cuál será el monto total del nuevo préstamo?'];
    }
    if ($step === 'proof_amount' || $step === 'request_amount') {
        if ($step === 'request_amount' && preg_match('/^(?:ya\s+)?(?:pague|pago|abone|envie|mande|deposite)\b/u', $input)) {
            return [$step, $payload, 'Parece que me hablas de un pago. Para enviar su comprobante, escribe MENÚ y luego responde 2. Si quieres un préstamo, dime el monto total que solicitas.'];
        }
        if ($step === 'proof_amount' && preg_match('/^(?:solicito|quiero|necesito)\b/u', $input)) {
            return [$step, $payload, 'Aquí necesito el monto que ya pagaste. Si deseas solicitar un préstamo, escribe MENÚ y luego responde 3.'];
        }
        $amount = botMoney($input);
        if ($amount < 1) return [$step, $payload, 'Indica un solo monto, sin sumar ni mezclar cantidades. '.botHelp($step, $active, $payload)];
        if ($step === 'request_amount' && ($payload['kind'] ?? '') === 'refinanciar') {
            foreach ($active as $loan) {
                if ($loan['id'] === ($payload['loan'] ?? '')) {
                    if ($amount <= $loan['balance']) {
                        return [$step, $payload, 'Para refinanciar, el nuevo préstamo debe superar tu saldo de S/ '
                            .number_format($loan['balance']/100, 2).'. Indica un monto mayor, por ejemplo «'
                            .number_format(($loan['balance'] + 10000)/100, 2, '.', '').' soles».'];
                    }
                    break;
                }
            }
        }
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
            return ['proof_image', $payload, 'Gracias. Ahora envíame la captura de ese pago por Yape o Plin como imagen.'];
        }
        return ['request_frequency', $payload, '¿Cómo prefieres pagar? Responde «semanal» o «mensual» (también puedes escribir 1 o 2).'];
    }
    if ($step === 'request_frequency') {
        if (!in_array($input, ['1', '2', 'semanal', 'mensual', 'cada semana', 'cada mes'], true)) {
            return [$step, $payload, 'No entendí la frecuencia. '.botHelp($step, $active)];
        }
        $payload['frequency'] = in_array($input, ['1', 'semanal', 'cada semana'], true) ? 'week' : 'month';
        return ['request_medium', $payload, '¿Quieres recibir el dinero por Yape o por Plin? Responde con el nombre (o 1 para Yape, 2 para Plin).'];
    }
    if ($step === 'request_medium') {
        if (!in_array($input, ['1', '2', 'yape', 'plin', 'por yape', 'por plin'], true)) {
            return [$step, $payload, 'No entendí dónde quieres recibir el dinero. '.botHelp($step, $active)];
        }
        $payload['medium'] = in_array($input, ['1', 'yape', 'por yape'], true) ? 'yape' : 'plin';
        $qr = $db->prepare('SELECT 1 FROM cliente_qr WHERE dni=? AND medio=?');
        $qr->execute([$client['dni'], $payload['medium']]);
        if (!$qr->fetchColumn()) return ['qr_image', $payload, 'Envía tu código QR de '.ucfirst($payload['medium']).' como imagen.'];
        return ['closed', [], botSaveRequest($db, $data, $client, $payload)];
    }
    if ($step === 'qr_image' || $step === 'proof_image') {
        if (!$imageMessage) return [$step, $payload, botHelp($step, $active)];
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
    return ['menu', [], 'Escribe PRÉSTAMOS para ver las opciones.'];
}
