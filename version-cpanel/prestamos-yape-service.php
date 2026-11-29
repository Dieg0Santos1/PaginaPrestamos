<?php
declare(strict_types=1);

final class YapeVoucherException extends RuntimeException {
    public function __construct(string $message, public int $httpStatus = 409) {
        parent::__construct($message);
    }
}

function analyzeYapeVoucher(array $config, array $proof): array {
    $apiKey = $config['openai_api_key'] ?? getenv('OPENAI_API_KEY');
    if (!is_string($apiKey) || trim($apiKey) === '' || !function_exists('curl_init')) {
        throw new YapeVoucherException('No está disponible el análisis de capturas.', 503);
    }
    if (!in_array($proof['imagen_tipo'] ?? '', ['image/jpeg','image/png','image/webp'], true)
        || !is_string($proof['imagen'] ?? null) || strlen($proof['imagen']) > 4000000) {
        throw new YapeVoucherException('La imagen no está disponible.', 400);
    }
    $fields = ['amount','sender','recipient','receipt','date','time'];
    $properties = ['is_yape'=>['type'=>'boolean']];
    foreach ($fields as $field) $properties[$field] = ['type'=>['string','null']];
    $payload = [
        'model'=>$config['openai_voucher_model'] ?? 'gpt-6.1-terra',
        'store'=>false, 'reasoning'=>['effort'=>'low'], 'max_output_tokens'=>700,
        'input'=>[['role'=>'user','content'=>[
            ['type'=>'input_text','text'=>'Lee esta captura de un posible pago por Yape. Extrae solo datos claramente visibles. amount: soles con punto decimal y dos decimales, sin S/. date: AAAA-MM-DD solo si se ve fecha completa; time: HH:MM en horario de Lima solo si se ve la hora. sender: quien envió, recipient: quien recibió, receipt: código o número de operación visible. Usa null si falta un dato o es dudoso. is_yape solo indica si parece una constancia de Yape; la imagen no demuestra que el dinero llegó ni que sea auténtica.'],
            ['type'=>'input_image','image_url'=>'data:'.$proof['imagen_tipo'].';base64,'.base64_encode($proof['imagen']),'detail'=>'high'],
        ]]],
        'text'=>['format'=>['type'=>'json_schema','name'=>'yape_voucher','strict'=>true,
            'schema'=>['type'=>'object','properties'=>$properties,'required'=>array_keys($properties),'additionalProperties'=>false]]],
    ];
    $request = curl_init('https://api.openai.com/v1/responses');
    curl_setopt_array($request, [CURLOPT_POST=>true, CURLOPT_RETURNTRANSFER=>true,
        CURLOPT_HTTPHEADER=>['Authorization: Bearer '.$apiKey,'Content-Type: application/json'],
        CURLOPT_POSTFIELDS=>json_encode($payload, JSON_THROW_ON_ERROR),
        CURLOPT_CONNECTTIMEOUT=>10, CURLOPT_TIMEOUT=>60, CURLOPT_FOLLOWLOCATION=>false]);
    $raw = curl_exec($request);
    $status = curl_getinfo($request, CURLINFO_HTTP_CODE);
    $curlNumber = curl_errno($request);
    curl_close($request);
    if (!is_string($raw) || $status !== 200) {
        $apiError = is_string($raw) ? json_decode($raw, true) : null;
        $apiCode = $apiError['error']['code'] ?? $apiError['error']['type'] ?? null;
        $apiCode = is_string($apiCode) && preg_match('/^[a-zA-Z0-9_.-]{1,60}$/D', $apiCode) ? $apiCode : null;
        $diagnostic = 'OpenAI HTTP '.$status.($apiCode ? ' · '.$apiCode : '')
            .($curlNumber ? ' · cURL '.$curlNumber : '');
        error_log('Análisis Yape: '.$diagnostic);
        throw new YapeVoucherException('La IA no pudo leer la captura ('.$diagnostic.').', 502);
    }
    $response = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
    $output = null;
    foreach ($response['output'] ?? [] as $item) {
        foreach ($item['content'] ?? [] as $content) {
            if (($content['type'] ?? '') === 'output_text') $output = $content['text'] ?? null;
        }
    }
    if (($response['status'] ?? '') !== 'completed' || !is_string($output)) {
        throw new YapeVoucherException('La IA no devolvió una lectura completa.', 502);
    }
    $analysis = json_decode($output, true, 512, JSON_THROW_ON_ERROR);
    if (!is_array($analysis) || !is_bool($analysis['is_yape'] ?? null)) {
        throw new YapeVoucherException('La lectura de la captura no fue válida.', 502);
    }
    foreach ($fields as $field) {
        if (!is_string($analysis[$field] ?? null)) $analysis[$field] = null;
        elseif (strlen($analysis[$field]) > 160) $analysis[$field] = substr($analysis[$field], 0, 160);
    }
    if ($analysis['amount'] !== null && !preg_match('/^\d{1,8}\.\d{2}$/D', $analysis['amount'])) $analysis['amount'] = null;
    if ($analysis['date'] !== null && !preg_match('/^\d{4}-\d{2}-\d{2}$/D', $analysis['date'])) $analysis['date'] = null;
    if ($analysis['time'] !== null && !preg_match('/^\d{2}:\d{2}$/D', $analysis['time'])) $analysis['time'] = null;
    return $analysis;
}

function yapeImageTimestamp(array $analysis): ?int {
    if (!is_string($analysis['date'] ?? null) || !is_string($analysis['time'] ?? null)) return null;
    $dateTime = DateTimeImmutable::createFromFormat('!Y-m-d H:i', $analysis['date'].' '.$analysis['time'], new DateTimeZone('America/Lima'));
    if (!$dateTime || $dateTime->format('Y-m-d H:i') !== $analysis['date'].' '.$analysis['time']) return null;
    return $dateTime->getTimestamp();
}

function yapeVoucherFingerprint(array $analysis): ?string {
    foreach (['recipient','amount','date','time','receipt'] as $field) {
        if (!is_string($analysis[$field] ?? null)) return null;
    }
    $receipt = strtoupper(preg_replace('/\s+/u', '', $analysis['receipt']));
    if (!preg_match('/^\d{3}$/D', $receipt) && strlen($receipt) < 6) return null;
    $normalize = static fn (string $value): string => strtolower(trim(preg_replace('/\s+/u', ' ', $value)));
    return hash('sha256', implode("\0", [
        $normalize($analysis['recipient']), $analysis['amount'], $analysis['date'],
        $analysis['time'], $normalize((string) ($analysis['sender'] ?? '')), $receipt,
    ]));
}

function yapeImageMatches(array $analysis, int $declaredCents, int $uploadedAt, string $recipientPrefix = 'Diego San'): bool {
    if (($analysis['is_yape'] ?? false) !== true || !is_string($analysis['recipient'] ?? null)
        || !is_string($analysis['amount'] ?? null) || !is_string($analysis['date'] ?? null)
        || !is_string($analysis['time'] ?? null) || !is_string($analysis['receipt'] ?? null)) return false;
    $normalize = static fn (string $value): string => strtolower(trim(preg_replace('/\s+/u', ' ', $value)));
    if (strlen($normalize($recipientPrefix)) < 8) return false;
    if (!str_starts_with($normalize($analysis['recipient']), $normalize($recipientPrefix))) return false;
    if (!preg_match('/^\d{1,8}\.\d{2}$/D', $analysis['amount'])
        || (int) str_replace('.', '', $analysis['amount']) !== $declaredCents) return false;
    if (yapeVoucherFingerprint($analysis) === null) return false;
    $paymentAt = yapeImageTimestamp($analysis);
    if ($paymentAt === null) return false;
    return $paymentAt <= $uploadedAt && $paymentAt >= $uploadedAt - 600;
}

function registerYapePayment(PDO $db, array $config, int $id, int $amount, string $date,
    string $receipt, string $sender, bool $automatic = false, ?string $voucherFingerprint = null): array {
    $today = (new DateTimeImmutable('now', new DateTimeZone('America/Lima')))->format('Y-m-d');
    $parsedDate = preg_match('/^\d{4}-\d{2}-\d{2}$/D', $date)
        ? DateTimeImmutable::createFromFormat('!Y-m-d', $date) : false;
    if ($id < 1 || $amount < 1 || $amount > 10000000000 || !$parsedDate
        || $parsedDate->format('Y-m-d') !== $date || $date < '1900-01-01' || $date > $today
        || strlen($receipt) > 80 || strlen($sender) > 160) {
        throw new YapeVoucherException('Revisa el monto, la fecha y los datos del voucher.', 400);
    }
    if ($automatic && !preg_match('/^[a-f0-9]{64}$/D', $voucherFingerprint ?? '')) {
        throw new YapeVoucherException('No se pudo identificar el comprobante para evitar duplicados.', 400);
    }
    $receipt = trim(preg_replace('/[\r\n]+/', ' ', $receipt));
    $sender = trim(preg_replace('/[\r\n]+/', ' ', $sender));
    $db->beginTransaction();
    try {
        $query = $db->prepare('SELECT dni, prestamo_id, estado FROM comprobantes_yape WHERE id=? FOR UPDATE');
        $query->execute([$id]);
        $proof = $query->fetch(PDO::FETCH_ASSOC);
        if (!$proof || $proof['estado'] !== 'pendiente') throw new YapeVoucherException('El comprobante ya fue revisado o no existe.');
        $row = $db->query('SELECT datos, revision FROM registro WHERE id=1 FOR UPDATE')->fetch(PDO::FETCH_ASSOC);
        if (!$row) throw new YapeVoucherException('No se encontró el registro de préstamos.', 503);
        $data = json_decode($row['datos'], true, 512, JSON_THROW_ON_ERROR);
        $owners = array_values(array_filter($data['friends'] ?? [],
            static fn ($friend) => ($friend['dni'] ?? '') === $proof['dni']));
        if (count($owners) !== 1) throw new YapeVoucherException('El DNI del comprobante no identifica a un solo cliente.');
        $clientBalanceBefore = 0;
        foreach ($data['loans'] ?? [] as $candidate) {
            if (($candidate['person'] ?? '') !== $owners[0]['person']) continue;
            $left = (int) ($candidate['amount'] ?? 0) * (int) ($candidate['count'] ?? 0);
            foreach ($candidate['payments'] ?? [] as $payment) $left -= (int) ($payment['amount'] ?? 0);
            $clientBalanceBefore += max(0, $left);
        }
        $loanIndex = null;
        foreach ($data['loans'] ?? [] as $index=>$loan) {
            if (($loan['id'] ?? '') === $proof['prestamo_id'] && ($loan['person'] ?? '') === $owners[0]['person']) {
                $loanIndex = $index;
                break;
            }
        }
        if ($loanIndex === null) throw new YapeVoucherException('El préstamo del comprobante ya no corresponde al cliente.');
        $loan = &$data['loans'][$loanIndex];
        $paid = 0;
        $normalizedReceipt = strtoupper(preg_replace('/\s+/', '', $receipt));
        foreach ($data['loans'] as $candidate) {
            foreach ($candidate['payments'] ?? [] as $payment) {
                if (($payment['proofId'] ?? null) === $id) throw new YapeVoucherException('Este comprobante ya tiene un abono.');
                if ($voucherFingerprint !== null && ($payment['voucherFingerprint'] ?? null) === $voucherFingerprint) {
                    throw new YapeVoucherException('Este comprobante ya tiene un abono.');
                }
                if (strlen($normalizedReceipt) >= 6
                    && strtoupper(preg_replace('/\s+/', '', (string) ($payment['voucherReference'] ?? ''))) === $normalizedReceipt) {
                    throw new YapeVoucherException('Ese número de operación ya está registrado en otro abono.');
                }
            }
        }
        foreach ($loan['payments'] ?? [] as $payment) $paid += (int) ($payment['amount'] ?? 0);
        $balance = (int) ($loan['amount'] ?? 0) * (int) ($loan['count'] ?? 0) - $paid;
        if ($balance < $amount) throw new YapeVoucherException('El monto supera el saldo pendiente del préstamo.');
        if (!empty($loan['issued']) && $date < $loan['issued']) throw new YapeVoucherException('La fecha es anterior al préstamo.', 400);
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);
        $hex = bin2hex($bytes);
        $paymentId = substr($hex, 0, 8).'-'.substr($hex, 8, 4).'-'.substr($hex, 12, 4)
            .'-'.substr($hex, 16, 4).'-'.substr($hex, 20);
        $paymentEntry = [
            'id'=>$paymentId, 'amount'=>$amount, 'date'=>$date,
            'createdAt'=>(int) round(microtime(true) * 1000),
            'proofId'=>$id, 'voucherReference'=>$receipt, 'voucherSender'=>$sender,
            'verificationMethod'=>$automatic ? 'ai_image' : 'manual_yape',
        ];
        if ($voucherFingerprint !== null) $paymentEntry['voucherFingerprint'] = $voucherFingerprint;
        $loan['payments'][] = $paymentEntry;
        $db->prepare('UPDATE registro SET datos=?, revision=revision+1 WHERE id=1')
            ->execute([json_encode($data, JSON_THROW_ON_ERROR)]);
        $status = $automatic ? 'auto_ia' : 'verificado';
        $mark = $db->prepare('UPDATE comprobantes_yape SET estado=?, revisado=NOW() WHERE id=? AND estado=\'pendiente\'');
        $mark->execute([$status, $id]);
        if ($mark->rowCount() !== 1) throw new YapeVoucherException('El comprobante cambió. Recarga la página.');
        if (!empty($config['whatsapp_auto_enabled']) && !empty($owners[0]['whatsappConsent'])) {
            $phone = preg_replace('/\D+/', '', (string) ($owners[0]['phone'] ?? ''));
            if (preg_match('/^(?:9\d{8}|519\d{8})$/', $phone)) {
                $money = static fn (int $cents): string => 'S/ '.number_format($cents / 100, 2, '.', ',');
                $message = 'Hola '.$owners[0]['person'].', registramos tu abono de '.$money($amount)
                    .' del '.$parsedDate->format('d/m/Y').' para el préstamo N.º '.($loanIndex + 1).'.';
                $pending = [];
                $paidAfter = $paid + $amount;
                for ($index = 0; $index < (int) $loan['count']; $index++) {
                    $left = max(0, (int) $loan['amount'] - max(0, $paidAfter - $index * (int) $loan['amount']));
                    if ($left > 0) $pending[] = 'Cuota N.º '.($index + 1).': '.$money($left);
                }
                $message .= $pending
                    ? "\n\nCuotas pendientes (".count($pending)."):\n".implode("\n", $pending)
                    : "\n\nNo quedan cuotas pendientes.";
                $message .= "\nSaldo pendiente de todo el préstamo: ".$money($balance - $amount).'. Gracias.';
                $enqueue = $db->prepare("INSERT IGNORE INTO whatsapp_outbox
                    (message_key, kind, loan_id, message_text) VALUES (?, 'payment', ?, ?)");
                $enqueue->execute([hash('sha256', 'payment:'.$loan['id'].':'.$paymentId), $loan['id'], $message]);
                if ($clientBalanceBefore > 0 && $clientBalanceBefore === $amount) {
                    $enqueueRenewal = $db->prepare("INSERT IGNORE INTO whatsapp_outbox
                        (message_key, kind, loan_id) VALUES (?, 'renewal', ?)");
                    $enqueueRenewal->execute([hash('sha256', 'renewal:'.$loan['id'].':'.$paymentId), $loan['id']]);
                }
            }
        }
        unset($loan);
        $db->commit();
        return ['revision'=>(int) $row['revision'] + 1, 'data'=>$data];
    } catch (Throwable $error) {
        if ($db->inTransaction()) $db->rollBack();
        throw $error;
    }
}
