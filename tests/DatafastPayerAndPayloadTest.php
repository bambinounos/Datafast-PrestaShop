<?php

declare(strict_types=1);

/**
 * Suite de pruebas automatizadas para verificar las reglas críticas de Datafast Dataweb Fase 2:
 * 1. Normalización de documentos nacionales (Cédula, RUC 13->10, bloqueo Consumidor Final) e internacionales (Colombia, Pasaportes).
 * 2. Separación estricta entre datos del titular de la tarjeta (customer.* + billing.*) y datos de entrega (shipping.*).
 * 3. Corrección de la inversión histórica entre billing.street1 y shipping.street1 en PaymentService::buildInitialBody().
 * 4. Resolución de IP pública real tras Cloudflare/proxies y diagnósticos de rechazo / MID.
 */

require_once __DIR__ . '/../src/classes/datafast/payment/PayerNormalizer.php';
require_once __DIR__ . '/../src/classes/datafast/payment/model/Amount.php';
require_once __DIR__ . '/../src/classes/datafast/payment/model/CartInfo.php';
require_once __DIR__ . '/../src/classes/datafast/payment/model/CustomerInfo.php';
require_once __DIR__ . '/../src/classes/datafast/payment/model/DatafastRequest.php';
require_once __DIR__ . '/../src/classes/datafast/payment/model/ProductInfo.php';
require_once __DIR__ . '/../src/classes/datafast/payment/model/Payment.php';
require_once __DIR__ . '/../src/classes/datafast/payment/model/Message.php';
require_once __DIR__ . '/../src/classes/datafast/payment/PaymentService.php';

use datafast\payment\PayerNormalizer;
use datafast\payment\PaymentService;
use datafast\payment\datafast\payment\model\Message;
use datafast\payment\datafast\payment\model\Payment;
use datafast\payment\model\Amount;
use datafast\payment\model\CartInfo;
use datafast\payment\model\CustomerInfo;
use datafast\payment\model\DatafastRequest;
use datafast\payment\model\ProductInfo;

$failures = 0;
$assertions = 0;

function assertSameValue(mixed $expected, mixed $actual, string $label): void
{
    global $failures, $assertions;
    ++$assertions;
    if ($expected !== $actual) {
        ++$failures;
        fwrite(STDERR, "[FAIL] {$label}\n  Expected: " . var_export($expected, true) . "\n  Actual:   " . var_export($actual, true) . "\n");
    }
}

function assertTrueValue(bool $condition, string $label): void
{
    assertSameValue(true, $condition, $label);
}

// 1. Cédula ecuatoriana 10 dígitos
$ced = PayerNormalizer::normalizeDocument('1712345678', 'EC', 'IDCARD');
assertTrueValue($ced['valid'], 'Cédula EC 10 dígitos válida');
assertSameValue('IDCARD', $ced['doc_type'], 'Tipo documento EC es IDCARD');
assertSameValue('1712345678', $ced['doc_id'], 'Cédula EC conserva 10 dígitos');

// 2. Cédula ecuatoriana de 9 dígitos (cero inicial omitido en provincia 09)
$ced9 = PayerNormalizer::normalizeDocument('912345678', 'EC', 'IDCARD');
assertTrueValue($ced9['valid'], 'Cédula EC 9 dígitos se completa con cero inicial');
assertSameValue('0912345678', $ced9['doc_id'], 'Zero-pad izquierda a 10 dígitos');

// 3. RUC ecuatoriano de 13 dígitos -> recortado a 10 caracteres exigidos por Datafast AlfNum 10{1,10}
$ruc = PayerNormalizer::normalizeDocument('1790012345001', 'EC', 'IDCARD');
assertTrueValue($ruc['valid'], 'RUC EC 13 dígitos aceptado');
assertSameValue('IDCARD', $ruc['doc_type'], 'RUC EC envía IDCARD');
assertSameValue('1790012345', $ruc['doc_id'], 'RUC EC recortado a 10 chars para Datafast');
assertSameValue('1790012345001', $ruc['raw_clean'], 'RUC EC conserva valor limpio completo para UI/BD');

// 4. Bloqueo preventivo de Consumidor Final (9999999999 / 9999999999999)
$cf10 = PayerNormalizer::normalizeDocument('9999999999', 'EC', 'IDCARD');
assertSameValue(false, $cf10['valid'], 'Consumidor Final 10 nueves bloqueado');
$cf13 = PayerNormalizer::normalizeDocument('9999999999999', 'EC', 'IDCARD');
assertSameValue(false, $cf13['valid'], 'Consumidor Final 13 nueves bloqueado');

// 5. Cédula de ciudadanía de Colombia (8 dígitos y 10 dígitos)
$col8 = PayerNormalizer::normalizeDocument('79123456', 'CO', 'AUTO');
assertTrueValue($col8['valid'], 'Cédula colombiana de 8 dígitos aceptada');
assertSameValue('PASSPORT', $col8['doc_type'], 'Documento de Colombia usa PASSPORT en Datafast');
assertSameValue('79123456', $col8['doc_id'], 'Cédula colombiana de 8 dígitos intacta');

$colLong = PayerNormalizer::normalizeDocument('AB-123456789012', 'US', 'PASSPORT');
assertTrueValue($colLong['valid'], 'Pasaporte largo extranjero aceptado');
assertSameValue('PASSPORT', $colLong['doc_type'], 'Pasaporte USA usa PASSPORT');
assertSameValue('AB12345678', $colLong['doc_id'], 'Pasaporte truncado a máx 10 chars para Datafast');

// 6. Extranjero residente en Ecuador pagando con pasaporte alfanumérico
$ecPass = PayerNormalizer::normalizeDocument('PA8899001', 'EC', 'AUTO');
assertTrueValue($ecPass['valid'], 'Pasaporte alfanumérico en EC detectado automáticamente');
assertSameValue('PASSPORT', $ecPass['doc_type'], 'Pasaporte en EC cambia automáticamente a PASSPORT');

// 7. Nombres cortos (<3 chars) y conversión ASCII para plástico de tarjeta
$shortName = PayerNormalizer::normalizePersonNames('Li', 'Yu');
assertTrueValue($shortName['valid'], 'Nombres reales de 2 letras aceptados');
assertTrueValue(mb_strlen($shortName['given_name'], 'UTF-8') >= 3, 'givenName cumple mínimo 3 chars Datafast');
assertTrueValue(mb_strlen($shortName['surname'], 'UTF-8') >= 3, 'surname cumple mínimo 3 chars Datafast');

$accentName = PayerNormalizer::normalizePersonNames('María José', 'Gómez Ñañez');
assertSameValue('MARIA JOSE GOMEZ NANEZ', $accentName['card_holder'], 'cardHolder normalizado a ASCII mayúsculas');

// 8. Teléfonos nacionales e internacionales (+57 Colombia)
$phCol = PayerNormalizer::normalizePhone('+57 (300) 456-7890');
assertTrueValue($phCol['valid'], 'Teléfono celular colombiano válido');
assertSameValue('573004567890', $phCol['phone'], 'Teléfono limpio solo dígitos');

// 9. Validación integral de pagador internacional exige ciudad exterior
$missingCityIntl = PayerNormalizer::validatePayerPayload([
    'given_name' => 'Carlos',
    'surname' => 'Restrepo',
    'billing_country' => 'CO',
    'doc_id' => '79456123',
    'email' => 'carlos.restrepo@bancolombia.co',
    'phone' => '+573109876543',
    'billing_city' => '',
]);
assertSameValue(false, $missingCityIntl['valid'], 'Tarjeta exterior sin ciudad pide ciudad explícitamente');
assertTrueValue(isset($missingCityIntl['errors']['billing_city']), 'Error específico en billing_city');

$validIntl = PayerNormalizer::validatePayerPayload([
    'given_name' => 'Carlos',
    'surname' => 'Restrepo',
    'billing_country' => 'CO',
    'doc_id' => '79456123',
    'email' => 'carlos.restrepo@bancolombia.co',
    'phone' => '+573109876543',
    'billing_city' => 'Bogotá',
    'billing_street' => 'Calle 93 # 11-27',
]);
assertTrueValue($validIntl['valid'], 'Pagador de Colombia completo es válido');

// 10. Resolución de IP pública real detrás de Cloudflare / Proxy
$_SERVER['REMOTE_ADDR'] = '172.18.0.5';
$_SERVER['HTTP_X_FORWARDED_FOR'] = '181.50.100.25, 10.0.0.1';
assertSameValue('181.50.100.25', PayerNormalizer::resolveClientIp(), 'Extrae primera IP pública real de X-Forwarded-For');
$_SERVER['HTTP_CF_CONNECTING_IP'] = '190.152.20.11';
assertSameValue('190.152.20.11', PayerNormalizer::resolveClientIp(), 'Prioriza CF-Connecting-IP pública');
unset($_SERVER['HTTP_CF_CONNECTING_IP'], $_SERVER['HTTP_X_FORWARDED_FOR']);

// 11. Verificación crítica de PaymentService::buildInitialBody():
//     Separación total Titular/Tarjeta (esposa o extranjero en Bogotá CO) vs. Envío PrestaShop (esposo en Quito EC)
$req = new DatafastRequest();
$req->setEntityId('8a829418533cf31d01533d06f2ee06fa');
$req->setMid('1000000505');
$req->setTid('PD100406');
$req->setEci('0103910');
$req->setProveedor('17913101');
$req->setRisk('DATAFAST');
$req->setPrefijoTrx('PS_');

$amount = new Amount();
$amount->setTotal(115.00);
$amount->setSubtotalIVA(100.00);
$amount->setSubtotalIVA0(0.00);

$norm = $validIntl['data'];
$customerInfo = new CustomerInfo(
    $norm['given_name'],
    '',
    $norm['surname'],
    '181.50.100.25',
    '42',
    '99',
    $norm['email'],
    $norm['doc_id'],
    $norm['phone'],
    'Av. Shyris N36-120 y Suecia, Edificio Matriz', // shippingAddress (Entrega en Quito, Ecuador)
    'EC',                                            // shippingCountry (Ecuador)
    $norm['billing_street'],                         // billingAddress (Tarjeta en Bogotá, Colombia)
    $norm['billing_country'],                        // billingCountry (CO)
    '110221',                                        // billingPostCode
    $norm['doc_type'],                               // PASSPORT
    $norm['billing_city'],                           // Bogotá
    'Quito',                                         // shippingCity
    '170505'                                         // shippingPostCode
);

$payment = new Payment();
$payment->setRequest($req);
$payment->setAmount($amount);
$payment->setCartInfo(new CartInfo(99));
$payment->setProductInfo([[new ProductInfo('Repuesto Hidráulico', 'Filtro', 115.00, 1)]]);
$payment->setCustomerInfo($customerInfo);
$payment->setRegistrations([]);

$service = new PaymentService();
$body = $service->buildInitialBody($payment);

assertSameValue('Carlos', $body['customer.givenName'], 'Payload envía nombre del titular de la tarjeta');
assertSameValue('Restrepo', $body['customer.surname'], 'Payload envía apellido del titular de la tarjeta');
assertSameValue('PASSPORT', $body['customer.identificationDocType'], 'Payload envía PASSPORT para tarjeta colombiana');
assertSameValue('79456123', $body['customer.identificationDocId'], 'Payload envía documento colombiano limpio');
assertSameValue('carlos.restrepo@bancolombia.co', $body['customer.email'], 'Payload envía correo bancario del titular');
assertSameValue('573109876543', $body['customer.phone'], 'Payload envía celular bancario del titular');

// Comprobar que billing.* y shipping.* NO están invertidos
assertSameValue('Calle 93 11-27', $body['billing.street1'], 'billing.street1 contiene dirección de la tarjeta (sin símbolo # prohibido)');
assertSameValue('Bogotá', $body['billing.city'], 'billing.city contiene ciudad de la tarjeta');
assertSameValue('CO', $body['billing.country'], 'billing.country contiene país real CO');
assertSameValue('110221', $body['billing.postcode'], 'billing.postcode contiene código postal de la tarjeta');

assertSameValue('Av. Shyris N36-120 y Suecia, Edificio Matriz', $body['shipping.street1'], 'shipping.street1 contiene dirección de entrega en PrestaShop');
assertSameValue('Quito', $body['shipping.city'], 'shipping.city contiene ciudad de entrega en PrestaShop');
assertSameValue('EC', $body['shipping.country'], 'shipping.country conserva país de entrega EC');
assertSameValue('170505', $body['shipping.postcode'], 'shipping.postcode conserva código postal de entrega');

// 12. Diagnóstico administrativo de MID y consejos al cliente (incluyendo 100.390.116 3DS y prefijos desconocidos)
$diagMid = Message::getAdminDiagnostic('100.400.147');
assertTrueValue($diagMid !== null && strpos($diagMid, 'RedShield') !== false, 'Diagnóstico MID detecta bloqueo RedShield 100.400.147');
$diag3ds = Message::getAdminDiagnostic('100.390.116');
assertTrueValue($diag3ds !== null && strpos($diag3ds, '100.390.116') !== false, 'Diagnóstico MID detecta rechazo directorio 3DS 100.390.116');
$msg3ds = Message::getClientMessageDescription('100.390.116');
assertTrueValue(strpos($msg3ds, '3D Secure') !== false, 'Mensaje cliente explica claramente 100.390.116');
$msgUnknown3ds = Message::getClientMessageDescription('100.390.999');
assertTrueValue(strpos($msgUnknown3ds, '100.390.999') !== false, 'Familia 100.390.* desconocida tiene mensaje claro sin caer en genérico engañoso');
$adviceDiff = Message::getActionableAdvice('800.100.190');
assertTrueValue(count($adviceDiff) > 0 && strpos($adviceDiff[0], 'Corriente') !== false, 'Consejo 800.100.190 guía a Crédito Corriente');

if ($failures > 0) {
    fwrite(STDERR, "\nFAILED: {$failures} de {$assertions} aserciones fallaron.\n");
    exit(1);
}

echo "OK: {$assertions} aserciones ejecutadas y aprobadas al 100%.\n";
exit(0);
