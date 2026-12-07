<?php
declare(strict_types=1);

header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
header('Content-Type: application/json; charset=utf-8');
if (empty($_SERVER['HTTPS']) || $_SERVER['HTTPS'] === 'off') {
    http_response_code(403);
    exit;
}
$path = dirname(__DIR__, 2).'/prestamos-config.php';
$config = is_readable($path) ? require $path : [];
require_once __DIR__.'/prestamos-yape-service.php';
$user = $config['login_user'] ?? '';
$password = $config['login_password'] ?? '';
if (!is_string($user) || !is_string($password) || strlen($password) < 12) {
    http_response_code(503);
    exit;
}
session_name('prestamos_session');
ini_set('session.use_strict_mode', '1');
session_set_cookie_params(['secure'=>true,'httponly'=>true,'samesite'=>'Strict']);
session_start();
$version = hash('sha256', $user."\0".$password);
if (!isset($_SESSION['auth'], $_SESSION['seen'])
    || !hash_equals($_SESSION['auth'], $version) || time()-$_SESSION['seen'] >= 28800) {
    http_response_code(401);
    exit;
}
$_SESSION['seen'] = time();
$token = $_SESSION['token'] ?? '';
session_write_close();
try {
    $db = new PDO('mysql:host='.$config['host'].';dbname='.$config['database'].';charset=utf8mb4',
        $config['user'], $config['password'],
        [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES=>false]);
    $action = $_GET['action'] ?? '';
    if ($action === 'request-qr' && $_SERVER['REQUEST_METHOD'] === 'GET') {
        $id = filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT);
        if (!$id) { http_response_code(400); exit; }
        $query = $db->prepare('SELECT qr_imagen, qr_imagen_tipo FROM solicitudes_prestamo WHERE id=?');
        $query->execute([$id]);
        $qr = $query->fetch(PDO::FETCH_ASSOC);
        if (!$qr || !is_string($qr['qr_imagen']) || !in_array($qr['qr_imagen_tipo'], ['image/jpeg', 'image/png'], true)) {
            http_response_code(404); exit;
        }
        header('Content-Type: '.$qr['qr_imagen_tipo']);
        header('Content-Disposition: inline; filename="qr-solicitud-'.$id.'"');
        echo $qr['qr_imagen'];
        exit;
    }
    if ($action === 'image' && $_SERVER['REQUEST_METHOD'] === 'GET') {
        $id = filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT);
        if (!$id) { http_response_code(400); exit; }
        $query = $db->prepare('SELECT imagen, imagen_tipo FROM comprobantes_yape WHERE id=?');
        $query->execute([$id]);
        $image = $query->fetch(PDO::FETCH_ASSOC);
        if (!$image) { http_response_code(404); exit; }
        header('Content-Type: '.$image['imagen_tipo']);
        header('Content-Disposition: inline; filename="comprobante-'.$id.'"');
        echo $image['imagen'];
        exit;
    }
    if ($action === 'list' && $_SERVER['REQUEST_METHOD'] === 'GET') {
        $rows = $db->query('SELECT id, dni, prestamo_id, monto_centimos, estado, creado, revisado, tipo_pago, vencimiento_renovar
            FROM comprobantes_yape ORDER BY creado DESC, id DESC LIMIT 300')->fetchAll(PDO::FETCH_ASSOC);
        echo json_encode($rows, JSON_THROW_ON_ERROR);
        exit;
    }
    if ($action === 'loan-request-count' && $_SERVER['REQUEST_METHOD'] === 'GET') {
        $count = (int) $db->query("SELECT COUNT(*) FROM solicitudes_prestamo WHERE estado='pendiente'")->fetchColumn();
        echo json_encode(['pending'=>$count], JSON_THROW_ON_ERROR);
        exit;
    }
    if ($action === 'loan-requests' && $_SERVER['REQUEST_METHOD'] === 'GET') {
        $rows = $db->query("SELECT id, dni, nombre_cliente, tipo, frecuencia, prestamo_id, monto_centimos,
            saldo_descontar_centimos, diferencia_centimos, deposito_medio,
            (qr_imagen IS NOT NULL) AS tiene_qr, estado, creado, revisado
            FROM solicitudes_prestamo ORDER BY (estado = 'pendiente') DESC, creado DESC, id DESC LIMIT 300")
            ->fetchAll(PDO::FETCH_ASSOC);
        echo json_encode($rows, JSON_THROW_ON_ERROR);
        exit;
    }
    if ($action === 'access-list' && $_SERVER['REQUEST_METHOD'] === 'GET') {
        $key = hash_hkdf('sha256', (string) $config['password'], 32, 'prestamos-client-access-v1');
        $accounts = array_fill_keys($db->query('SELECT dni FROM cliente_accesos')->fetchAll(PDO::FETCH_COLUMN), null);
        $row = $db->query('SELECT datos FROM registro WHERE id=1')->fetch(PDO::FETCH_ASSOC);
        $data = json_decode($row['datos'] ?? '{}', true, 512, JSON_THROW_ON_ERROR);
        $result = [];
        foreach ($data['friends'] ?? [] as $friend) {
            $dni = $friend['dni'] ?? '';
            if (!is_string($dni) || !array_key_exists($dni, $accounts)) continue;
            $clear = null;
            $secret = $friend['accessSecret'] ?? null;
            if (is_string($secret) && substr($secret, 0, 3) === 'v1:') {
                $raw = base64_decode(substr($secret, 3), true);
                if (!is_string($raw) || strlen($raw) < 29) throw new RuntimeException('Clave cifrada inválida');
                $opened = openssl_decrypt(substr($raw, 28), 'aes-256-gcm', $key, OPENSSL_RAW_DATA,
                    substr($raw, 0, 12), substr($raw, 12, 16));
                if (!is_string($opened)) throw new RuntimeException('No se pudo descifrar la clave');
                $clear = $opened;
            }
            $result[] = ['dni'=>$dni, 'clave'=>$clear];
        }
        echo json_encode($result, JSON_THROW_ON_ERROR);
        exit;
    }
    if ($_SERVER['REQUEST_METHOD'] !== 'POST'
        || !hash_equals($token, $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '')) {
        http_response_code(403);
        exit;
    }
    if ($action === 'analyze-disbursement') {
        $amount = $_POST['monto_centimos'] ?? '';
        $file = $_FILES['captura'] ?? null;
        if (!is_string($amount) || !preg_match('/^[1-9]\d{0,10}$/D', $amount)
            || (int) $amount > 10000000000 || !is_array($file)
            || is_array($file['error'] ?? null) || ($file['error'] ?? null) !== UPLOAD_ERR_OK
            || ($file['size'] ?? 0) < 1 || $file['size'] > 4000000
            || !is_uploaded_file($file['tmp_name'] ?? '')) {
            http_response_code(400);
            echo json_encode(['error'=>'Indica un monto válido y adjunta una imagen de hasta 4 MB.']);
            exit;
        }
        $type = (new finfo(FILEINFO_MIME_TYPE))->file($file['tmp_name']);
        if (!in_array($type, ['image/jpeg','image/png'], true) || @getimagesize($file['tmp_name']) === false) {
            http_response_code(400);
            echo json_encode(['error'=>'Adjunta una captura JPG o PNG.']);
            exit;
        }
        $image = file_get_contents($file['tmp_name']);
        if (!is_string($image)) { http_response_code(400); echo json_encode(['error'=>'No se pudo leer la captura.']); exit; }
        try {
            $analysis = analyzeYapeVoucher($config, ['imagen'=>$image, 'imagen_tipo'=>$type]);
            $method = voucherMethod($analysis);
            if ($method === null || !is_string($analysis['amount'] ?? null)) {
                http_response_code(422);
                echo json_encode(['error'=>'La IA no pudo identificar el medio y el monto del desembolso.']);
                exit;
            }
            if ((int) str_replace('.', '', $analysis['amount']) !== (int) $amount) {
                http_response_code(422);
                echo json_encode(['error'=>'El monto del comprobante (S/ '.$analysis['amount'].') no coincide con el importe que se enviará al cliente.']);
                exit;
            }
            $db->exec('DELETE FROM comprobantes_desembolso
                WHERE prestamo_id IS NULL AND creado < NOW() - INTERVAL 1 DAY');
            $duplicate = $db->prepare('SELECT token, prestamo_id, medio FROM comprobantes_desembolso
                WHERE SHA2(imagen, 256)=? ORDER BY id DESC LIMIT 1');
            $duplicate->execute([hash('sha256', $image)]);
            $existing = $duplicate->fetch(PDO::FETCH_ASSOC);
            if ($existing && $existing['prestamo_id'] !== null) {
                http_response_code(409);
                echo json_encode(['error'=>'Este comprobante ya está vinculado a otro préstamo.']);
                exit;
            }
            if ($existing) {
                echo json_encode(['token'=>$existing['token'], 'medio'=>$existing['medio'],
                    'monto_centimos'=>(int) $amount], JSON_THROW_ON_ERROR);
                exit;
            }
            $voucherToken = bin2hex(random_bytes(32));
            $db->prepare('INSERT INTO comprobantes_desembolso
                (token, monto_centimos, medio, imagen, imagen_tipo) VALUES (?, ?, ?, ?, ?)')
                ->execute([$voucherToken, (int) $amount, $method, $image, $type]);
            echo json_encode(['token'=>$voucherToken, 'medio'=>$method, 'monto_centimos'=>(int) $amount], JSON_THROW_ON_ERROR);
        } catch (YapeVoucherException $error) {
            http_response_code($error->httpStatus);
            echo json_encode(['error'=>$error->getMessage()], JSON_THROW_ON_ERROR);
        }
        exit;
    }
    $input = json_decode(file_get_contents('php://input'), true);
    if (!is_array($input)) { http_response_code(400); exit; }
    if ($action === 'analyze') {
        $id = filter_var($input['id'] ?? null, FILTER_VALIDATE_INT);
        if (!$id) { http_response_code(400); echo json_encode(['error'=>'Comprobante no válido.']); exit; }
        $query = $db->prepare("SELECT imagen, imagen_tipo FROM comprobantes_yape WHERE id=? AND estado='pendiente'");
        $query->execute([$id]);
        $proof = $query->fetch(PDO::FETCH_ASSOC);
        if (!$proof) { http_response_code(404); echo json_encode(['error'=>'Comprobante no disponible.']); exit; }
        try {
            echo json_encode(analyzeYapeVoucher($config, $proof), JSON_THROW_ON_ERROR);
        } catch (YapeVoucherException $error) {
            http_response_code($error->httpStatus);
            echo json_encode(['error'=>$error->getMessage()], JSON_THROW_ON_ERROR);
        }
        exit;
    }
    if ($action === 'confirm-payment') {
        $id = $input['id'] ?? null;
        $amount = $input['monto_centimos'] ?? null;
        $date = $input['fecha'] ?? null;
        $receipt = $input['recibo'] ?? '';
        $sender = $input['remitente'] ?? '';
        $paymentMethod = $input['medio'] ?? 'yape';
        $today = (new DateTimeImmutable('now', new DateTimeZone('America/Lima')))->format('Y-m-d');
        $parsedDate = is_string($date) && preg_match('/^\d{4}-\d{2}-\d{2}$/D', $date)
            ? DateTimeImmutable::createFromFormat('!Y-m-d', $date) : false;
        if (!is_int($id) || $id < 1 || !is_int($amount) || $amount < 1 || $amount > 10000000000
            || !$parsedDate || $parsedDate->format('Y-m-d') !== $date || $date < '1900-01-01' || $date > $today
            || !is_string($receipt) || strlen($receipt) > 80
            || !is_string($sender) || strlen($sender) > 160
            || !in_array($paymentMethod, ['yape','plin'], true)) {
            http_response_code(400);
            echo json_encode(['error'=>'Revisa el monto, la fecha y los datos del voucher.']);
            exit;
        }
        try {
            echo json_encode(registerYapePayment($db, $config, $id, $amount, $date, $receipt, $sender, false, null, $paymentMethod), JSON_THROW_ON_ERROR);
        } catch (YapeVoucherException $error) {
            http_response_code($error->httpStatus);
            echo json_encode(['error'=>$error->getMessage()], JSON_THROW_ON_ERROR);
        }
        exit;
    }
    if ($action === 'delete-proof') {
        $id = $input['id'] ?? null;
        if (!is_int($id) || $id < 1) {
            http_response_code(400);
            echo json_encode(['error'=>'Comprobante no válido.']);
            exit;
        }
        $statement = $db->prepare("DELETE FROM comprobantes_yape WHERE id=? AND estado='rechazado'");
        $statement->execute([$id]);
        if ($statement->rowCount() !== 1) {
            http_response_code(409);
            echo json_encode(['error'=>'Solo se pueden eliminar capturas rechazadas. El comprobante cambió o ya no existe. Actualiza la página.']);
            exit;
        }
        echo json_encode(['ok'=>true]);
        exit;
    }
    if ($action === 'delete-loan-request') {
        $id = $input['id'] ?? null;
        if (!is_int($id) || $id < 1) {
            http_response_code(400);
            echo json_encode(['error'=>'Solicitud no válida.']);
            exit;
        }
        $db->beginTransaction();
        try {
            $delete = $db->prepare("DELETE FROM solicitudes_prestamo WHERE id=? AND estado='rechazada'");
            $delete->execute([$id]);
            if ($delete->rowCount() !== 1) {
                $db->rollBack();
                http_response_code(409);
                echo json_encode(['error'=>'Solo se pueden eliminar solicitudes rechazadas. La solicitud cambió o ya no existe. Actualiza la página.']);
                exit;
            }
            $cancel = $db->prepare("UPDATE whatsapp_outbox SET status='skipped', last_error='Solicitud eliminada'
                WHERE kind='request' AND loan_id=? AND status='pending'");
            $cancel->execute(['request:'.$id]);
            $db->commit();
        } catch (Throwable $error) {
            if ($db->inTransaction()) $db->rollBack();
            throw $error;
        }
        echo json_encode(['ok'=>true]);
        exit;
    }
    if ($action === 'review') {
        $id = filter_var($input['id'] ?? null, FILTER_VALIDATE_INT);
        $status = $input['estado'] ?? '';
        if (!$id || !in_array($status, ['verificado','rechazado'], true)) {
            http_response_code(400);
            exit;
        }
        $statement = $db->prepare("UPDATE comprobantes_yape SET estado=?, revisado=NOW()
            WHERE id=? AND estado='pendiente' AND (?='rechazado' OR tipo_pago='regular')");
        $statement->execute([$status, $id, $status]);
        if ($statement->rowCount() !== 1) { http_response_code(409); exit; }
        echo json_encode(['ok'=>true]);
        exit;
    }
    if ($action === 'review-loan-request') {
        $id = filter_var($input['id'] ?? null, FILTER_VALIDATE_INT);
        $status = $input['estado'] ?? '';
        if (!$id || !in_array($status, ['atendida', 'rechazada'], true)) {
            http_response_code(400);
            echo json_encode(['error'=>'Solicitud inválida.']);
            exit;
        }
        $statement = $db->prepare("UPDATE solicitudes_prestamo SET estado=?, revisado=NOW()
            WHERE id=? AND estado='pendiente'");
        $statement->execute([$status, $id]);
        if ($statement->rowCount() !== 1) {
            http_response_code(409);
            echo json_encode(['error'=>'La solicitud ya fue revisada. Actualiza la lista.']);
            exit;
        }
        echo json_encode(['ok'=>true]);
        exit;
    }
    http_response_code(404);
} catch (Throwable $error) {
    error_log('Clientes admin: '.get_class($error));
    http_response_code(503);
    echo json_encode(['error'=>'No se pudo completar la operación.']);
}
