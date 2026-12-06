<?php
declare(strict_types=1);

header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header("Content-Security-Policy: default-src 'self'; style-src 'self' 'unsafe-inline'; img-src 'self'; base-uri 'none'; frame-ancestors 'none'; form-action 'self'");
if (empty($_SERVER['HTTPS']) || $_SERVER['HTTPS'] === 'off') {
    http_response_code(403);
    exit('Abre esta página mediante HTTPS.');
}
$path = dirname(__DIR__, 2).'/prestamos-config.php';
$config = is_readable($path) ? require $path : [];
require_once __DIR__.'/prestamos-yape-service.php';
if (!isset($config['host'], $config['database'], $config['user'], $config['password'])) {
    http_response_code(503);
    exit('Falta configurar la base de datos.');
}
session_name('prestamos_cliente');
ini_set('session.use_strict_mode', '1');
session_set_cookie_params(['secure'=>true,'httponly'=>true,'samesite'=>'Strict']);
session_start();
$_SESSION['token'] ??= bin2hex(random_bytes(32));
$escape = static fn ($value): string => htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$money = static fn (int $cents): string => 'S/ '.number_format($cents/100, 2, '.', ',');
$message = '';
$section = $_GET['seccion'] ?? 'panel';
if (!is_string($section) || !in_array($section, ['panel','enviados','recibidos','finalizados'], true)) $section = 'panel';
try {
    $db = new PDO('mysql:host='.$config['host'].';dbname='.$config['database'].';charset=utf8mb4',
        $config['user'], $config['password'],
        [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES=>false]);
    $post = $_SERVER['REQUEST_METHOD'] === 'POST';
    $validToken = $post && hash_equals($_SESSION['token'], (string) ($_POST['token'] ?? ''));
    if ($post && !$validToken) {
        http_response_code(403);
        exit('Formulario vencido. Actualiza la página.');
    }
    if ($post && isset($_POST['logout'])) {
        $_SESSION = [];
        session_regenerate_id(true);
        header('Location: cliente.php', true, 303);
        exit;
    }
    if ($post && isset($_POST['login'])) {
        $dni = $_POST['dni'] ?? '';
        $key = $_POST['clave'] ?? '';
        if (is_string($dni) && preg_match('/^\d{8}$/D', $dni) && is_string($key)) {
            $query = $db->prepare('SELECT clave_hash FROM cliente_accesos WHERE dni=?');
            $query->execute([$dni]);
            $hash = $query->fetchColumn();
            if ($hash && password_verify($key, $hash)) {
                session_regenerate_id(true);
                $_SESSION = ['dni'=>$dni, 'version'=>hash('sha256', $hash),
                    'seen'=>time(), 'token'=>bin2hex(random_bytes(32))];
                header('Location: cliente.php', true, 303);
                exit;
            }
        }
        usleep(300000);
        $message = 'DNI o clave incorrectos.';
    }
    $dni = $_SESSION['dni'] ?? '';
    $authenticated = false;
    if (is_string($dni) && preg_match('/^\d{8}$/D', $dni) && isset($_SESSION['version'], $_SESSION['seen'])
        && time()-$_SESSION['seen'] < 28800) {
        $query = $db->prepare('SELECT clave_hash, nombre_cliente FROM cliente_accesos WHERE dni=?');
        $query->execute([$dni]);
        $access = $query->fetch(PDO::FETCH_ASSOC);
        $authenticated = $access && hash_equals($_SESSION['version'], hash('sha256', $access['clave_hash']));
    }
    $friend = null;
    $loans = [];
    if ($authenticated) {
        $_SESSION['seen'] = time();
        $row = $db->query('SELECT datos FROM registro WHERE id=1')->fetch(PDO::FETCH_ASSOC);
        $data = json_decode($row['datos'] ?? '{}', true, 512, JSON_THROW_ON_ERROR);
        $matches = array_values(array_filter($data['friends'] ?? [],
            static fn ($item) => ($item['dni'] ?? '') === $dni));
        if (count($matches) === 1 && $matches[0]['person'] === $access['nombre_cliente']) {
            $friend = $matches[0];
            $loans = array_values(array_filter($data['loans'] ?? [],
                static fn ($loan) => ($loan['person'] ?? '') === $friend['person']));
        } else {
            $authenticated = false;
        }
    }
    if ($authenticated && isset($_GET['qr'])) {
        $medium = $_GET['qr'];
        if (!in_array($medium, ['yape', 'plin'], true)) { http_response_code(404); exit; }
        $query = $db->prepare('SELECT imagen, imagen_tipo FROM cliente_qr WHERE dni=? AND medio=?');
        $query->execute([$dni, $medium]);
        $qr = $query->fetch(PDO::FETCH_ASSOC);
        if (!$qr || !in_array($qr['imagen_tipo'], ['image/jpeg', 'image/png'], true)) { http_response_code(404); exit; }
        header('Content-Type: '.$qr['imagen_tipo']);
        header('Content-Disposition: inline; filename="qr-'.$medium.'"');
        echo $qr['imagen'];
        exit;
    }
    if (isset($_GET['imagen_enviada'], $_GET['imagen_recibida'])) {
        http_response_code(400);
        exit;
    }
    if (isset($_GET['imagen_enviada']) || isset($_GET['imagen_recibida'])) {
        if (!$authenticated) { http_response_code(404); exit; }
        $received = isset($_GET['imagen_recibida']);
        $imageId = filter_var($received ? $_GET['imagen_recibida'] : $_GET['imagen_enviada'], FILTER_VALIDATE_INT);
        if (!$imageId || $imageId < 1) { http_response_code(404); exit; }
        if ($received) {
            $query = $db->prepare('SELECT prestamo_id, imagen, imagen_tipo FROM comprobantes_desembolso WHERE id=?');
            $query->execute([$imageId]);
            $image = $query->fetch(PDO::FETCH_ASSOC);
            $ownedLoanIds = array_column($loans, 'id');
            if (!$image || !in_array($image['prestamo_id'], $ownedLoanIds, true)) { http_response_code(404); exit; }
        } else {
            $query = $db->prepare('SELECT imagen, imagen_tipo FROM comprobantes_yape WHERE id=? AND dni=?');
            $query->execute([$imageId, $dni]);
            $image = $query->fetch(PDO::FETCH_ASSOC);
            if (!$image) { http_response_code(404); exit; }
        }
        if (!in_array($image['imagen_tipo'], ['image/jpeg','image/png','image/webp'], true)) {
            http_response_code(404);
            exit;
        }
        $extension = ['image/jpeg'=>'jpg','image/png'=>'png','image/webp'=>'webp'][$image['imagen_tipo']];
        header('Content-Type: '.$image['imagen_tipo']);
        header('Content-Disposition: '.(isset($_GET['descargar']) ? 'attachment' : 'inline')
            .'; filename="comprobante-'.($received ? 'recibido' : 'enviado').'-'.$imageId.'.'.$extension.'"');
        echo $image['imagen'];
        exit;
    }
    if ($authenticated && $post && isset($_POST['save_qr'])) {
        $medium = $_POST['save_qr'];
        $file = $_FILES['qr_image'] ?? null;
        if (!in_array($medium, ['yape', 'plin'], true) || !is_array($file)
            || ($file['error'] ?? null) !== UPLOAD_ERR_OK || ($file['size'] ?? 0) < 1
            || $file['size'] > 2000000 || !is_uploaded_file($file['tmp_name'] ?? '')) {
            $message = 'Adjunta una imagen JPG o PNG de hasta 2 MB.';
        } else {
            $mime = (new finfo(FILEINFO_MIME_TYPE))->file($file['tmp_name']);
            $image = file_get_contents($file['tmp_name']);
            if (!in_array($mime, ['image/jpeg', 'image/png'], true) || @getimagesize($file['tmp_name']) === false || !is_string($image)) {
                $message = 'El QR debe ser una imagen JPG o PNG válida.';
            } else {
                $save = $db->prepare('INSERT INTO cliente_qr (dni, medio, imagen, imagen_tipo) VALUES (?, ?, ?, ?)
                    ON DUPLICATE KEY UPDATE imagen=VALUES(imagen), imagen_tipo=VALUES(imagen_tipo), actualizado=NOW()');
                $save->execute([$dni, $medium, $image, $mime]);
                header('Location: cliente.php?seccion=panel&qr_guardado='.$medium, true, 303);
                exit;
            }
        }
    }
    if ($authenticated && $post && isset($_POST['upload'])) {
        $loanId = $_POST['prestamo'] ?? '';
        $paymentKind = 'regular';
        $renewalDue = null;
        if (is_string($loanId) && str_starts_with($loanId, 'renew:')) {
            $selection = explode(':', $loanId, 3);
            $paymentKind = 'interest-renewal';
            $renewalDue = $selection[1] ?? null;
            $loanId = $selection[2] ?? '';
        }
        $loan = null;
        foreach ($loans as $candidate) {
            if (($candidate['id'] ?? '') === $loanId) { $loan = $candidate; break; }
        }
        $amount = $_POST['monto'] ?? '';
        $cents = is_string($amount) && preg_match('/^\d{1,8}(?:\.\d{1,2})?$/D', $amount)
            ? (int) round((float) $amount*100) : 0;
        $file = $_FILES['captura'] ?? null;
        $renewalError = '';
        if ($loan && $paymentKind === 'interest-renewal') {
            try {
                voucherRenewalPlan($loan, $cents, (new DateTimeImmutable('now', new DateTimeZone('America/Lima')))->format('Y-m-d'), $renewalDue);
            } catch (YapeVoucherException $error) { $renewalError = $error->getMessage(); }
        }
        if ($renewalError !== '') {
            $message = $renewalError;
        } elseif (!$loan || $cents < 1 || !$file || is_array($file['error'])
            || $file['error'] !== UPLOAD_ERR_OK || $file['size'] > 4000000 || $file['size'] < 1
            || !is_uploaded_file($file['tmp_name'])) {
            $message = 'Comprueba el préstamo, el monto y la imagen. Máximo 4 MB.';
        } else {
            $type = (new finfo(FILEINFO_MIME_TYPE))->file($file['tmp_name']);
            $dimensions = @getimagesize($file['tmp_name']);
            if (!in_array($type, ['image/jpeg','image/png','image/webp'], true) || $dimensions === false) {
                $message = 'Usa una captura JPG, PNG o WebP.';
            } else {
                $image = file_get_contents($file['tmp_name']);
                if (!is_string($image)) {
                    $message = 'No se pudo leer la captura. Inténtalo de nuevo.';
                } else {
                    $duplicate = $db->prepare('SELECT id FROM comprobantes_yape WHERE SHA2(imagen, 256)=? LIMIT 1');
                    $duplicate->execute([hash('sha256', $image)]);
                    if ($duplicate->fetchColumn()) {
                        $message = 'Este comprobante ya fue enviado. Revisa su estado antes de volver a subirlo.';
                    } else {
                        $analysis = null;
                        $automaticReviewFailed = false;
                        $uploadedAt = time();
                        if (!empty($config['yape_auto_ia_enabled'])) {
                            try {
                                $analysis = analyzeYapeVoucher($config, ['imagen'=>$image, 'imagen_tipo'=>$type]);
                                $paymentAt = yapeImageTimestamp($analysis);
                                if ($paymentAt === null) {
                                    $message = 'La captura debe mostrar claramente la fecha y hora del pago.';
                                } elseif ($paymentAt > $uploadedAt) {
                                    $message = 'La fecha u hora del comprobante es posterior al envío. Revísala.';
                                } elseif ($uploadedAt - $paymentAt > 600) {
                                    $message = 'Pasaron más de 10 minutos desde el pago. No se aceptó la captura.';
                                }
                                if ($message === '') {
                                    if (!is_string($analysis['amount'] ?? null)) {
                                        $message = 'No se pudo leer el monto del comprobante. Sube una captura más clara.';
                                    } elseif ((int) str_replace('.', '', $analysis['amount']) !== $cents) {
                                        $message = 'El monto leído no coincide con el monto que declaraste. Revisa el monto antes de enviarlo.';
                                    }
                                }
                            } catch (Throwable $error) {
                                error_log('Comprobante auto: '.get_class($error));
                                $analysis = null;
                                $automaticReviewFailed = true;
                            }
                        }
                        $voucherFingerprint = $analysis ? yapeVoucherFingerprint($analysis) : null;
                        if ($message === '' && $voucherFingerprint !== null) {
                            foreach ($data['loans'] ?? [] as $existingLoan) {
                                foreach ($existingLoan['payments'] ?? [] as $payment) {
                                    if (($payment['voucherFingerprint'] ?? null) === $voucherFingerprint) {
                                        $message = 'Este comprobante ya tiene un abono registrado.';
                                        break 2;
                                    }
                                }
                            }
                        }
                        if ($message === '' && $analysis && is_string($analysis['receipt'] ?? null)) {
                            $receipt = voucherReferenceKey($analysis['receipt']);
                            if (strlen($receipt) >= 6) {
                                foreach ($data['loans'] ?? [] as $existingLoan) {
                                    foreach ($existingLoan['payments'] ?? [] as $payment) {
                                        if (voucherReferenceKey((string) ($payment['voucherReference'] ?? '')) === $receipt) {
                                            $message = 'Ese número de operación ya está registrado. No vuelvas a subir el comprobante.';
                                            break 2;
                                        }
                                    }
                                }
                            }
                        }
                        if ($message === '') {
                            $insert = $db->prepare('INSERT INTO comprobantes_yape
                                (dni, prestamo_id, monto_centimos, imagen, imagen_tipo, tipo_pago, vencimiento_renovar) VALUES (?, ?, ?, ?, ?, ?, ?)');
                            $insert->execute([$dni, $loanId, $cents, $image, $type, $paymentKind, $renewalDue]);
                            $proofId = (int) $db->lastInsertId();
                            $registeredAutomatically = false;
                            if ($analysis && yapeImageMatches($analysis, $cents, $uploadedAt,
                                (string) ($config['yape_recipient_prefix'] ?? 'Diego San'))) {
                                try {
                                    registerYapePayment($db, $config, $proofId, $cents, $analysis['date'],
                                        $analysis['receipt'], $analysis['sender'] ?? '', true, $voucherFingerprint,
                                        voucherMethod($analysis) ?? 'yape');
                                    $registeredAutomatically = true;
                                } catch (Throwable $error) {
                                    error_log('Comprobante auto: '.get_class($error));
                                    $automaticReviewFailed = true;
                                }
                            }
                            header('Location: cliente.php?seccion=panel&enviado='.($registeredAutomatically ? 'auto' : ($automaticReviewFailed ? 'revision' : '1')), true, 303);
                            exit;
                        }
                    }
                }
            }
        }
    }
    if ($authenticated && $post && isset($_POST['request_loan'])) {
        $kind = $_POST['request_type'] ?? '';
        $frequency = $_POST['request_frequency'] ?? '';
        $amount = $_POST['requested_amount'] ?? '';
        $loanId = $_POST['refinance_loan'] ?? '';
        $depositMedium = $_POST['deposit_medium'] ?? '';
        $cents = is_string($amount) && preg_match('/^\d{1,8}(?:\.\d{1,2})?$/D', $amount)
            ? (int) round((float) $amount * 100) : 0;
        if (!in_array($kind, ['nuevo', 'refinanciar'], true)
            || !in_array($frequency, ['week', 'month'], true) || $cents < 1 || !is_string($loanId)
            || !in_array($depositMedium, ['yape', 'plin'], true)) {
            $message = 'Indica un monto válido y elige pago semanal o mensual.';
        } else {
            $db->beginTransaction();
            $row = $db->query('SELECT datos FROM registro WHERE id=1 FOR UPDATE')->fetch(PDO::FETCH_ASSOC);
            $current = json_decode($row['datos'] ?? '{}', true, 512, JSON_THROW_ON_ERROR);
            $currentFriends = array_values(array_filter($current['friends'] ?? [],
                static fn ($item) => ($item['dni'] ?? '') === $dni && ($item['person'] ?? '') === $friend['person']));
            $currentLoans = array_values(array_filter($current['loans'] ?? [],
                static fn ($item) => ($item['person'] ?? '') === $friend['person']));
            if (count($currentFriends) !== 1) {
                $message = 'No se pudo confirmar tu cuenta. Vuelve a entrar.';
            }
            $active = [];
            foreach ($currentLoans as $item) {
                $paid = array_sum(array_map(static fn ($payment) => ($payment['kind'] ?? '') === 'interest-renewal' ? 0 : (int) ($payment['amount'] ?? 0), $item['payments'] ?? []));
                $balance = max(0, (int) ($item['amount'] ?? 0) * (int) ($item['count'] ?? 0) - $paid);
                if ($balance > 0) $active[(string) ($item['id'] ?? '')] = $balance;
            }
            $deduction = 0;
            if ($kind === 'nuevo' && count($active) >= 2) {
                $message = 'Ya tienes dos préstamos activos. Primero cancela uno para solicitar otro.';
            } elseif ($kind === 'refinanciar') {
                $deduction = $active[$loanId] ?? 0;
                if ($deduction < 1) $message = 'Selecciona un préstamo con saldo pendiente.';
                elseif ($cents <= $deduction) $message = 'El monto solicitado debe ser mayor al saldo que se descontará.';
            }
            if ($message === '') {
                $pending = $db->prepare("SELECT id FROM solicitudes_prestamo WHERE dni=? AND tipo=? AND estado='pendiente' LIMIT 1");
                $pending->execute([$dni, $kind]);
                if ($pending->fetchColumn()) $message = 'Ya tienes una solicitud de este tipo pendiente de revisión.';
            }
            if ($message === '') {
                $qrQuery = $db->prepare('SELECT imagen, imagen_tipo FROM cliente_qr WHERE dni=? AND medio=?');
                $qrQuery->execute([$dni, $depositMedium]);
                $selectedQr = $qrQuery->fetch(PDO::FETCH_ASSOC);
                if (!$selectedQr) $message = 'Primero adjunta tu código QR de '.ucfirst($depositMedium).'.';
            }
            if ($message === '') {
                $insert = $db->prepare('INSERT INTO solicitudes_prestamo
                    (dni, nombre_cliente, tipo, frecuencia, prestamo_id, monto_centimos, saldo_descontar_centimos, diferencia_centimos,
                    deposito_medio, qr_imagen, qr_imagen_tipo)
                    VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
                $insert->execute([$dni, $friend['person'], $kind, $frequency,
                    $kind === 'refinanciar' ? $loanId : null, $cents, $deduction, $cents - $deduction,
                    $depositMedium, $selectedQr['imagen'], $selectedQr['imagen_tipo']]);
                $requestId = (int) $db->lastInsertId();
                $notify = $db->prepare("INSERT INTO whatsapp_outbox
                    (message_key, kind, loan_id, recipient) VALUES (?, 'request', ?, ?)");
                foreach (['51929961290', '51942480155'] as $recipient) {
                    $notify->execute([
                        hash('sha256', 'loan-request:'.$requestId.':'.$recipient),
                        'request:'.$requestId,
                        '+'.$recipient,
                    ]);
                }
                $db->commit();
                header('Location: cliente.php?seccion=panel&solicitud=recibida', true, 303);
                exit;
            }
            $db->rollBack();
        }
    }
    $loanRequests = [];
    $savedQr = [];
    if ($authenticated) {
        $qrRows = $db->prepare('SELECT medio FROM cliente_qr WHERE dni=?');
        $qrRows->execute([$dni]);
        $savedQr = array_fill_keys($qrRows->fetchAll(PDO::FETCH_COLUMN), true);
    }
    $requestsUnavailable = false;
    if ($authenticated && $section === 'panel') {
        try {
            $query = $db->prepare('SELECT id, tipo, frecuencia, monto_centimos, saldo_descontar_centimos,
                diferencia_centimos, estado, creado FROM solicitudes_prestamo
                WHERE dni=? ORDER BY creado DESC, id DESC LIMIT 10');
            $query->execute([$dni]);
            $loanRequests = $query->fetchAll(PDO::FETCH_ASSOC);
        } catch (PDOException $error) {
            if (!in_array($error->errorInfo[1] ?? null, [1054, 1146], true)) throw $error;
            $requestsUnavailable = true;
        }
    }
    $proofs = [];
    if ($authenticated && $section === 'enviados') {
        $query = $db->prepare('SELECT id, prestamo_id, monto_centimos, estado, creado, tipo_pago
            FROM comprobantes_yape WHERE dni=? ORDER BY creado DESC, id DESC');
        $query->execute([$dni]);
        $proofs = $query->fetchAll(PDO::FETCH_ASSOC);
    }
    $receivedProofs = [];
    $receivedUnavailable = false;
    if ($authenticated && $section === 'recibidos' && $loans) {
        $loanIds = array_column($loans, 'id');
        $placeholders = implode(',', array_fill(0, count($loanIds), '?'));
        try {
            $query = $db->prepare('SELECT id, prestamo_id, monto_centimos, medio, creado
                FROM comprobantes_desembolso WHERE prestamo_id IN ('.$placeholders.')
                ORDER BY creado DESC, id DESC');
            $query->execute($loanIds);
            $receivedProofs = $query->fetchAll(PDO::FETCH_ASSOC);
        } catch (PDOException $error) {
            if (($error->errorInfo[1] ?? null) !== 1146) throw $error;
            $receivedUnavailable = true;
        }
    }
} catch (Throwable $error) {
    error_log('Portal cliente: '.get_class($error));
    http_response_code(503);
    exit('El portal no está disponible en este momento.');
}
$totalBalance = 0;
$activeLoanCards = [];
$completedLoanCards = [];
$nextDue = null;
$today = (new DateTimeImmutable('now', new DateTimeZone('America/Lima')))->format('Y-m-d');
if ($authenticated) {
    foreach ($loans as $loanIndex => $loan) {
        $paid = array_sum(array_map(static fn ($payment) => ($payment['kind'] ?? '') === 'interest-renewal' ? 0 : (int) ($payment['amount'] ?? 0), $loan['payments'] ?? []));
        $balance = max(0, (int) $loan['amount'] * (int) $loan['count'] - $paid);
        $totalBalance += $balance;
        $installments = [];
        for ($i = 0; $i < $loan['count']; $i++) {
            $date = new DateTimeImmutable($loan['first']);
            if ($loan['frequency'] === 'week') {
                $date = $date->modify('+'.($i * 7).' days');
            } elseif ($loan['frequency'] === 'fortnight') {
                $date = $date->modify('+'.($i * 15).' days');
            } else {
                $base = (new DateTimeImmutable($date->format('Y-m-01')))->modify('+'.$i.' months');
                $date = $base->setDate((int) $base->format('Y'), (int) $base->format('n'),
                    min((int) $date->format('j'), (int) $base->format('t')));
            }
            $left = max(0, (int) $loan['amount'] - max(0, $paid - $i * (int) $loan['amount']));
            $due = voucherInstallmentDate($loan, $i);
            if ($left > 0 && ($nextDue === null || $due < $nextDue)) $nextDue = $due;
            $installments[] = ['number'=>$i+1,'date'=>$due,'amount'=>(int) $loan['amount'],'left'=>$left];
        }
        if ($balance > 0) $activeLoanCards[] = ['number'=>$loanIndex+1,'loan'=>$loan,'balance'=>$balance,'installments'=>$installments];
        else $completedLoanCards[] = ['number'=>$loanIndex+1,'loan'=>$loan,'balance'=>$balance,'installments'=>$installments];
    }
}
$shortDate = static function (?string $value): string {
    if ($value === null) return 'Sin cuotas pendientes';
    $months = [1=>'ene.',2=>'feb.',3=>'mar.',4=>'abr.',5=>'may.',6=>'jun.',
        7=>'jul.',8=>'ago.',9=>'set.',10=>'oct.',11=>'nov.',12=>'dic.'];
    $date = new DateTimeImmutable($value);
    return $date->format('j').' '.$months[(int) $date->format('n')];
};
?>
<!doctype html>
<html lang="es">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="theme-color" content="#edf6f3">
<title>Mis préstamos</title>
<style>
:root{color-scheme:light;--ink:#123142;--muted:#607781;--green:#087b6b;--green-dark:#056354;--line:#e2ece9;--bg:#edf6f3}
*{box-sizing:border-box}
body{margin:0;background:var(--bg);color:var(--ink);font:15px/1.5 system-ui,-apple-system,BlinkMacSystemFont,"Segoe UI",sans-serif}
button,input,select{font:inherit}
button{cursor:pointer}
main{width:min(100%,900px);margin:auto;padding:28px 20px 48px}
.topbar{display:flex;align-items:center;justify-content:space-between;gap:16px;margin-bottom:28px}
.brand{display:flex;align-items:center;gap:10px;font-weight:800;letter-spacing:-.025em}
.brand-mark{display:grid;place-items:center;width:37px;height:37px;border-radius:12px;background:var(--green);color:white;font-size:21px}
.client-signed-in main{width:calc(100% - 260px);max-width:1250px;margin:0 0 0 260px;padding:28px clamp(20px,3vw,42px) 48px;transition:margin-left .2s ease,width .2s ease}
.client-sidebar{position:fixed;inset:0 auto 0 0;z-index:40;display:flex;flex-direction:column;width:260px;padding:20px 14px;background:#132d38;color:#fff;transition:transform .2s ease}
.sidebar-brand{display:flex;align-items:center;gap:14px;padding:0 6px 28px;font-size:20px;font-weight:800;line-height:1.2;letter-spacing:-.025em}
.sidebar-brand .brand-mark{flex:none;width:48px;height:48px;background:#a8eadc;color:#123142}
.sidebar-nav{display:grid;gap:6px}
.sidebar-nav a{display:block;padding:13px 12px;border-radius:10px;color:#e7f4f2;font-size:15px;text-decoration:none}
.sidebar-nav a:hover,.sidebar-nav a[aria-current=page]{background:#254b58;color:#fff}
.sidebar-nav a[aria-current=page]{box-shadow:inset 4px 0 #80d5bc}
.sidebar-logout{margin-top:auto}
.sidebar-logout button{width:100%;border:0;border-radius:10px;padding:12px;background:#254b58;color:#fff;font-weight:750}
.sidebar-logout button:hover{background:#346273}
.menu-toggle{display:grid;place-items:center;flex:none;width:46px;height:46px;padding:0;border:0;border-radius:11px;background:#e2eeed;color:var(--ink);font-size:24px;line-height:1}
.menu-toggle:hover{background:#d5e7e3}
.topbar-current{margin-right:auto;font-size:18px;font-weight:750}
.sidebar-overlay[hidden]{display:none}
.client-signed-in.sidebar-collapsed .client-sidebar{transform:translateX(-100%)}
.client-signed-in.sidebar-collapsed main{width:100%;margin-left:0}
.menu-toggle:focus-visible,.sidebar-nav a:focus-visible,.sidebar-logout button:focus-visible{outline:3px solid #80d5bc;outline-offset:2px}
.eyebrow{margin:0 0 4px;color:var(--green-dark);font-size:12px;font-weight:800;letter-spacing:.09em;text-transform:uppercase}
h1,h2,h3,p{margin-top:0}
h1{font-size:clamp(25px,5vw,34px);line-height:1.15;letter-spacing:-.04em;margin-bottom:8px}
h2{font-size:19px;line-height:1.25;letter-spacing:-.025em;margin-bottom:5px}
h3{font-size:16px;line-height:1.3;margin-bottom:0}
.intro{margin-bottom:22px}
.intro p:last-child,.section-subtitle,.hint{color:var(--muted)}
.intro p:last-child{margin-bottom:0}
.proof-link:focus-visible{outline:3px solid #80d5bc;outline-offset:2px}
.stats{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:12px;margin-bottom:30px}
.stat{background:#fff;border:1px solid var(--line);border-radius:17px;padding:18px 20px;box-shadow:0 5px 18px rgba(24,68,58,.035)}
.stat::before{content:"";display:block;width:30px;height:4px;border-radius:5px;background:#80d5bc;margin-bottom:14px}
.stat:nth-child(2)::before{background:#f6bd8f}
.stat-label{display:block;color:var(--muted);font-size:12px;font-weight:650;margin-bottom:4px}
.stat strong{display:block;font-size:clamp(21px,4vw,27px);line-height:1.2;letter-spacing:-.035em}
.section-heading{display:flex;justify-content:space-between;align-items:baseline;gap:12px;margin:0 0 12px}
.section-heading span{font-size:13px;color:var(--muted)}
.loan-grid{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:14px}
.loan-card,.panel{background:white;border:1px solid var(--line);border-radius:18px;box-shadow:0 5px 18px rgba(24,68,58,.035)}
.loan-card{overflow:hidden;margin-bottom:12px}
.loan-grid .loan-card{margin-bottom:0;min-width:0}
.loan-grid .loan-card:only-child{grid-column:1/-1}
.request-panel{margin-top:20px}
.request-actions{display:flex;flex-wrap:wrap;gap:10px;margin:16px 0}
.request-actions button,.request-choice summary{display:inline-block;border:1px solid var(--green);border-radius:10px;padding:10px 15px;background:#fff;color:var(--green-dark);font-weight:750;cursor:pointer;list-style:none}
.request-choice summary::-webkit-details-marker{display:none}
.request-choice[open]{flex-basis:100%}
.request-choice[open] summary{background:var(--green);color:#fff}
.request-choice form{margin-top:16px}
.request-actions button:disabled{opacity:.5;cursor:not-allowed}
.request-note{padding:12px 14px;border-radius:10px;background:#eef7f4;color:var(--ink)}
.request-history{margin:20px 0 0;padding-left:20px}
.request-history li{margin-bottom:8px}
.recent-requests{margin-top:18px}
.recent-requests summary{display:inline-block;border:1px solid var(--green);border-radius:10px;padding:10px 15px;background:#fff;color:var(--green-dark);font-weight:750;cursor:pointer;list-style:none}
.recent-requests summary::-webkit-details-marker{display:none}
.recent-requests summary:focus-visible{outline:3px solid var(--green);outline-offset:3px}
.recent-requests[open] summary{background:var(--green);color:#fff}
.qr-grid{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:16px}
.qr-grid form{min-width:0}
.request-result{font-weight:750;color:var(--green-dark)}
.loan-head{padding:18px 20px;display:flex;justify-content:space-between;gap:12px;align-items:start;background:#fbfefd}
.loan-head p{color:var(--muted);font-size:13px;margin:4px 0 0}
.loan-balance{text-align:right;white-space:nowrap}
.loan-balance small{display:block;color:var(--muted);font-size:11px}
.loan-balance strong{display:block;font-size:17px}
.loan-refinance-info{margin:0;padding:12px 20px;background:#eef8f4;color:var(--ink);font-size:13px}
.installments{list-style:none;margin:0;padding:0 20px}
.installment{display:flex;align-items:center;justify-content:space-between;gap:14px;padding:14px 0;border-top:1px solid #edf2f0}
.installment-main{min-width:0}
.installment-main strong{display:block;font-size:14px}
.installment-main small{display:block;color:var(--muted);font-size:12px;margin-top:2px}
.installment-side{text-align:right;flex:none}
.installment-side strong{display:block;font-size:14px}
.badge{display:inline-block;border-radius:99px;padding:2px 8px;font-size:11px;font-weight:750;margin-top:4px}
.badge-paid,.badge-approved{background:#e2f6e9;color:#217447}
.badge-pending{background:#fff0df;color:#9a5a17}
.badge-overdue,.badge-rejected{background:#fde9e5;color:#a83e2e}
.panel{padding:22px;margin-top:17px}
.section-subtitle{font-size:13px;margin:0 0 18px}
.fields{display:grid;grid-template-columns:1fr 1fr;gap:12px}
label{display:block;font-size:13px;font-weight:700;margin-bottom:15px}
input,select{display:block;width:100%;min-height:46px;margin-top:7px;padding:10px 12px;border:1px solid #cddedb;border-radius:10px;background:white;color:var(--ink);outline:none}
input:focus,select:focus{border-color:var(--green);box-shadow:0 0 0 3px rgba(8,123,107,.12)}
input[type=file]{padding:10px;background:#f9fcfb;border-style:dashed}
input[type=file]::file-selector-button{border:0;border-radius:7px;background:#e3f2ed;color:var(--green-dark);font:inherit;font-weight:700;padding:7px 10px;margin-right:10px}
.hint{font-size:12px;font-weight:400;margin:5px 0 0}
.primary{display:block;width:100%;min-height:46px;border:0;border-radius:10px;background:var(--green);color:#fff;font-weight:800}
.primary:hover{background:var(--green-dark)}
.primary:disabled{background:#a7c6bd;cursor:not-allowed}
.alert{border-radius:11px;padding:12px 14px;margin:0 0 16px;font-size:13px;font-weight:650}
.alert-success{background:#dff4e9;color:#176544}
.alert-error{background:#fdebe6;color:#a33f2b}
.proof-list{list-style:none;padding:0;margin:0}
.proof-list li{display:flex;align-items:center;justify-content:space-between;gap:12px;padding:12px 0;border-top:1px solid #edf2f0}
.proof-list li:first-child{border-top:0}
.proof-list strong{font-size:14px}
.proof-list small{display:block;color:var(--muted);font-size:12px}
.proof-list .proof-side{display:flex;align-items:center;gap:10px;flex-wrap:wrap;justify-content:flex-end}
.proof-link{display:inline-block;color:var(--green-dark);font-size:13px;font-weight:750;text-decoration:underline}
.capture-preview{box-sizing:border-box;width:min(720px,calc(100vw - 24px));max-width:none;max-height:calc(100vh - 24px);max-height:calc(100dvh - 24px);padding:16px;border:1px solid var(--line);border-radius:16px;background:#fff;box-shadow:0 12px 36px #102b3440}
.capture-preview::backdrop{background:#102b34b8}
.capture-preview-header{display:flex;align-items:center;justify-content:space-between;gap:12px;margin-bottom:12px}
.capture-preview-header h2{margin:0}
.capture-preview-close{border:0;border-radius:9px;padding:9px 14px;background:var(--green);color:#fff;font:inherit;font-weight:750;cursor:pointer}
.capture-preview img{display:block;max-width:100%;max-height:calc(100vh - 104px);max-height:calc(100dvh - 104px);width:auto;height:auto;margin:auto;object-fit:contain}
.empty{padding:14px;border-radius:11px;background:#f7faf9;color:var(--muted);font-size:13px}
.login-wrap{max-width:430px;margin:9vh auto 0}
.login-wrap .panel{padding:28px}
.login-wrap .primary{margin-top:20px}
footer{text-align:center;color:#81959b;font-size:11px;margin-top:22px}
@media(max-width:900px){.client-signed-in main,.client-signed-in.sidebar-collapsed main{width:100%;max-width:none;margin-left:0}.client-sidebar,.client-signed-in.sidebar-collapsed .client-sidebar{transform:translateX(-100%)}.client-signed-in.sidebar-open .client-sidebar{transform:translateX(0)}.sidebar-overlay:not([hidden]){position:fixed;inset:0;z-index:35;display:block;background:#0b243198}}
@media(max-width:720px){.loan-grid,.qr-grid{grid-template-columns:1fr}}
@media(max-width:580px){main,.client-signed-in main,.client-signed-in.sidebar-collapsed main{padding:18px 12px 34px}.topbar{margin-bottom:25px}.stats{gap:8px;margin-bottom:26px}.stat{padding:14px}.stat::before{margin-bottom:10px}.loan-head{padding:16px}.installments{padding:0 16px}.panel{padding:18px}.fields{grid-template-columns:1fr;gap:0}.loan-balance strong{font-size:15px}.topbar-current{font-size:16px}}
</style>
</head>
<body class="<?= $authenticated ? 'client-signed-in' : 'client-guest' ?>">
<?php if ($authenticated): ?>
<aside class="client-sidebar" id="client-sidebar" data-client-sidebar aria-label="Menú de clientes">
  <div class="sidebar-brand"><span class="brand-mark" aria-hidden="true">S/</span><span>Mis préstamos</span></div>
  <nav class="sidebar-nav" aria-label="Secciones de tu cuenta">
    <a href="cliente.php?seccion=panel" <?= $section === 'panel' ? 'aria-current="page"' : '' ?>>Panel principal</a>
    <a href="cliente.php?seccion=enviados" <?= $section === 'enviados' ? 'aria-current="page"' : '' ?>>Comprobantes enviados</a>
    <a href="cliente.php?seccion=recibidos" <?= $section === 'recibidos' ? 'aria-current="page"' : '' ?>>Comprobantes recibidos</a>
    <a href="cliente.php?seccion=finalizados" <?= $section === 'finalizados' ? 'aria-current="page"' : '' ?>>Préstamos finalizados</a>
  </nav>
  <form class="sidebar-logout" method="post"><input type="hidden" name="token" value="<?= $escape($_SESSION['token']) ?>"><button name="logout" value="1">Salir</button></form>
</aside>
<div class="sidebar-overlay" data-sidebar-overlay hidden></div>
<?php endif; ?>
<main>
<header class="topbar">
  <?php if ($authenticated): ?><button class="menu-toggle" type="button" data-sidebar-toggle aria-label="Mostrar u ocultar menú" aria-controls="client-sidebar" aria-expanded="true"><span aria-hidden="true">☰</span></button><span class="topbar-current"><?= $escape(['panel'=>'Panel principal','enviados'=>'Comprobantes enviados','recibidos'=>'Comprobantes recibidos','finalizados'=>'Préstamos finalizados'][$section]) ?></span>
  <?php else: ?><div class="brand"><span class="brand-mark" aria-hidden="true">S/</span><span>Mis préstamos</span></div><?php endif; ?>
</header>
<?php if (!$authenticated): ?>
<div class="login-wrap">
  <section class="panel">
    <p class="eyebrow">Acceso de clientes</p>
    <h1>Consulta tus préstamos</h1>
    <p class="section-subtitle">Ingresa con tu DNI y tu clave de acceso.</p>
    <?php if ($message): ?><p class="alert alert-error" role="alert"><?= $escape($message) ?></p><?php endif; ?>
    <form method="post">
      <input type="hidden" name="token" value="<?= $escape($_SESSION['token']) ?>">
      <label>DNI<input name="dni" inputmode="numeric" pattern="[0-9]{8}" maxlength="8" autocomplete="username" placeholder="8 dígitos" required></label>
      <label>Clave de acceso<input name="clave" type="password" autocomplete="current-password" required></label>
      <button class="primary" name="login" value="1">Ingresar</button>
    </form>
  </section>
</div>
<?php else: ?>
<div class="intro">
  <p class="eyebrow">Tu espacio personal</p>
  <h1>Hola, <?= $escape($friend['person']) ?></h1>
  <p>Revisa tus cuotas y envía tus comprobantes de pago.</p>
</div>
<?php if ($section === 'panel'): ?>
<div class="stats" aria-label="Resumen de tus préstamos">
  <div class="stat"><span class="stat-label">Deuda pendiente</span><strong><?= $money((int) $totalBalance) ?></strong></div>
  <div class="stat"><span class="stat-label">Vencimiento más cercano</span><strong><?= $escape($shortDate($nextDue)) ?></strong></div>
</div>
<section aria-labelledby="loans-title">
  <div class="section-heading"><h2 id="loans-title">Mis préstamos</h2><span><?= count($activeLoanCards) ?> <?= count($activeLoanCards) === 1 ? 'préstamo' : 'préstamos' ?></span></div>
  <?php if (!$activeLoanCards): ?><p class="empty">No tienes préstamos con saldo pendiente.</p><?php endif; ?>
  <div class="loan-grid">
  <?php foreach ($activeLoanCards as $card): ?>
  <?php $frequencyLabel = ['week'=>'Semanal','fortnight'=>'Quincenal','month'=>'Mensual'][$card['loan']['frequency']] ?? 'Préstamo'; ?>
  <article class="loan-card">
    <div class="loan-head">
      <div><h3>Préstamo <?= $card['number'] ?> · <?= $escape($frequencyLabel) ?></h3><p><?= count($card['installments']) ?> cuotas de <?= $money((int) $card['loan']['amount']) ?></p></div>
      <div class="loan-balance"><small>Saldo pendiente</small><strong><?= $money((int) $card['balance']) ?></strong></div>
    </div>
    <?php if (isset($card['loan']['refinance'])): ?><p class="loan-refinance-info">Refinanciamiento: <?= $money((int) $card['loan']['refinance']['settled']) ?> del préstamo anterior se compensaron y recibiste <?= $money((int) $card['loan']['refinance']['disbursed']) ?>. El préstamo nuevo es de <?= $money((int) $card['loan']['principal']) ?>.</p><?php endif; ?>
    <ol class="installments">
      <?php foreach ($card['installments'] as $installment): ?>
      <?php $isPaid = $installment['left'] === 0; $isOverdue = !$isPaid && $installment['date'] < $today; ?>
      <li class="installment">
        <div class="installment-main"><strong>Cuota <?= $installment['number'] ?></strong><small>Vence <?= $escape((new DateTimeImmutable($installment['date']))->format('d/m/Y')) ?></small></div>
        <div class="installment-side"><strong><?= $money($isPaid ? $installment['amount'] : $installment['left']) ?></strong><span class="badge <?= $isPaid ? 'badge-paid' : ($isOverdue ? 'badge-overdue' : 'badge-pending') ?>"><?= $isPaid ? 'Pagada' : ($isOverdue ? 'Vencida' : 'Pendiente') ?></span></div>
      </li>
      <?php endforeach; ?>
    </ol>
  </article>
  <?php endforeach; ?>
  </div>
</section>
<section class="panel" aria-labelledby="qr-title">
  <h2 id="qr-title">Mis códigos QR para recibir préstamos</h2>
  <?php if (isset($_GET['qr_guardado'])): ?><p class="alert alert-success">Código QR guardado.</p><?php endif; ?>
  <?php if ($message && isset($_POST['save_qr'])): ?><p class="alert alert-error"><?= $escape($message) ?></p><?php endif; ?>
  <p class="section-subtitle">Adjunta tu QR de Yape y tu QR de Plin. Podrás elegir uno al solicitar un préstamo.</p>
  <div class="qr-grid">
  <?php foreach (['yape'=>'Yape', 'plin'=>'Plin'] as $medium=>$label): ?>
  <form method="post" enctype="multipart/form-data">
    <input type="hidden" name="token" value="<?= $escape($_SESSION['token']) ?>">
    <input type="hidden" name="save_qr" value="<?= $medium ?>">
    <label>QR de <?= $label ?><input type="file" name="qr_image" accept="image/jpeg,image/png" required></label>
    <?php if (isset($savedQr[$medium])): ?><p><a href="cliente.php?qr=<?= $medium ?>" target="_blank" rel="noopener noreferrer">Ver QR guardado de <?= $label ?></a></p><?php endif; ?>
    <button type="submit">Guardar QR de <?= $label ?></button>
  </form>
  <?php endforeach; ?>
  </div>
</section>
<section class="panel request-panel" aria-labelledby="request-title">
  <h2 id="request-title">Solicitar un préstamo</h2>
  <p class="section-subtitle">Puedes tener como máximo dos préstamos activos. Las solicitudes quedan pendientes de revisión.</p>
  <?php if (($_GET['solicitud'] ?? '') === 'recibida'): ?><p class="alert alert-success" role="status">Recibimos tu solicitud. Revisaremos los datos antes de confirmar el préstamo.</p><?php endif; ?>
  <?php if ($requestsUnavailable): ?><p class="alert alert-error" role="alert">Las solicitudes todavía no están disponibles. Contacta al administrador.</p><?php else: ?>
  <?php if ($message && isset($_POST['request_loan'])): ?><p class="alert alert-error" role="alert"><?= $escape($message) ?></p><?php endif; ?>
  <?php if (count($activeLoanCards) >= 2): ?><p class="hint">Tienes dos préstamos activos; podrás solicitar uno nuevo cuando canceles al menos uno.</p><?php endif; ?>
  <div class="request-actions" aria-label="Tipo de solicitud">
  <?php if (count($activeLoanCards) >= 2): ?><button type="button" disabled>Solicitar nuevo préstamo</button><?php else: ?>
  <details class="request-choice" <?= ($_POST['request_type'] ?? '') === 'nuevo' ? 'open' : '' ?>><summary>Solicitar nuevo préstamo</summary>
  <form method="post">
    <input type="hidden" name="token" value="<?= $escape($_SESSION['token']) ?>">
    <input type="hidden" name="request_loan" value="1">
    <input type="hidden" name="request_type" value="nuevo">
    <label>Monto que deseas solicitar (S/)<input name="requested_amount" type="number" inputmode="decimal" min="0.01" max="99999999.99" step="0.01" placeholder="0.00" required></label>
    <label>Tipo de pago<select name="request_frequency" required><option value="">Selecciona una opción</option><option value="week">Semanal</option><option value="month">Mensual</option></select></label>
    <label>Recibir depósito por<select name="deposit_medium" required><option value="">Selecciona una opción</option><option value="yape" <?= isset($savedQr['yape']) ? '' : 'disabled' ?>>Yape<?= isset($savedQr['yape']) ? '' : ' · adjunta primero tu QR' ?></option><option value="plin" <?= isset($savedQr['plin']) ? '' : 'disabled' ?>>Plin<?= isset($savedQr['plin']) ? '' : ' · adjunta primero tu QR' ?></option></select></label>
    <p class="hint">Enviaremos tu solicitud para revisión. El préstamo se registrará cuando acordemos sus condiciones.</p>
    <button class="primary" type="submit">Enviar solicitud</button>
  </form></details><?php endif; ?>
  <?php if (!$activeLoanCards): ?><button type="button" disabled>Refinanciar préstamo</button><?php else: ?>
  <details class="request-choice" <?= ($_POST['request_type'] ?? '') === 'refinanciar' ? 'open' : '' ?>><summary>Refinanciar préstamo</summary>
  <form method="post">
    <input type="hidden" name="token" value="<?= $escape($_SESSION['token']) ?>">
    <input type="hidden" name="request_loan" value="1">
    <input type="hidden" name="request_type" value="refinanciar">
    <p class="request-note">Al refinanciar, el saldo pendiente del préstamo elegido se descuenta del nuevo monto acordado. Recibirás solo la diferencia. Por ejemplo, si solicitas S/ 100 y debes S/ 30, recibirías S/ 70. El préstamo actual sigue vigente hasta que se apruebe y registre la operación.</p>
    <label>Préstamo que deseas refinanciar
      <select name="refinance_loan" data-refinance-loan required>
        <?php foreach ($activeLoanCards as $card): ?><option value="<?= $escape($card['loan']['id']) ?>" data-balance="<?= (int) $card['balance'] ?>">Préstamo <?= (int) $card['number'] ?> · Saldo <?= $money((int) $card['balance']) ?></option><?php endforeach; ?>
      </select>
    </label>
    <label>Nuevo monto total solicitado (S/)<input name="requested_amount" data-refinance-amount type="number" inputmode="decimal" min="0.01" max="99999999.99" step="0.01" placeholder="0.00" required></label>
    <label>Tipo de pago<select name="request_frequency" required><option value="">Selecciona una opción</option><option value="week">Semanal</option><option value="month">Mensual</option></select></label>
    <label>Recibir depósito por<select name="deposit_medium" required><option value="">Selecciona una opción</option><option value="yape" <?= isset($savedQr['yape']) ? '' : 'disabled' ?>>Yape<?= isset($savedQr['yape']) ? '' : ' · adjunta primero tu QR' ?></option><option value="plin" <?= isset($savedQr['plin']) ? '' : 'disabled' ?>>Plin<?= isset($savedQr['plin']) ? '' : ' · adjunta primero tu QR' ?></option></select></label>
    <p class="request-result" data-refinance-result aria-live="polite">Indica el nuevo monto para ver la diferencia a recibir.</p>
    <button class="primary" type="submit">Enviar solicitud de refinanciamiento</button>
  </form></details><?php endif; ?>
  </div>
  <?php if ($loanRequests): ?><details class="recent-requests"><summary>Solicitudes recientes (<?= count($loanRequests) ?>)</summary><ul class="request-history">
    <?php foreach ($loanRequests as $request): ?><li><?= $escape($request['tipo'] === 'nuevo' ? 'Nuevo préstamo' : 'Refinanciamiento') ?> de <?= $money((int) $request['monto_centimos']) ?> · <?= $escape(['week'=>'Semanal','month'=>'Mensual'][$request['frecuencia']] ?? 'Frecuencia no indicada') ?> · <?= $escape(ucfirst((string) $request['estado'])) ?> · <?= $escape((new DateTimeImmutable($request['creado']))->format('d/m/Y')) ?></li><?php endforeach; ?>
  </ul></details><?php endif; ?>
  <?php endif; ?>
</section>
<?php if (($_GET['enviado'] ?? '') === 'auto'): ?><p class="alert alert-success" role="status">Tu captura pasó la revisión automática y registramos el abono. Revisa el saldo actualizado.</p>
<?php elseif (($_GET['enviado'] ?? '') === 'revision'): ?><p class="alert alert-success" role="status">Recibimos tu captura. La revisión automática no terminó; la revisaremos manualmente.</p>
<?php elseif (isset($_GET['enviado'])): ?><p class="alert alert-success" role="status">Recibimos tu captura. Está pendiente de revisión.</p><?php endif; ?>
<?php if ($message && !isset($_POST['request_loan'])): ?><p class="alert alert-error" role="alert"><?= $escape($message) ?></p><?php endif; ?>
<section class="panel" aria-labelledby="upload-title">
  <p class="eyebrow">Pagos</p>
  <h2 id="upload-title">Enviar comprobante de Yape o Plin</h2>
  <p class="section-subtitle">Indica el préstamo y el monto. Al adjuntar la captura, se analizará y enviará automáticamente.</p>
  <form method="post" action="cliente.php?seccion=panel" enctype="multipart/form-data" data-yape-upload>
    <input type="hidden" name="token" value="<?= $escape($_SESSION['token']) ?>">
    <input type="hidden" name="upload" value="1">
    <div class="fields">
      <label>Préstamo
        <select name="prestamo" required>
          <?php foreach ($activeLoanCards as $card): ?>
          <option value="<?= $escape($card['loan']['id']) ?>">Préstamo <?= $card['number'] ?> · Prestado <?= $money((int) $card['loan']['principal']) ?> · Saldo <?= $money((int) $card['balance']) ?> · <?= $escape(['week'=>'Semanal','fortnight'=>'Quincenal','month'=>'Mensual'][$card['loan']['frequency']] ?? 'Cuotas') ?> · Abono normal</option>
          <?php $interest = voucherRenewalInterest($card['loan']); if ($interest !== null): ?>
          <option value="<?= $escape('renew:'.voucherRenewalBaseDate($card['loan']).':'.$card['loan']['id']) ?>" data-interest="<?= $interest ?>" data-period="<?= $escape($card['loan']['frequency']) ?>" data-extension="<?= voucherWeeklyExtension($card['loan']) ? '1' : '0' ?>">Préstamo <?= $card['number'] ?> · Prestado <?= $money((int) $card['loan']['principal']) ?> · Saldo <?= $money((int) $card['balance']) ?> · Interés <?= $money($interest) ?> · Renovar <?= $card['loan']['frequency'] === 'week' ? 'una semana' : 'un mes' ?></option>
          <?php endif; endforeach; ?>
        </select>
      </label>
      <label>Monto enviado (S/)
        <input name="monto" type="number" inputmode="decimal" min="0.01" max="99999999.99" step="0.01" placeholder="0.00" required>
      </label>
    </div>
    <label>Captura de Yape o Plin
      <input name="captura" type="file" accept="image/jpeg,image/png,image/webp" required>
      <span class="hint">JPG, PNG o WebP · máximo 4 MB</span>
    </label>
    <p class="hint" data-renewal-hint hidden></p>
    <p class="hint" data-yape-status role="status" aria-live="polite">La captura debe mostrar fecha y hora del pago y enviarse dentro de los 10 minutos.</p>
    <button class="primary" type="submit" <?= !$activeLoanCards ? 'disabled' : '' ?>>Enviar comprobante</button>
  </form>
</section>
<?php elseif ($section === 'enviados'): ?>
<section class="panel" aria-labelledby="proofs-title">
  <h2 id="proofs-title">Comprobantes enviados</h2>
  <p class="section-subtitle">Aquí puedes seguir el estado de tus envíos.</p>
  <?php if (!$proofs): ?><p class="empty">Aún no enviaste comprobantes.</p><?php endif; ?>
  <ul class="proof-list">
    <?php foreach ($proofs as $proof): ?>
    <?php $status = (string) $proof['estado']; $statusClass = in_array($status, ['verificado','auto_ia'], true) ? 'badge-approved' : ($status === 'rechazado' ? 'badge-rejected' : 'badge-pending'); ?>
    <li><div><strong><?= $money((int) $proof['monto_centimos']) ?></strong><small><?= ($proof['tipo_pago'] ?? '') === 'interest-renewal' ? 'Interés y renovación' : 'Abono normal' ?></small><small><?= $escape((new DateTimeImmutable($proof['creado']))->format('d/m/Y · H:i')) ?></small></div><div class="proof-side"><span class="badge <?= $statusClass ?>"><?= $escape($status === 'auto_ia' ? 'Registrado por IA' : ucfirst($status)) ?></span><a class="proof-link" href="cliente.php?imagen_enviada=<?= (int) $proof['id'] ?>" target="_blank" rel="noopener noreferrer" data-capture-preview>Ver captura</a><a class="proof-link" href="cliente.php?imagen_enviada=<?= (int) $proof['id'] ?>&amp;descargar=1">Descargar</a></div></li>
    <?php endforeach; ?>
  </ul>
</section>
<?php elseif ($section === 'recibidos'): ?>
<section class="panel" aria-labelledby="received-title">
  <h2 id="received-title">Comprobantes recibidos</h2>
  <p class="section-subtitle">Capturas de Yape o Plin asociadas al dinero entregado en tus préstamos.</p>
  <?php if ($receivedUnavailable): ?><p class="empty">Los comprobantes recibidos todavía no están disponibles.</p>
  <?php elseif (!$receivedProofs): ?><p class="empty">Todavía no hay comprobantes de desembolso para tus préstamos.</p>
  <?php else: ?><ul class="proof-list">
    <?php foreach ($receivedProofs as $proof): ?>
    <?php $imageUrl = 'cliente.php?imagen_recibida='.(int) $proof['id']; ?>
    <li><div><strong><?= $money((int) $proof['monto_centimos']) ?></strong><small><?= $escape((new DateTimeImmutable($proof['creado']))->format('d/m/Y · H:i')) ?></small></div><div class="proof-side"><a class="proof-link" href="<?= $escape($imageUrl) ?>" target="_blank" rel="noopener noreferrer" data-capture-preview>Ver captura</a><a class="proof-link" href="<?= $escape($imageUrl) ?>&amp;descargar=1">Descargar</a></div></li>
    <?php endforeach; ?>
  </ul><?php endif; ?>
</section>
<?php else: ?>
<section aria-labelledby="completed-title">
  <div class="section-heading"><h2 id="completed-title">Préstamos finalizados</h2><span><?= count($completedLoanCards) ?> <?= count($completedLoanCards) === 1 ? 'préstamo' : 'préstamos' ?></span></div>
  <?php if (!$completedLoanCards): ?><p class="empty">Todavía no tienes préstamos finalizados.</p><?php endif; ?>
  <div class="loan-grid">
  <?php foreach ($completedLoanCards as $card): ?>
  <?php $frequencyLabel = ['week'=>'Semanal','fortnight'=>'Quincenal','month'=>'Mensual'][$card['loan']['frequency']] ?? 'Préstamo'; ?>
  <article class="loan-card">
    <div class="loan-head">
      <div><h3>Préstamo <?= $card['number'] ?> · <?= $escape($frequencyLabel) ?></h3><p><?= count($card['installments']) ?> cuotas de <?= $money((int) $card['loan']['amount']) ?></p></div>
      <div class="loan-balance"><small>Saldo pendiente</small><strong><?= $money((int) $card['balance']) ?></strong></div>
    </div>
    <?php if (isset($card['loan']['refinance'])): ?><p class="loan-refinance-info">Refinanciamiento: <?= $money((int) $card['loan']['refinance']['settled']) ?> del préstamo anterior se compensaron y recibiste <?= $money((int) $card['loan']['refinance']['disbursed']) ?>. El préstamo nuevo es de <?= $money((int) $card['loan']['principal']) ?>.</p><?php endif; ?>
    <ol class="installments">
      <?php foreach ($card['installments'] as $installment): ?>
      <li class="installment">
        <div class="installment-main"><strong>Cuota <?= $installment['number'] ?></strong><small>Vence <?= $escape((new DateTimeImmutable($installment['date']))->format('d/m/Y')) ?></small></div>
        <div class="installment-side"><strong><?= $money($installment['amount']) ?></strong><span class="badge badge-paid">Pagada</span></div>
      </li>
      <?php endforeach; ?>
    </ol>
  </article>
  <?php endforeach; ?>
  </div>
</section>
<?php endif; ?>
<?php endif; ?>
<?php if ($authenticated): ?><dialog class="capture-preview" data-capture-dialog aria-labelledby="capture-preview-title"><div class="capture-preview-header"><h2 id="capture-preview-title">Captura del comprobante</h2><button type="button" class="capture-preview-close" data-capture-close>Cerrar</button></div><img data-capture-image alt="Captura de Yape o Plin"></dialog><?php endif; ?>
<footer>Tus datos y comprobantes son privados.</footer>
</main><script src="cliente-upload.js?v=<?= (int) filemtime(__DIR__.'/cliente-upload.js') ?>" defer></script></body></html>
