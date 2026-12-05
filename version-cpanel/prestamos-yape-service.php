<?php
declare(strict_types=1);

final class YapeVoucherException extends RuntimeException {
    public function __construct(string $message, public int $httpStatus = 409) {
        parent::__construct($message);
    }
}

function voucherAppliedPaid(array $loan): int {
    $paid = 0;
    foreach ($loan['payments'] ?? [] as $payment) {
        if (($payment['kind'] ?? '') !== 'interest-renewal') $paid += (int) $payment['amount'];
    }
    return $paid;
}

function voucherWeeklyExtension(array $loan): bool {
    return ($loan['frequency'] ?? '') === 'week' && ($loan['count'] ?? 0) > 1;
}

function voucherInstallmentDate(array $loan, int $index): string {
    $date = new DateTimeImmutable($loan['first']);
    if ($loan['frequency'] === 'week' || $loan['frequency'] === 'fortnight') {
        $date = $date->modify('+'.($index * ($loan['frequency'] === 'week' ? 7 : 15)).' days');
    } else {
        $month = $date->modify('first day of this month')->modify('+'.$index.' months');
        $date = $month->setDate((int) $month->format('Y'), (int) $month->format('n'), min((int) $date->format('j'), (int) $month->format('t')));
    }
    foreach ($loan['payments'] ?? [] as $payment) {
        if (($payment['renewalMode'] ?? '') === 'weekly-extension' && $index >= $payment['extensionFrom']) $date = $date->modify('+7 days');
    }
    return $date->format('Y-m-d');
}

function voucherRenewalBaseDate(array $loan): string {
    return voucherWeeklyExtension($loan)
        ? voucherInstallmentDate($loan, intdiv(voucherAppliedPaid($loan), $loan['amount'])) : $loan['first'];
}

function voucherRenewalInterest(array $loan): ?int {
    $capital = ($loan['type'] ?? '') === 'old' ? ($loan['originalPrincipal'] ?? null) : ($loan['principal'] ?? null);
    if (!in_array($loan['type'] ?? '', ['new', 'old'], true)
        || !in_array($loan['frequency'] ?? '', ['week', 'month'], true) || !is_int($loan['count'] ?? null) || $loan['count'] < 1
        || ($loan['count'] !== 1 && !voucherWeeklyExtension($loan))
        || !is_int($capital) || $capital < 1 || !is_int($loan['amount'] ?? null) || $loan['amount'] < 1
        || $loan['amount'] * $loan['count'] <= $capital) return null;
    if (voucherWeeklyExtension($loan)) {
        $paid = voucherAppliedPaid($loan);
        if ($paid >= $loan['amount'] * $loan['count'] || $paid % $loan['amount'] !== 0) return null;
    } else {
        foreach ($loan['payments'] ?? [] as $payment) {
            if (($payment['kind'] ?? '') !== 'interest-renewal') return null;
        }
    }
    $interest = (int) round(($loan['amount'] * $loan['count'] - $capital) / $loan['count']);
    return $interest > 0 ? $interest : null;
}

function voucherRenewalPlan(array $loan, int $amount, string $date, ?string $expectedDue): array {
    if (voucherRenewalInterest($loan) !== $amount) throw new YapeVoucherException('El préstamo no admite renovación o el monto no coincide con el interés completo.');
    if (!$expectedDue || voucherRenewalBaseDate($loan) !== $expectedDue) throw new YapeVoucherException('El vencimiento cambió desde el envío. Revisa el comprobante; no se renovó otra vez.');
    $day = DateTimeImmutable::createFromFormat('!Y-m-d', $date);
    $today = (new DateTimeImmutable('now', new DateTimeZone('America/Lima')))->format('Y-m-d');
    if (!$day || $day->format('Y-m-d') !== $date || $date > $today || $date < ($loan['issued'] ?? '1900-01-01'))
        throw new YapeVoucherException('Fecha de renovación inválida.', 400);
    foreach ($loan['payments'] ?? [] as $payment) {
        if ($date < $payment['date']) throw new YapeVoucherException('El pago es anterior a la última renovación.');
    }
    if (voucherWeeklyExtension($loan)) {
        return ['kind'=>'interest-renewal', 'renewalMode'=>'weekly-extension',
            'extensionFrom'=>intdiv(voucherAppliedPaid($loan), $loan['amount']),
            'previousDue'=>$expectedDue, 'nextDue'=>(new DateTimeImmutable($expectedDue))->modify('+7 days')->format('Y-m-d')];
    }
    $month = $day->modify('first day of next month');
    $next = $loan['frequency'] === 'week' ? $day->modify('+7 days')
        : $month->setDate((int) $month->format('Y'), (int) $month->format('n'), min((int) $day->format('j'), (int) $month->format('t')));
    $nextDue = $next->format('Y-m-d');
    if ($nextDue <= $expectedDue) throw new YapeVoucherException('El nuevo vencimiento debe ser posterior al actual.');
    return ['kind'=>'interest-renewal', 'previousDue'=>$expectedDue, 'nextDue'=>$nextDue];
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
    $properties = ['is_yape'=>['type'=>'boolean'], 'is_plin'=>['type'=>'boolean']];
    foreach ($fields as $field) $properties[$field] = ['type'=>['string','null']];
    $payload = [
        'model'=>$config['openai_voucher_model'] ?? 'gpt-6.1-terra',
        'store'=>false, 'reasoning'=>['effort'=>'low'], 'max_output_tokens'=>700,
        'input'=>[['role'=>'user','content'=>[
            ['type'=>'input_text','text'=>'Lee esta captura de un posible pago por Yape o Plin. Extrae solo datos claramente visibles. is_yape debe ser true solo si el pago se hizo con Yape; is_plin debe ser true solo si se hizo con Plin, nunca ambos. Identifica el medio por quien envió el pago: si dice "Pagaste con Plin" y "Destino Yape", es Plin. amount: soles con punto decimal y dos decimales, sin S/. date: AAAA-MM-DD solo si se ve fecha completa; interpreta meses abreviados en español. time: HH:MM en horario de Lima y formato de 24 horas; convierte p. m. a 24 horas. sender: nombre de quien envió si está visible, de lo contrario null. recipient: nombre de quien recibió, incluso si está parcialmente oculto. receipt: código o número de operación completo visible, incluso con separadores. Usa null si falta un dato o es dudoso. La imagen no demuestra que el dinero llegó ni que sea auténtica.'],
            ['type'=>'input_image','image_url'=>'data:'.$proof['imagen_tipo'].';base64,'.base64_encode($proof['imagen']),'detail'=>'high'],
        ]]],
        'text'=>['format'=>['type'=>'json_schema','name'=>'payment_voucher','strict'=>true,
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
        error_log('Análisis de comprobante: '.$diagnostic);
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
    if (!is_array($analysis) || !is_bool($analysis['is_yape'] ?? null)
        || !is_bool($analysis['is_plin'] ?? null)) {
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

function voucherMethod(array $analysis): ?string {
    if (($analysis['is_yape'] ?? false) === true && ($analysis['is_plin'] ?? false) === false) return 'yape';
    if (($analysis['is_plin'] ?? false) === true && ($analysis['is_yape'] ?? false) === false) return 'plin';
    return null;
}

function voucherReferenceKey(string $receipt): string {
    return strtoupper(preg_replace('/[^A-Z0-9]/i', '', $receipt));
}

function yapeVoucherFingerprint(array $analysis): ?string {
    foreach (['recipient','amount','date','time','receipt'] as $field) {
        if (!is_string($analysis[$field] ?? null)) return null;
    }
    $method = voucherMethod($analysis);
    if ($method === null) return null;
    $receipt = $method === 'plin' ? voucherReferenceKey($analysis['receipt'])
        : strtoupper(preg_replace('/\s+/u', '', $analysis['receipt']));
    if ($method === 'plin' && !preg_match('/^\d{6,20}$/D', $receipt)) return null;
    if ($method === 'yape' && !preg_match('/^\d{3}$/D', $receipt) && strlen($receipt) < 6) return null;
    $normalize = static fn (string $value): string => strtolower(trim(preg_replace('/\s+/u', ' ', $value)));
    $parts = [
        $normalize($analysis['recipient']), $analysis['amount'], $analysis['date'],
        $analysis['time'], $normalize((string) ($analysis['sender'] ?? '')), $receipt,
    ];
    if ($method === 'plin') array_unshift($parts, 'plin');
    return hash('sha256', implode("\0", $parts));
}

function yapeImageMatches(array $analysis, int $declaredCents, int $uploadedAt, string $recipientPrefix = 'Diego San'): bool {
    if (voucherMethod($analysis) === null || !is_string($analysis['recipient'] ?? null)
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
    string $receipt, string $sender, bool $automatic = false, ?string $voucherFingerprint = null,
    string $paymentMethod = 'yape'): array {
    $today = (new DateTimeImmutable('now', new DateTimeZone('America/Lima')))->format('Y-m-d');
    $parsedDate = preg_match('/^\d{4}-\d{2}-\d{2}$/D', $date)
        ? DateTimeImmutable::createFromFormat('!Y-m-d', $date) : false;
    if ($id < 1 || $amount < 1 || $amount > 10000000000 || !$parsedDate
        || $parsedDate->format('Y-m-d') !== $date || $date < '1900-01-01' || $date > $today
        || strlen($receipt) > 80 || strlen($sender) > 160 || !in_array($paymentMethod, ['yape','plin'], true)) {
        throw new YapeVoucherException('Revisa el monto, la fecha y los datos del voucher.', 400);
    }
    if ($automatic && !preg_match('/^[a-f0-9]{64}$/D', $voucherFingerprint ?? '')) {
        throw new YapeVoucherException('No se pudo identificar el comprobante para evitar duplicados.', 400);
    }
    $receipt = trim(preg_replace('/[\r\n]+/', ' ', $receipt));
    $sender = trim(preg_replace('/[\r\n]+/', ' ', $sender));
    $ownsTransaction = !$db->inTransaction();
    if ($ownsTransaction) $db->beginTransaction();
    else $db->exec('SAVEPOINT register_yape_payment');
    try {
        $query = $db->prepare('SELECT dni, prestamo_id, estado, tipo_pago, vencimiento_renovar FROM comprobantes_yape WHERE id=? FOR UPDATE');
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
            foreach ($candidate['payments'] ?? [] as $payment) if (($payment['kind'] ?? '') !== 'interest-renewal') $left -= (int) ($payment['amount'] ?? 0);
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
        $normalizedReceipt = voucherReferenceKey($receipt);
        foreach ($data['loans'] as $candidate) {
            foreach ($candidate['payments'] ?? [] as $payment) {
                if (($payment['proofId'] ?? null) === $id) throw new YapeVoucherException('Este comprobante ya tiene un abono.');
                if ($voucherFingerprint !== null && ($payment['voucherFingerprint'] ?? null) === $voucherFingerprint) {
                    throw new YapeVoucherException('Este comprobante ya tiene un abono.');
                }
                if (strlen($normalizedReceipt) >= 6
                    && voucherReferenceKey((string) ($payment['voucherReference'] ?? '')) === $normalizedReceipt) {
                    throw new YapeVoucherException('Ese número de operación ya está registrado en otro abono.');
                }
            }
        }
        foreach ($loan['payments'] ?? [] as $payment) if (($payment['kind'] ?? '') !== 'interest-renewal') $paid += (int) ($payment['amount'] ?? 0);
        $balance = (int) ($loan['amount'] ?? 0) * (int) ($loan['count'] ?? 0) - $paid;
        if ($balance < $amount) throw new YapeVoucherException('El monto supera el saldo pendiente del préstamo.');
        if (!empty($loan['issued']) && $date < $loan['issued']) throw new YapeVoucherException('La fecha es anterior al préstamo.', 400);
        foreach ($loan['payments'] ?? [] as $previousPayment) {
            if (($previousPayment['kind'] ?? '') === 'interest-renewal' && $date < $previousPayment['date']) {
                throw new YapeVoucherException('La fecha es anterior a la última renovación del préstamo.', 400);
            }
        }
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
            'verificationMethod'=>$automatic ? 'ai_image' : 'manual_'.$paymentMethod,
            'paymentMethod'=>$paymentMethod,
        ];
        $renewal = ($proof['tipo_pago'] ?? 'regular') === 'interest-renewal';
        if ($renewal) {
            $plan = voucherRenewalPlan($loan, $amount, $date, $proof['vencimiento_renovar']);
            $paymentEntry = array_merge($paymentEntry, $plan);
            if (($plan['renewalMode'] ?? '') !== 'weekly-extension') $loan['first'] = $plan['nextDue'];
        }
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
                $paidAfter = $paid + ($renewal ? 0 : $amount);
                for ($index = 0; $index < (int) $loan['count']; $index++) {
                    $left = max(0, (int) $loan['amount'] - max(0, $paidAfter - $index * (int) $loan['amount']));
                    if ($left > 0) $pending[] = 'Cuota N.º '.($index + 1).': '.$money($left);
                }
                $message .= $pending
                    ? "\n\nCuotas pendientes (".count($pending)."):\n".implode("\n", $pending)
                    : "\n\nNo quedan cuotas pendientes.";
                $message .= "\nSaldo pendiente de todo el préstamo: ".$money($balance - $amount).'. Gracias.';
                if ($renewal) {
                    $message = 'Hola '.$owners[0]['person'].', recibimos '.$money($amount).' de interés. Este pago no reduce el capital.'
                        .' Próximo vencimiento: '.(new DateTimeImmutable($plan['nextDue']))->format('d/m/Y')
                        .'. Saldo pendiente: '.$money($balance).'. Gracias.';
                }
                $enqueue = $db->prepare("INSERT IGNORE INTO whatsapp_outbox
                    (message_key, kind, loan_id, message_text) VALUES (?, 'payment', ?, ?)");
                $enqueue->execute([hash('sha256', 'payment:'.$loan['id'].':'.$paymentId), $loan['id'], $message]);
                if (!$renewal && $clientBalanceBefore > 0 && $clientBalanceBefore === $amount) {
                    $enqueueRenewal = $db->prepare("INSERT IGNORE INTO whatsapp_outbox
                        (message_key, kind, loan_id) VALUES (?, 'renewal', ?)");
                    $enqueueRenewal->execute([hash('sha256', 'renewal:'.$loan['id'].':'.$paymentId), $loan['id']]);
                }
            }
        }
        unset($loan);
        if ($ownsTransaction) $db->commit();
        else $db->exec('RELEASE SAVEPOINT register_yape_payment');
        return ['revision'=>(int) $row['revision'] + 1, 'data'=>$data];
    } catch (Throwable $error) {
        if ($ownsTransaction && $db->inTransaction()) $db->rollBack();
        elseif ($db->inTransaction()) $db->exec('ROLLBACK TO SAVEPOINT register_yape_payment');
        throw $error;
    }
}
