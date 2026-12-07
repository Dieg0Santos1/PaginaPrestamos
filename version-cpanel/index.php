<?php
declare(strict_types=1);
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
header("Content-Security-Policy: default-src 'self'; script-src 'self' 'unsafe-inline'; style-src 'self' 'unsafe-inline'; frame-ancestors 'none'; base-uri 'none'; form-action 'self'");
if (empty($_SERVER['HTTPS']) || $_SERVER['HTTPS'] === 'off') {
    http_response_code(403);
    exit('Abre el sistema mediante HTTPS.');
}
$path = dirname(__DIR__, 2).'/prestamos-config.php';
$config = is_readable($path) ? require $path : [];
$loginUser = $config['login_user'] ?? '';
$loginPassword = $config['login_password'] ?? '';
if (!is_string($loginUser) || strlen($loginUser) < 3
    || !is_string($loginPassword) || strlen($loginPassword) < 12
    || $loginUser === 'REEMPLAZAR_USUARIO' || $loginPassword === 'REEMPLAZAR_CONTRASENA') {
    http_response_code(503);
    exit('Configura el usuario y la contraseña del sistema.');
}

session_name('prestamos_session');
ini_set('session.use_strict_mode', '1');
session_set_cookie_params(['secure'=>true,'httponly'=>true,'samesite'=>'Strict']);
session_start();
$_SESSION['token'] ??= bin2hex(random_bytes(32));
$token = $_SESSION['token'];
$api = isset($_GET['api']);
$post = $_SERVER['REQUEST_METHOD'] === 'POST';
$credentialsVersion = hash('sha256', $loginUser."\0".$loginPassword);
$auth = isset($_SESSION['auth'], $_SESSION['seen'])
    && hash_equals($_SESSION['auth'], $credentialsVersion)
    && time() - $_SESSION['seen'] < 28800;
if (!$api && $post && hash_equals($token, (string) ($_POST['token'] ?? ''))) {
    if (isset($_POST['logout'])) {
        $_SESSION = [];
        session_regenerate_id(true);
        header('Location: ./', true, 303);
        exit;
    }
    $submittedUser = $_POST['login_user'] ?? null;
    $submittedPassword = $_POST['login_password'] ?? null;
    if (is_string($submittedUser) && is_string($submittedPassword)
        && hash_equals($loginUser, $submittedUser)
        && hash_equals($loginPassword, $submittedPassword)) {
        session_regenerate_id(true);
        $_SESSION = ['auth'=>$credentialsVersion,'seen'=>time(),'token'=>bin2hex(random_bytes(32))];
        header('Location: ./', true, 303);
        exit;
    }
}
if (!$auth) {
    if ($api) { http_response_code(401); exit; }
    ?>
<!doctype html><html lang="es"><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>Mis préstamos</title>
<style>body{margin:0;min-height:100vh;display:grid;place-items:center;background:#f1f6f7;color:#172a39;font:16px system-ui}main{box-sizing:border-box;width:min(92%,420px);padding:28px;background:white;border-radius:16px}input,button{box-sizing:border-box;display:block;width:100%;margin-top:10px;padding:12px;font:inherit;border:1px solid #b7c9cc;border-radius:8px}button{background:#08715f;color:white}.whatsapp-link{position:relative;display:inline-block;width:40px;height:40px;padding:0;border:0;border-radius:10px;background:#00b985;color:#fff;cursor:pointer;vertical-align:middle;box-shadow:0 2px 5px #122b2633}.whatsapp-link::before{content:"";position:absolute;left:10px;top:9px;width:18px;height:17px;border:2px solid #fff;border-radius:50%}.whatsapp-link::after{content:"";position:absolute;left:10px;bottom:8px;width:6px;height:6px;border-left:2px solid #fff;border-bottom:2px solid #fff;transform:skew(-18deg) rotate(-12deg)}.whatsapp-link:hover{background:#009f73}.whatsapp-link:disabled{opacity:.5;cursor:default}#cashMovementsDialog{width:min(700px,calc(100% - 24px));max-height:85vh;overflow:auto;border:1px solid var(--line);border-radius:16px;padding:24px;color:var(--ink);background:var(--paper)}#cashMovementsDialog::backdrop{background:#142c3690}.cash-dialog-header{display:flex;justify-content:space-between;align-items:center;gap:16px;margin-bottom:12px}.cash-dialog-header h2{margin:0}.cash-history-button{margin-left:12px;background:#e6eff0;color:var(--ink)}#clientLoans{width:min(860px,calc(100% - 24px));max-height:85vh;overflow:auto;border:1px solid var(--line);border-radius:16px;padding:clamp(14px,3vw,28px);color:var(--ink);background:var(--bg)}#clientLoans::backdrop{background:#142c3690}#clientLoans h3{margin:0}#clientLoans article{margin-bottom:10px}#clientSearch{max-width:420px;margin:0 0 12px}.client-loans-cell{white-space:nowrap;padding-right:20px}.client-actions{white-space:nowrap}.client-actions button{margin:2px}.client-actions button:last-child{background:#fff0ee;color:#932e29}#friend{padding:12px 0 18px}#cancelClient{background:#e6eff0;color:var(--ink)}
</style>
<main><h1>Mis préstamos</h1><form method="post"><input type="hidden" name="token" value="<?= htmlspecialchars($token, ENT_QUOTES) ?>"><label>Usuario<input name="login_user" autocomplete="username" required></label><label>Contraseña<input type="password" name="login_password" autocomplete="current-password" required></label><button>Ingresar</button></form><p><a href="cliente.php">Acceso de clientes</a></p><?php if ($post): ?><p role="alert">Comprueba tu usuario y contraseña.</p><?php endif; ?></main></html>
    <?php
    exit;
}
$_SESSION['seen'] = time();
session_write_close();
if ($api && (!$post || !hash_equals($token, $_SERVER['HTTP_X_CSRF_TOKEN'] ?? ''))) {
    http_response_code(403);
    exit;
}
try {
    $db = new PDO('mysql:host='.$config['host'].';dbname='.$config['database'].';charset=utf8mb4',
        $config['user'], $config['password'],
        [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_EMULATE_PREPARES=>false]);
    if ($api) {
        $raw = file_get_contents('php://input', false, null, 0, 4000001);
        if ($raw === false || strlen($raw) > 4000000) { http_response_code(413); exit; }
        $request = json_decode($raw);
        if (!is_int($request->revision ?? null) || !is_array($request->data->loans ?? null)
            || !is_array($request->data->friends ?? null)) { http_response_code(400); exit; }
        require_once __DIR__.'/prestamos-yape-service.php';
        foreach ($request->data->loans as $loanObject) {
            $loan = json_decode(json_encode($loanObject, JSON_THROW_ON_ERROR), true, 512, JSON_THROW_ON_ERROR);
            $renewals = array_values(array_filter($loan['payments'] ?? [], static fn ($p) => ($p['kind'] ?? '') === 'interest-renewal'));
            if (!$renewals) continue;
            $replay = $loan;
            $replay['first'] = voucherWeeklyExtension($loan) ? $loan['first'] : ($renewals[0]['previousDue'] ?? '');
            $replay['payments'] = [];
            $lastRenewal = null;
            try {
                foreach ($loan['payments'] as $payment) {
                    if (($payment['kind'] ?? '') !== 'interest-renewal') {
                        if ($lastRenewal && ($payment['date'] ?? '') < $lastRenewal['date']) throw new YapeVoucherException('El abono es anterior a la renovación.');
                        $replay['payments'][] = $payment;
                        continue;
                    }
                    if (!is_int($payment['amount'] ?? null) || !is_string($payment['date'] ?? null)) throw new YapeVoucherException('Pago inválido.');
                    $plan = voucherRenewalPlan($replay, $payment['amount'], $payment['date'], $payment['previousDue'] ?? null);
                    foreach (['previousDue','nextDue','renewalMode','extensionFrom'] as $field) {
                        if (($plan[$field] ?? null) !== ($payment[$field] ?? null)) throw new YapeVoucherException('Cronograma de renovación inválido.');
                    }
                    if (($plan['renewalMode'] ?? '') !== 'weekly-extension') $replay['first'] = $plan['nextDue'];
                    $replay['payments'][] = $payment;
                    $lastRenewal = $payment;
                }
                if ($replay['first'] !== $loan['first']) throw new YapeVoucherException('Vencimiento de renovación inválido.');
            } catch (YapeVoucherException $error) {
                http_response_code(400);
                header('Content-Type: application/json; charset=utf-8');
                echo json_encode(['error'=>$error->getMessage()]);
                exit;
            }
        }
        $db->beginTransaction();
        $previous = $db->query('SELECT datos, revision FROM registro WHERE id=1 FOR UPDATE')->fetch(PDO::FETCH_ASSOC);
        if (!$previous || (int) $previous['revision'] !== $request->revision) {
            $db->rollBack();
            http_response_code(409);
            exit;
        }
        if (empty($request->restore)) {
            $oldSnapshotForLimit = json_decode($previous['datos'], false, 512, JSON_THROW_ON_ERROR);
            $activeCounts = static function (array $loans): array {
                $counts = [];
                foreach ($loans as $loan) {
                    $person = $loan->person ?? null;
                    if (!is_string($person) || !is_int($loan->amount ?? null) || !is_int($loan->count ?? null)) continue;
                    $paid = 0;
                    foreach ($loan->payments ?? [] as $payment) if (($payment->kind ?? '') !== 'interest-renewal') $paid += (int) ($payment->amount ?? 0);
                    if ($loan->amount * $loan->count > $paid) $counts[$person] = ($counts[$person] ?? 0) + 1;
                }
                return $counts;
            };
            $before = $activeCounts($oldSnapshotForLimit->loans ?? []);
            $after = $activeCounts($request->data->loans);
            foreach ($after as $person => $count) {
                if ($count > 2 && $count > ($before[$person] ?? 0)) {
                    $db->rollBack();
                    http_response_code(409);
                    header('Content-Type: application/json; charset=utf-8');
                    echo json_encode(['error'=>'El cliente ya tiene dos préstamos activos.']);
                    exit;
                }
            }
            $previousLoansById = [];
            foreach ($oldSnapshotForLimit->loans ?? [] as $oldLoan) {
                if (is_string($oldLoan->id ?? null)) $previousLoansById[$oldLoan->id] = $oldLoan;
            }
            $currentLoansById = [];
            foreach ($request->data->loans as $loan) {
                if (is_string($loan->id ?? null)) $currentLoansById[$loan->id] = $loan;
            }
            $refinanceError = null;
            $newRefinancedLoan = null;
            foreach ($request->data->loans as $loan) {
                if (!isset($loan->refinance)) continue;
                if (isset($previousLoansById[$loan->id])) {
                    if (($previousLoansById[$loan->id]->refinance ?? null) != $loan->refinance) {
                        $refinanceError = 'Los datos del refinanciamiento no se pueden cambiar.';
                        break;
                    }
                    continue;
                }
                $ref = $loan->refinance;
                $old = is_string($ref->fromLoanId ?? null) ? ($previousLoansById[$ref->fromLoanId] ?? null) : null;
                $updatedOld = $old ? ($currentLoansById[$old->id] ?? null) : null;
                $oldPayments = $old->payments ?? null;
                $newPayments = $updatedOld->payments ?? null;
                $before = is_array($oldPayments) ? (int) $old->amount * (int) $old->count : 0;
                if (is_array($oldPayments)) foreach ($oldPayments as $paid) {
                    if (($paid->kind ?? '') !== 'interest-renewal') $before -= (int) ($paid->amount ?? 0);
                }
                $last = is_array($newPayments) ? ($newPayments[count($newPayments)-1] ?? null) : null;
                $oldWithoutPayments = $old ? clone $old : null;
                $newWithoutPayments = $updatedOld ? clone $updatedOld : null;
                if ($oldWithoutPayments) unset($oldWithoutPayments->payments);
                if ($newWithoutPayments) unset($newWithoutPayments->payments);
                if (($loan->type ?? null) !== 'new'
                    || !is_int($loan->principal ?? null) || !is_int($ref->settled ?? null)
                    || !is_int($ref->disbursed ?? null) || !$old || !$updatedOld
                    || ($old->person ?? null) !== ($loan->person ?? null)
                    || $before < 1 || $ref->settled !== $before || $ref->disbursed < 1
                    || $loan->principal !== $ref->settled + $ref->disbursed
                    || !is_array($newPayments) || count($newPayments) !== count($oldPayments) + 1
                    || array_slice($newPayments, 0, count($oldPayments)) != $oldPayments
                    || $oldWithoutPayments != $newWithoutPayments
                    || ($last->kind ?? null) !== 'refinance-settlement'
                    || ($last->refinanceLoanId ?? null) !== $loan->id
                    || ($last->amount ?? null) !== $ref->settled
                    || ($last->date ?? null) !== ($loan->issued ?? null)) {
                    $refinanceError = 'El refinanciamiento no coincide con el saldo anterior. Recarga y revisa los datos.';
                    break;
                }
                $newRefinancedLoan = $loan;
            }
            foreach ($request->data->loans as $loan) {
                foreach ($loan->payments ?? [] as $payment) {
                    if (($payment->kind ?? '') !== 'refinance-settlement') continue;
                    $newLoan = is_string($payment->refinanceLoanId ?? null)
                        ? ($currentLoansById[$payment->refinanceLoanId] ?? null) : null;
                    if (!$newLoan || ($newLoan->refinance->fromLoanId ?? null) !== ($loan->id ?? null)
                        || ($newLoan->refinance->settled ?? null) !== ($payment->amount ?? null)) {
                        $refinanceError = 'La compensación de refinanciamiento no está vinculada a un préstamo válido.';
                        break 2;
                    }
                }
            }
            foreach ($previousLoansById as $oldLoan) {
                foreach ($oldLoan->payments ?? [] as $payment) {
                    if (($payment->kind ?? '') !== 'refinance-settlement') continue;
                    $updated = $currentLoansById[$oldLoan->id] ?? null;
                    $same = false;
                    foreach ($updated->payments ?? [] as $candidate) {
                        if (($candidate->id ?? null) === ($payment->id ?? null) && $candidate == $payment) $same = true;
                    }
                    if (!$same) $refinanceError = 'No se puede modificar una compensación vinculada a un refinanciamiento.';
                }
            }
            if ($refinanceError !== null) {
                $db->rollBack();
                http_response_code(409);
                header('Content-Type: application/json; charset=utf-8');
                echo json_encode(['error'=>$refinanceError]);
                exit;
            }
        }
        $accessChange = $request->client_access ?? null;
        if ($accessChange !== null) {
            $fields = ['dni', 'person', 'previous_dni', 'previous_person', 'password'];
            foreach ($fields as $field) {
                if (!is_string($accessChange->$field ?? null)) {
                    $db->rollBack();
                    http_response_code(400);
                    exit;
                }
            }
            $dni = $accessChange->dni;
            $oldDni = $accessChange->previous_dni;
            $passwordClient = $accessChange->password;
            if (($dni !== '' && !preg_match('/^\d{8}$/D', $dni))
                || ($oldDni !== '' && !preg_match('/^\d{8}$/D', $oldDni))
                || ($passwordClient !== '' && ($dni === '' || strlen($passwordClient) < 8
                    || strlen($passwordClient) > 72 || preg_match('/[\r\n]/', $passwordClient)))
                || ($dni !== '' && $passwordClient === '' && ($oldDni !== $dni || $accessChange->previous_person === ''))) {
                $db->rollBack();
                http_response_code(400);
                exit;
            }
            $newMatches = array_filter($request->data->friends,
                static fn ($friend) => ($friend->dni ?? '') === $dni && ($friend->person ?? '') === $accessChange->person);
            $oldData = json_decode($previous['datos'], false, 512, JSON_THROW_ON_ERROR);
            $oldMatches = array_filter($oldData->friends ?? [],
                static fn ($friend) => ($friend->dni ?? '') === $oldDni && ($friend->person ?? '') === $accessChange->previous_person);
            if (count($newMatches) !== 1 || ($accessChange->previous_person !== '' && count($oldMatches) !== 1)
                || ($accessChange->previous_person === '' && $oldDni !== '')) {
                $db->rollBack();
                http_response_code(400);
                exit;
            }
            $client = array_values($newMatches)[0];
            $clientPhone = preg_replace('/\D+/', '', (string) ($client->phone ?? ''));
            if (!preg_match('/^(?:9\d{8}|519\d{8})$/', $clientPhone)
                || ($client->whatsappConsent ?? false) !== true
                || $dni === '') {
                $db->rollBack();
                http_response_code(400);
                exit;
            }
            $oldClient = $oldMatches ? array_values($oldMatches)[0] : null;
            if ($passwordClient === '' && (!is_string($oldClient->accessSecret ?? null)
                || !str_starts_with($oldClient->accessSecret, 'v1:')
                || ($client->accessSecret ?? null) !== $oldClient->accessSecret)) {
                $db->rollBack();
                http_response_code(400);
                exit;
            }
            if ($passwordClient === '') {
                $existingAccess = $db->prepare('SELECT nombre_cliente FROM cliente_accesos WHERE dni=?');
                $existingAccess->execute([$dni]);
                if ($existingAccess->fetchColumn() !== $accessChange->previous_person) {
                    $db->rollBack();
                    http_response_code(400);
                    exit;
                }
            }
        }
        $voucherToken = $request->disbursement_voucher ?? null;
        if (!empty($newRefinancedLoan) && $voucherToken === null) {
            $db->rollBack();
            http_response_code(400);
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode(['error'=>'Adjunta el comprobante del importe transferido para registrar el refinanciamiento.']);
            exit;
        }
        if ($voucherToken !== null) {
            if (!is_string($voucherToken) || !preg_match('/^[a-f0-9]{64}$/D', $voucherToken)
                || !empty($request->restore)) {
                $db->rollBack();
                http_response_code(400);
                exit;
            }
            $oldSnapshot = json_decode($previous['datos'], false, 512, JSON_THROW_ON_ERROR);
            $oldIds = [];
            foreach ($oldSnapshot->loans ?? [] as $oldLoan) {
                if (is_string($oldLoan->id ?? null)) $oldIds[$oldLoan->id] = true;
            }
            $newLoans = array_values(array_filter($request->data->loans,
                static fn ($loan) => is_string($loan->id ?? null) && !isset($oldIds[$loan->id])));
            if (count($newLoans) !== 1 || ($newLoans[0]->type ?? null) !== 'new'
                || !is_int($newLoans[0]->principal ?? null)) {
                $db->rollBack();
                http_response_code(400);
                exit;
            }
            $voucherQuery = $db->prepare('SELECT monto_centimos FROM comprobantes_desembolso
                WHERE token=? AND prestamo_id IS NULL AND creado >= NOW() - INTERVAL 1 DAY FOR UPDATE');
            $voucherQuery->execute([$voucherToken]);
            $voucherAmount = $voucherQuery->fetchColumn();
            $expectedVoucherAmount = isset($newLoans[0]->refinance)
                ? ($newLoans[0]->refinance->disbursed ?? null) : $newLoans[0]->principal;
            if ($voucherAmount === false || !is_int($expectedVoucherAmount)
                || (int) $voucherAmount !== $expectedVoucherAmount) {
                $db->rollBack();
                http_response_code(409);
                header('Content-Type: application/json');
                echo json_encode(['error'=>'El comprobante no corresponde al importe transferido. Vuelve a adjuntarlo.']);
                exit;
            }
            $db->prepare('UPDATE comprobantes_desembolso SET prestamo_id=? WHERE token=? AND prestamo_id IS NULL')
                ->execute([$newLoans[0]->id, $voucherToken]);
        }
        if (!empty($config['whatsapp_auto_enabled']) && empty($request->restore)) {
            $oldData = json_decode($previous['datos'], false, 512, JSON_THROW_ON_ERROR);
            $oldLoans = [];
            foreach ($oldData->loans ?? [] as $loan) {
                if (is_string($loan->id ?? null)) $oldLoans[$loan->id] = $loan;
            }
            $consented = [];
            foreach ($request->data->friends as $friend) {
                if (is_string($friend->person ?? null) && ($friend->whatsappConsent ?? false) === true
                    && is_string($friend->phone ?? null)) {
                    $phone = preg_replace('/\D+/', '', $friend->phone);
                    if (preg_match('/^(?:9\d{8}|519\d{8})$/', $phone)) $consented[$friend->person] = true;
                }
            }
            $enqueue = $db->prepare("INSERT IGNORE INTO whatsapp_outbox
                (message_key, kind, loan_id) VALUES (?, 'created', ?)");
            foreach ($request->data->loans as $loan) {
                if (!is_string($loan->id ?? null) || !is_string($loan->person ?? null)
                    || isset($oldLoans[$loan->id]) || empty($consented[$loan->person])) continue;
                $enqueue->execute([hash('sha256', 'created:'.$loan->id), $loan->id]);
            }
            $cancelPayment = $db->prepare("UPDATE whatsapp_outbox SET status='skipped',
                last_error='Abono editado o eliminado antes del envío'
                WHERE message_key=? AND status='pending'");
            $enqueuePayment = $db->prepare("INSERT IGNORE INTO whatsapp_outbox
                (message_key, kind, loan_id, message_text) VALUES (?, 'payment', ?, ?)");
            $enqueueRenewal = $db->prepare("INSERT IGNORE INTO whatsapp_outbox
                (message_key, kind, loan_id) VALUES (?, 'renewal', ?)");
            $money = static fn (int $cents): string => 'S/ '.number_format($cents / 100, 2, '.', ',');
            $balanceForPerson = static function (array $loans, string $person): int {
                $total = 0;
                foreach ($loans as $item) {
                    if (($item->person ?? '') !== $person) continue;
                    $left = (int) ($item->amount ?? 0) * (int) ($item->count ?? 0);
                    foreach ($item->payments ?? [] as $paid) if (($paid->kind ?? '') !== 'interest-renewal') $left -= (int) ($paid->amount ?? 0);
                    $total += max(0, $left);
                }
                return $total;
            };
            $renewalsQueued = [];
            foreach ($request->data->loans as $loanIndex=>$loan) {
                if (!is_string($loan->id ?? null) || !isset($oldLoans[$loan->id])) continue;
                $oldPayments = $oldLoans[$loan->id]->payments ?? [];
                $newPayments = $loan->payments ?? [];
                if (!is_array($oldPayments) || !is_array($newPayments)) continue;
                $currentPayments = [];
                foreach ($newPayments as $payment) {
                    if (is_string($payment->id ?? null)) $currentPayments[$payment->id] = $payment;
                }
                foreach ($oldPayments as $payment) {
                    if (!is_string($payment->id ?? null)) continue;
                    if (!isset($currentPayments[$payment->id]) || $currentPayments[$payment->id] != $payment) {
                        $cancelPayment->execute([hash('sha256', 'payment:'.$loan->id.':'.$payment->id)]);
                        $cancelPayment->execute([hash('sha256', 'renewal:'.$loan->id.':'.$payment->id)]);
                    }
                }
                if (empty($consented[$loan->person ?? '']) || count($newPayments) !== count($oldPayments) + 1) continue;
                foreach ($oldPayments as $index=>$payment) {
                    if (!isset($newPayments[$index]) || $payment != $newPayments[$index]) continue 2;
                }
                $payment = $newPayments[count($oldPayments)];
                if (($payment->kind ?? '') === 'refinance-settlement') continue;
                if (!is_string($payment->id ?? null)
                    || !preg_match('/^[0-9a-f]{8}-(?:[0-9a-f]{4}-){3}[0-9a-f]{12}$/i', $payment->id)
                    || !is_int($payment->amount ?? null) || $payment->amount <= 0
                    || !is_string($payment->date ?? null) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $payment->date)
                    || !is_int($loan->amount ?? null) || $loan->amount <= 0
                    || !is_int($loan->count ?? null) || $loan->count < 1 || $loan->count > 120) continue;
                $paidBefore = 0;
                foreach ($oldPayments as $oldPayment) if (($oldPayment->kind ?? '') !== 'interest-renewal') $paidBefore += (int) ($oldPayment->amount ?? 0);
                $paidAfter = $paidBefore + (($payment->kind ?? '') === 'interest-renewal' ? 0 : $payment->amount);
                if ($paidAfter > $loan->amount * $loan->count) continue;
                $balance = max(0, $loan->amount * $loan->count - $paidAfter);
                $person = trim(preg_replace('/[\r\n]+/', ' ', (string) $loan->person));
                $message = 'Hola '.$person.', registramos tu abono de '.$money($payment->amount)
                    .' del '.date('d/m/Y', strtotime($payment->date))
                    .' para el préstamo N.º '.($loanIndex + 1).'.';
                $pending = [];
                for ($index = 0; $index < $loan->count; $index++) {
                    $left = max(0, $loan->amount - max(0, $paidAfter - $index * $loan->amount));
                    if ($left > 0) $pending[] = 'Cuota N.º '.($index + 1).': '.$money($left);
                }
                $message .= $pending
                    ? "\n\nCuotas pendientes (".count($pending)."):\n".implode("\n", $pending)
                    : "\n\nNo quedan cuotas pendientes.";
                $message .= "\nSaldo pendiente de todo el préstamo: ".$money($balance).'. Gracias.';
                if (($payment->kind ?? '') === 'interest-renewal') {
                    $message = 'Hola '.$person.', recibimos '.$money($payment->amount).' de interés del préstamo N.º '.($loanIndex + 1)
                        .' el '.date('d/m/Y', strtotime($payment->date)).'. Este pago no reduce el capital.'
                        .' Próximo vencimiento: '.date('d/m/Y', strtotime($payment->nextDue))
                        .', por '.$money($balance).' (el pago de interés no reduce el saldo). Gracias.';
                }
                $enqueuePayment->execute([hash('sha256', 'payment:'.$loan->id.':'.$payment->id), $loan->id, $message]);
                if (empty($renewalsQueued[$loan->person])
                    && $balanceForPerson($oldData->loans ?? [], $loan->person) > 0
                    && $balanceForPerson($request->data->loans, $loan->person) === 0) {
                    $enqueueRenewal->execute([hash('sha256', 'renewal:'.$loan->id.':'.$payment->id), $loan->id]);
                    $renewalsQueued[$loan->person] = true;
                }
            }
        }
        $newAccessSecret = null;
        $accessNotice = null;
        if ($accessChange !== null) {
            if ($dni !== '' && $passwordClient !== '') {
                $key = hash_hkdf('sha256', (string) $config['password'], 32, 'prestamos-client-access-v1');
                $nonce = random_bytes(12);
                $tag = '';
                $cipher = openssl_encrypt($passwordClient, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $nonce, $tag);
                if (!is_string($cipher) || strlen($tag) !== 16) throw new RuntimeException('No se pudo cifrar la clave del cliente');
                $newAccessSecret = 'v1:'.base64_encode($nonce.$tag.$cipher);
                foreach ($request->data->friends as $friend) {
                    if ($friend->dni === $dni && $friend->person === $accessChange->person) {
                        $friend->accessSecret = $newAccessSecret;
                        break;
                    }
                }
                $hash = password_hash($passwordClient, PASSWORD_DEFAULT);
                $saveAccess = $db->prepare('INSERT INTO cliente_accesos (dni, nombre_cliente, clave_hash) VALUES (?, ?, ?)
                    ON DUPLICATE KEY UPDATE nombre_cliente=VALUES(nombre_cliente), clave_hash=VALUES(clave_hash)');
                $saveAccess->execute([$dni, $accessChange->person, $hash]);
            } elseif ($dni !== '' && $accessChange->person !== $accessChange->previous_person) {
                $renameAccess = $db->prepare('UPDATE cliente_accesos SET nombre_cliente=? WHERE dni=? AND nombre_cliente=?');
                $renameAccess->execute([$accessChange->person, $dni, $accessChange->previous_person]);
            }
            if ($oldDni !== '' && $oldDni !== $dni) {
                $removeOldAccess = $db->prepare('DELETE FROM cliente_accesos WHERE dni=? AND nombre_cliente=?');
                $removeOldAccess->execute([$oldDni, $accessChange->previous_person]);
            }
            if (!empty($config['whatsapp_auto_enabled'])) {
                $cancelAccess = $db->prepare("UPDATE whatsapp_outbox SET status='skipped',
                    last_error='Datos de acceso actualizados antes del envío'
                    WHERE kind='access' AND loan_id=? AND status='pending'");
                $cancelAccess->execute(['client:'.$dni]);
                if ($oldDni !== '' && $oldDni !== $dni) $cancelAccess->execute(['client:'.$oldDni]);
                $enqueueAccess = $db->prepare("INSERT INTO whatsapp_outbox
                    (message_key, kind, loan_id) VALUES (?, 'access', ?)");
                $enqueueAccess->execute([hash('sha256', 'access:'.$dni.':'.($request->revision + 1)), 'client:'.$dni]);
                $accessNotice = 'queued';
            } else {
                $accessNotice = 'disabled';
            }
        }
        $managedRequestId = null;
        if (isset($request->loan_request_id)) {
            $requestId = $request->loan_request_id;
            $pendingRequest = $db->prepare('SELECT id, dni, tipo, estado, prestamo_id FROM solicitudes_prestamo WHERE id=? FOR UPDATE');
            $pendingRequest->execute([is_int($requestId) ? $requestId : 0]);
            $application = $pendingRequest->fetch(PDO::FETCH_ASSOC);
            $oldSnapshot = json_decode($previous['datos'], false, 512, JSON_THROW_ON_ERROR);
            $existingIds = array_fill_keys(array_map(static fn ($loan) => $loan->id, $oldSnapshot->loans), true);
            $createdLoans = array_values(array_filter($request->data->loans,
                static fn ($loan) => !isset($existingIds[$loan->id])));
            $createdLoan = count($createdLoans) === 1 ? $createdLoans[0] : null;
            $owners = $application ? array_values(array_filter($request->data->friends,
                static fn ($friend) => ($friend->dni ?? '') === $application['dni'])) : [];
            $matches = is_int($requestId) && $requestId > 0 && empty($request->restore)
                && $application && $application['estado'] === 'pendiente'
                && $createdLoan && ($createdLoan->type ?? '') === 'new'
                && count($owners) === 1 && $createdLoan->person === $owners[0]->person
                && (($application['tipo'] === 'nuevo' && !isset($createdLoan->refinance))
                    || ($application['tipo'] === 'refinanciar'
                        && ($createdLoan->refinance->fromLoanId ?? null) === $application['prestamo_id']));
            if (!$matches) {
                $db->rollBack();
                http_response_code(409);
                header('Content-Type: application/json; charset=utf-8');
                echo json_encode(['error'=>'La solicitud ya fue gestionada o no corresponde al préstamo. Recarga Solicitudes y revisa los datos.']);
                exit;
            }
            $managedRequestId = $requestId;
            $db->prepare("UPDATE solicitudes_prestamo SET estado='atendida', revisado=NOW() WHERE id=?")
                ->execute([$managedRequestId]);
        } elseif (!empty($newRefinancedLoan)) {
            $clientDni = null;
            foreach ($request->data->friends as $friend) {
                if (($friend->person ?? null) === $newRefinancedLoan->person) {
                    $clientDni = $friend->dni ?? null;
                    break;
                }
            }
            if (is_string($clientDni) && preg_match('/^\d{8}$/D', $clientDni)) {
                $pendingRequest = $db->prepare("SELECT id FROM solicitudes_prestamo
                    WHERE dni=? AND tipo='refinanciar' AND estado='pendiente'
                    AND prestamo_id=? AND monto_centimos=? AND frecuencia=?
                    ORDER BY id DESC LIMIT 1 FOR UPDATE");
                $pendingRequest->execute([$clientDni, $newRefinancedLoan->refinance->fromLoanId,
                    $newRefinancedLoan->principal, $newRefinancedLoan->frequency]);
                $managedRequestId = $pendingRequest->fetchColumn() ?: null;
                if ($managedRequestId !== null) {
                    $db->prepare("UPDATE solicitudes_prestamo SET estado='atendida', revisado=NOW() WHERE id=?")
                        ->execute([$managedRequestId]);
                }
            }
        }
        $db->prepare('UPDATE registro SET datos=?, revision=revision+1 WHERE id=1')
            ->execute([json_encode($request->data, JSON_THROW_ON_ERROR)]);
        $db->commit();
        try {
            $currentClients = [];
            foreach ($request->data->friends as $friend) {
                if (is_string($friend->dni ?? null) && preg_match('/^\d{8}$/D', $friend->dni)
                    && is_string($friend->person ?? null)) {
                    $currentClients[$friend->dni] = $friend->person;
                }
            }
            $revoke = $db->prepare('DELETE FROM cliente_accesos WHERE dni=?');
            foreach ($db->query('SELECT dni, nombre_cliente FROM cliente_accesos') as $access) {
                if (($currentClients[$access['dni']] ?? null) !== $access['nombre_cliente']) {
                    $revoke->execute([$access['dni']]);
                }
            }
        } catch (PDOException $error) {
            error_log('Mis préstamos: no se pudo sincronizar el acceso de clientes.');
        }
        header('Content-Type: application/json');
        echo json_encode(['revision'=>$request->revision+1,'accessSecret'=>$newAccessSecret,
            'accessNotice'=>$accessNotice,'managedRequestId'=>$managedRequestId]);
        exit;
    }
    $row = $db->query('SELECT datos, revision FROM registro WHERE id=1')->fetch(PDO::FETCH_ASSOC);
    if (!$row) throw new RuntimeException('Registro inicial ausente');
    $bootstrap = json_encode(['data'=>json_decode($row['datos'],false,512,JSON_THROW_ON_ERROR),
        'revision'=>(int)$row['revision'],'token'=>$token],
        JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT|JSON_THROW_ON_ERROR);
} catch (Throwable $error) {
    if (isset($db) && $db->inTransaction()) $db->rollBack();
    error_log('Mis préstamos: '.get_class($error));
    http_response_code(503);
    exit('El registro no está disponible. Revisa la configuración de la base de datos.');
}

$manifestPath = __DIR__.'/react-dist/manifest.json';
$manifest = is_readable($manifestPath) ? json_decode(file_get_contents($manifestPath), true) : null;
$entry = is_array($manifest) ? ($manifest['index.html'] ?? null) : null;
if (!is_array($entry) || empty($entry['file'])) {
    http_response_code(503);
    exit('Falta la compilación de React. Ejecuta npm run build y sube react-dist.');
}
$script = 'react-dist/'.$entry['file'];
$styles = array_map(static fn ($file) => 'react-dist/'.$file, $entry['css'] ?? []);
?>
<!doctype html>
<html lang="es">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Mis préstamos</title>
<?php foreach ($styles as $style): ?><link rel="stylesheet" href="<?= htmlspecialchars($style, ENT_QUOTES) ?>"><?php endforeach; ?>
</head>
<body>
<div id="root"></div>
<script>window.__PRESTAMOS_BOOTSTRAP__ = <?= $bootstrap ?>;</script>
<script type="module" src="<?= htmlspecialchars($script, ENT_QUOTES) ?>"></script>
</body>
</html>
