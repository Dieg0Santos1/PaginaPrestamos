<?php
declare(strict_types=1);

require __DIR__.'/../version-cpanel/prestamos-whatsapp-bot.php';

final class BotTestStatement extends PDOStatement {
    public function execute(?array $params = null): bool { return true; }
}
final class BotTestDb extends PDO {
    public function __construct() {}
    public function prepare(string $query, array $options = []): PDOStatement|false {
        return new BotTestStatement();
    }
}
function check(bool $condition, string $label): void {
    if (!$condition) throw new RuntimeException($label);
    echo "OK: $label\n";
}
$db = new BotTestDb();
$client = ['person'=>'Cliente', 'phone'=>'+51900000000', 'dni'=>'12345678'];
$data = ['loans'=>[
    ['id'=>'a', 'person'=>'Cliente', 'amount'=>10000, 'count'=>2, 'payments'=>[]],
    ['id'=>'b', 'person'=>'Otra persona', 'amount'=>50000, 'count'=>1, 'payments'=>[]],
]];
$process = static fn (string $text, string $step = 'menu', array $payload = []) =>
    botProcess($db, [], ['message'=>['conversation'=>$text]], $client, $step, $payload, $data);
foreach (['prestamo', 'prestamos', 'préstamo', 'PRÉSTAMOS', 'préstamo(s)'] as $word) {
    check(botAcceptsMessage(false, 'closed', botNormalize($word), false), "Activación: $word");
    $result = $process($word, 'closed');
    check($result[0] === 'menu' && str_contains($result[2], '5. Cancelar'), "Menú: $word");
}
check(!botAcceptsMessage(false, 'closed', 'gracias', false), 'Bot inactivo ignora mensajes casuales');
check(botAcceptsMessage(false, 'closed', '', true), 'Imagen puede iniciar atención');
check(botAcceptsMessage(false, 'request_amount', '100', false), 'Continúa sesión iniciada por cliente');
check($process('gracias', 'closed')[2] === null, 'Conversación cerrada no responde gracias');
$balances = $process('1');
check(str_contains($balances[2], '200.00') && !str_contains($balances[2], '500.00'), 'Saldos solo del cliente');
check($process('2')[0] === 'proof_loan', 'Opción 2: comprobante');
check($process('3')[0] === 'request_amount', 'Opción 3: solicitud');
check($process('4')[0] === 'refi_loan', 'Opción 4: refinanciamiento');
check($process('5')[0] === 'closed', 'Opción 5: cancelar');
check($process('CANCELAR', 'proof_amount', ['loan'=>'a'])[1] === [], 'Cancelar elimina el estado');
$proof = $process('1', 'proof_loan', ['image_first'=>true, 'uploaded_at'=>123]);
check($proof[0] === 'proof_amount' && $proof[1]['loan'] === 'a'
    && $proof[1]['image_first'] && $proof[1]['uploaded_at'] === 123, 'Seleccionar préstamo conserva captura previa');
check($process('5', 'proof_loan')[0] === 'proof_loan', '5 no cancela fuera del menú');
check(voucherMethod(['is_yape'=>false, 'is_plin'=>false]) === null, 'Imagen ajena a Yape/Plin rechazada');
check(voucherMethod(['is_yape'=>true, 'is_plin'=>true]) === null, 'Lectura ambigua rechazada');
check(voucherMethod(['is_yape'=>true, 'is_plin'=>false]) === 'yape', 'Identifica Yape');
check(voucherMethod(['is_yape'=>false, 'is_plin'=>true]) === 'plin', 'Identifica Plin');

$uploadedAt = (new DateTimeImmutable('2026-12-06 12:05:00', new DateTimeZone('America/Lima')))->getTimestamp();
$paymentConfig = ['yape_recipient_prefix'=>'Nombre Configurado', 'yape_auto_ia_enabled'=>false];
$voucher = ['is_yape'=>true, 'is_plin'=>false, 'recipient'=>'Nombre Configurado ***',
    'amount'=>'20.00', 'date'=>'2026-12-06', 'time'=>'12:00', 'receipt'=>'12345678', 'sender'=>'Cliente'];
check(botProofValidationError($voucher, $paymentConfig, 2000, $uploadedAt) === null,
    'Pago válido usa destinatario configurado aunque IA de la página esté apagada');
check(botProofValidationError(array_replace($voucher, ['is_yape'=>false, 'is_plin'=>true]),
    $paymentConfig, 2000, $uploadedAt) === null, 'Pago Plin válido');
foreach ([
    'Otro destinatario'=>['recipient'=>'Otra Persona'],
    'Monto distinto'=>['amount'=>'30.00'],
    'Pago antiguo'=>['time'=>'11:00'],
    'Pago futuro'=>['time'=>'12:06'],
    'Sin operación'=>['receipt'=>null],
    'No es Yape ni Plin'=>['is_yape'=>false],
] as $label=>$change) {
    check(botProofValidationError(array_replace($voucher, $change), $paymentConfig, 2000, $uploadedAt) !== null,
        "Impide abono: $label");
}
check(botProofValidationError($voucher, [], 2000, $uploadedAt) !== null,
    'Sin destinatario configurado no aprueba automáticamente');

foreach (['20', '20 soles', 'pague 20 soles-', 'pagué 20 soles', 'Ya pagué S/. 20.00 con Plin.',
    'abone 20 soles por yape', 'S/20', '20 soles —'] as $amountText) {
    check(botMoney($amountText) === 2000, "Monto natural: $amountText");
    $result = $process($amountText, 'proof_amount', ['loan'=>'a']);
    check($result[0] === 'proof_image' && $result[1]['amount'] === 2000,
        "Flujo de pago: $amountText");
}
check(botMoney('pagué 20,50 soles-') === 2050, 'Conserva céntimos con coma');
check(botMoney('20.50 soles') === 2050, 'Conserva céntimos con punto');
foreach (['20 y 30 soles', '20-30', '-20', '20.123', '1,000', 'no pague 20 soles', '20 dolares'] as $invalid) {
    $result = $process($invalid, 'proof_amount', ['loan'=>'a']);
    check(botMoney($invalid) === 0 && $result[0] === 'proof_amount' && $result[1] === ['loan'=>'a'],
        "Pide aclarar sin cambiar estado: $invalid");
}
foreach (['no entiendo cómo hacerlo', 'ayúdame por favor', '¿qué hago?', 'no sé cómo enviar la captura',
    '¿puedes ayudarme?', 'como se hace'] as $help) {
    $payload = ['loan'=>'a', 'image_first'=>true, 'uploaded_at'=>123];
    $result = $process($help, 'proof_amount', $payload);
    check($result[0] === 'proof_amount' && $result[1] === $payload
        && str_contains($result[2], 'Ya tengo tu captura'), "Ayuda conserva la captura: $help");
}
check(!botAcceptsMessage(false, 'closed', 'ayuda', false), 'Ayuda no inicia una conversación cerrada');
check(str_contains($process('no entiendo', 'proof_image')[2], 'adjuntar'), 'Explica cómo enviar la foto');
check(str_contains($process('ayuda', 'qr_image')[2], 'QR'), 'Distingue ayuda del QR');

foreach ([
    ['messageBody'=>'', 'message'=>['conversation'=>'1']],
    ['messageBody'=>' ', 'message'=>['extendedTextMessage'=>['text'=>'1']]],
    ['messageBody'=>1],
    ['messageBody'=>"\u{200E}1\u{200B}"],
    ['message'=>['ephemeralMessage'=>['message'=>['extendedTextMessage'=>['text'=>'1']]]]],
] as $index=>$message) {
    $result = botProcess($db, [], $message, $client, 'proof_loan',
        ['image_first'=>true, 'uploaded_at'=>123], $data);
    check($result[0] === 'proof_amount' && $result[1]['loan'] === 'a' && $result[1]['image_first'],
        'Acepta primer 1 en variante '.($index + 1));
}
$emptyMessage = ['messageBody'=>'', 'message'=>['protocolMessage'=>['type'=>0]]];
$result = botProcess($db, [], $emptyMessage, $client, 'proof_loan', ['image_first'=>true], $data);
check(botMessageText($emptyMessage) === '' && $result === ['proof_loan', ['image_first'=>true], null],
    'Notificación vacía no genera préstamo inexistente ni cambia el paso');
check(str_contains(botHelp('proof_loan', [['id'=>'a', 'balance'=>13600]]),
    "136.00\n\nEscribe"), 'Línea en blanco después del saldo');

foreach (['hola', 'Hola!', 'buenos días', 'ayuda', 'menu', 'inicio', 'saldo', '1'] as $text) {
    foreach ([true, false] as $enabled) {
        check(!botAcceptsMessage($enabled, 'closed', botNormalize($text), false),
            "No activa con '$text', interruptor ".(int) $enabled);
    }
    check($process($text, 'closed') === ['closed', [], null], "Sin respuesta fuera de sesión: $text");
}
foreach (['menu', 'proof_loan', 'proof_amount'] as $step) {
    $payload = ['image_first'=>true, 'uploaded_at'=>123];
    check($process('hola', $step, $payload) === [$step, $payload, null], "Saludo conserva sesión: $step");
}
check($process('menú', 'proof_amount', ['loan'=>'a'])[0] === 'menu', 'Menú funciona durante atención');
