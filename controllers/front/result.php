<?php

use Monolog\Handler\StreamHandler;
use Monolog\Logger;
use datafast\payment\PaymentService;
use datafast\payment\datafast\payment\Config;
use datafast\payment\datafast\payment\model\Message;
use datafast\payment\model\Constants;
use datafast\payment\model\DatafastCardWallet;

if (!defined('_PS_VERSION_')) {
    exit;
}

/**
 * Controlador de resultado del checkout Datafast.
 *
 * Blindado contra páginas en blanco (WSOD), pérdidas de cookie tras redirección 3D Secure,
 * recargas duplicadas del navegador y errores post-pago de SMTP o hooks de terceros.
 */
class datafastResultModuleFrontController extends ModuleFrontController
{
    public $ssl = true;

    public function postProcess()
    {
        try {
            if (!$this->isPaymentMethodValid()) {
                $this->redirectToError(
                    'Este método de pago no se encuentra disponible temporalmente. Por favor, seleccione otra opción.',
                    'MODULE_INACTIVE'
                );

                return;
            }

            $checkOutId = trim((string) (Tools::getValue('id') ?: Tools::getValue('datafastId')));
            $cart = $this->context->cart;
            $currentCartId = ($cart && $cart->id) ? (int) $cart->id : 0;

            $checkoutCtx = DatafastCardWallet::getCheckoutContext($checkOutId, $currentCartId);

            // Recuperar el carrito desde el contexto persistido si el navegador perdió la cookie tras el salto cross-site 3DS
            if ((!$cart || !$cart->id || !$cart->id_customer) && is_array($checkoutCtx) && !empty($checkoutCtx['cart_id'])) {
                $recoveredCart = new Cart((int) $checkoutCtx['cart_id']);
                if (Validate::isLoadedObject($recoveredCart)) {
                    $cart = $recoveredCart;
                    $this->context->cart = $cart;
                }
            }

            if (!$cart || !$cart->id || !$cart->id_customer) {
                $this->redirectTo('order', ['step' => 1]);

                return;
            }

            $customer = new Customer((int) $cart->id_customer);
            if (!Validate::isLoadedObject($customer)) {
                $this->redirectTo('order', ['step' => 1]);

                return;
            }

            // Idempotencia: si el pedido de este carrito ya fue creado (recarga o doble redirección), ir directo a confirmación
            $existingOrderId = (int) Order::getIdByCartId((int) $cart->id);
            if ($existingOrderId > 0) {
                $this->redirectTo('order-confirmation', [
                    'id_cart' => (int) $cart->id,
                    'id_module' => (int) $this->module->id,
                    'id_order' => $existingOrderId,
                    'key' => $customer->secure_key,
                ]);

                return;
            }

            if ((!$cart->isVirtualCart() && !$cart->id_address_delivery) || !$cart->id_address_invoice) {
                $this->redirectTo('order', ['step' => 1]);

                return;
            }

            $retryCheckoutUrl = $this->context->link->getPageLink('order', true, null, ['step' => 3]);

            if ($checkOutId === '') {
                $this->redirectToError(
                    'No se recibió el identificador de la transacción desde la pasarela. Por favor, intente nuevamente.',
                    'MISSING_CHECKOUT_ID',
                    $retryCheckoutUrl
                );

                return;
            }

            $paymentService = new PaymentService();
            $config = new Config();
            $request = $config->getDatafastRequest();

            $cartId = (int) $cart->id;
            $secureKey = $customer->secure_key;

            $resourcePathUri = str_replace('{id}', urlencode($checkOutId), (string) $request->getResourcePathUri());
            $this->safeLog('debug', 'resourcePathUri--->' . $resourcePathUri);
            $request->setResourcePathUri($resourcePathUri);

            $paymentResp = $paymentService->processPayment($request);
            $objResponse = json_decode($paymentResp, true);

            if (!is_array($objResponse) || !isset($objResponse['result']['code'])) {
                $this->safeLog('error', 'Respuesta inválida de Datafast. Response: ' . ($paymentResp ?: '(vacío)'));
                $this->redirectToError(
                    'No se pudo obtener una respuesta válida del servidor de pagos. Por favor, verifique si recibió notificación de su banco antes de reintentar.',
                    'INVALID_API_RESPONSE',
                    $retryCheckoutUrl
                );

                return;
            }

            $ctxPayer = is_array($checkoutCtx) ? ($checkoutCtx['payer'] ?? null) : null;
            $ctxRequestSummary = is_array($checkoutCtx) ? ($checkoutCtx['request_summary'] ?? []) : [];
            $ctxPayerMode = is_array($checkoutCtx)
                ? (string) ($checkoutCtx['payer_mode'] ?? 'account')
                : (Tools::getValue('thirdParty') ? 'third_party' : 'account');
            $usedSavedCardId = (is_array($checkoutCtx) && !empty($checkoutCtx['saved_card_id']))
                ? (int) $checkoutCtx['saved_card_id']
                : ((int) Tools::getValue('savedCardId') ?: null);

            $resultCode = (string) $objResponse['result']['code'];
            $resultDescription = (string) ($objResponse['result']['description'] ?? '');
            $accepted = $this->validateTransaction($resultCode);

            $total = (float) $cart->getOrderTotal(true, Cart::BOTH);
            $moduleName = $this->module->displayName;

            $this->addTransaction($cartId, $customer->id, $total, $accepted, $ctxRequestSummary, $objResponse, $ctxPayer, $usedSavedCardId);

            $datafastExtendedDescripcion = (string) ($objResponse['resultDetails']['ExtendedDescription'] ?? '');
            if ($datafastExtendedDescripcion === '') {
                $datafastExtendedDescripcion = $resultDescription;
            }

            // Protección antifraude de integridad de monto: reversar automáticamente si el carrito cambió durante el pago
            $refunded = false;
            if ($accepted && isset($objResponse['amount']) && number_format($total, 2, '.', '') !== (string) $objResponse['amount']) {
                $request->setAmount($objResponse['amount']);
                $request->setTransactionId((string) ($objResponse['id'] ?? ''));
                $refundResp = $paymentService->requestRefund($request);
                $objResponseRefund = json_decode($refundResp, true);

                if (!is_array($objResponseRefund)) {
                    $this->safeLog('error', 'Respuesta inválida en refund automático. Response: ' . ($refundResp ?: '(vacío)'));
                    $objResponseRefund = [];
                }

                $this->recordAutoRefund($cartId, (int) $customer->id, (string) ($objResponse['id'] ?? ''), $objResponseRefund, $refundResp);
                $refunded = true;
                $datafastExtendedDescripcion = 'Los valores del carrito de compra cambiaron durante el proceso. Se anuló automáticamente el cargo para que pueda repetir su pago con seguridad.';
            }

            if ($accepted && !$refunded) {
                $paymentStatus = (int) Configuration::get('PS_OS_PAYMENT', null);
                $message = $this->l('El pago se registró correctamente');

                $datafastBrand = (string) ($objResponse['paymentBrand'] ?? '');
                $datafastAmount = (string) ($objResponse['amount'] ?? '');
                $datafastAuth = (string) ($objResponse['resultDetails']['AuthCode'] ?? '');
                $datafastCardHolder = (string) ($objResponse['card']['holder'] ?? '');

                if (is_array($ctxPayer) && !empty($ctxPayer)) {
                    $payerCountryNote = (string) ($ctxPayer['billing_country'] ?? 'EC');
                    $payerHolderNote = trim(((string) ($ctxPayer['given_name'] ?? '')) . ' ' . ((string) ($ctxPayer['surname'] ?? '')));
                    if ($ctxPayerMode === 'third_party' || $payerCountryNote !== 'EC') {
                        $message .= ' | Titular tarjeta: ' . $payerHolderNote . ' (' . $payerCountryNote . ')';
                    }
                }

                Context::getContext()->cookie->datafastBrand = $datafastBrand;
                Context::getContext()->cookie->datafastAmount = $datafastAmount;
                Context::getContext()->cookie->datafastAuth = $datafastAuth;
                Context::getContext()->cookie->datafastCardHolder = $datafastCardHolder;
                Context::getContext()->cookie->datafastExtendedDescripcion = $datafastExtendedDescripcion;

                // Blindaje crítico: si validateOrder falla al final por SMTP/correo o un hook externo pero ya creó el pedido,
                // redirigimos igualmente a confirmación; y si no pudo crearlo, avisamos que el cobro SÍ fue aprobado para evitar doble cobro.
                $createdOrderId = 0;
                try {
                    $this->module->validateOrder(
                        $cartId,
                        $paymentStatus,
                        $total,
                        $moduleName,
                        $message,
                        ['transaction_id' => (string) ($objResponse['id'] ?? '')],
                        (int) $cart->id_currency,
                        false,
                        $secureKey
                    );
                    $createdOrderId = (int) $this->module->currentOrder;
                } catch (\Throwable $orderEx) {
                    $createdOrderId = (int) ($this->module->currentOrder ?: Order::getIdByCartId($cartId));
                    $this->safeLog('error', 'Excepción durante validateOrder (cart=' . $cartId . ', order=' . $createdOrderId . '): ' . $orderEx->getMessage());
                }

                if ($createdOrderId <= 0) {
                    $createdOrderId = (int) Order::getIdByCartId($cartId);
                }

                if ($createdOrderId > 0) {
                    $this->redirectTo('order-confirmation', [
                        'id_cart' => $cartId,
                        'id_module' => (int) $this->module->id,
                        'id_order' => $createdOrderId,
                        'key' => $customer->secure_key,
                    ]);

                    return;
                }

                // Caso extremo: pago cobrado en Datafast pero PrestaShop no pudo materializar ps_orders
                $authRef = $datafastAuth !== '' ? $datafastAuth : (string) ($objResponse['id'] ?? $checkOutId);
                $this->safeLog('error', 'ALERTA CRÍTICA: Pago aprobado en Datafast pero pedido no creado en PS. Cart=' . $cartId . ' Auth=' . $authRef);
                $this->redirectToError(
                    'Su pago SÍ fue autorizado por el banco (Referencia/Autorización: ' . $authRef . '), pero ocurrió un inconveniente al generar el número de pedido automático. Por favor NO vuelva a pagar y comuníquese con nosotros indicando este código para activar su pedido de inmediato.',
                    'PAID_ORDER_PENDING_SYNC',
                    $this->context->link->getPageLink('contact', true)
                );

                return;
            }

            $logInfo = 'Pago rechazado por ' . $total . ', customer id: ' . $customer->id . ', cart id: ' . $cart->id . ', code: ' . $resultCode . ', Detalle: ' . $datafastExtendedDescripcion;
            $this->safeLog('info', $logInfo);

            $friendlyMessage = $refunded
                ? $datafastExtendedDescripcion
                : Message::getClientMessageDescription($resultCode, $datafastExtendedDescripcion);

            $this->redirectToError(
                $friendlyMessage,
                $refunded ? 'CART_AMOUNT_CHANGED' : $resultCode,
                $retryCheckoutUrl,
                $datafastExtendedDescripcion
            );
        } catch (\Throwable $e) {
            $this->safeLog('error', 'Error no controlado en result::postProcess: ' . $e->getMessage(), $e->getTrace());
            $retryUrl = $this->context->link->getPageLink('order', true, null, ['step' => 3]);
            $this->redirectToError(
                'Ocurrió un inconveniente inesperado al verificar la respuesta de pago. Por favor, revise su pedido o intente nuevamente.',
                'INTERNAL_RESULT_ERROR',
                $retryUrl
            );
        }
    }

    /**
     * Respaldo de seguridad: si por cualquier motivo el flujo llegara a initContent()
     * sin haber redirigido en postProcess(), redirige a la vista amigable en vez de lanzar "No template found".
     */
    public function initContent()
    {
        $this->redirectToError(
            'No se recibió información activa del proceso de pago.',
            'EMPTY_RESULT_STATE'
        );
    }

    private function redirectToError(string $message, string $code = '', string $retryUrl = '', string $bankDetail = ''): void
    {
        try {
            $cookie = Context::getContext()->cookie;
            if ($cookie) {
                $cookie->errorMessage = $message;
                $cookie->errorCode = $code;
                $cookie->errorBankDetail = $bankDetail;
                if ($retryUrl !== '') {
                    $cookie->errorRetryUrl = $retryUrl;
                }
                $cookie->write();
            }
        } catch (\Throwable $e) {
            // Continuar por query string aunque falle la escritura de cookie
        }

        $params = [];
        if ($code !== '') {
            $params['code'] = $code;
        }
        Tools::redirect($this->context->link->getModuleLink('datafast', 'error', $params, true));
    }

    private function isPaymentMethodValid(): bool
    {
        if (!$this->module || !$this->module->active) {
            return false;
        }

        if (method_exists('Module', 'getPaymentModules')) {
            foreach (Module::getPaymentModules() as $module) {
                if (isset($module['name']) && $module['name'] === $this->module->name) {
                    return true;
                }
            }

            return false;
        }

        return true;
    }

    private function redirectTo(string $controller, array $params = []): void
    {
        $queryString = !empty($params) ? http_build_query($params) : '';
        Tools::redirect('index.php?controller=' . $controller . ($queryString !== '' ? '&' . $queryString : ''));
    }

    private function getLogger(): ?Logger
    {
        try {
            $logFolder = Constants::LOGGER_FOLDER;
            if (!file_exists($logFolder)) {
                mkdir($logFolder, 0777, true);
            }
            $logger = new Logger('PaymentFrontController');
            $logger->pushHandler(new StreamHandler(Constants::LOGGER_FILE, Logger::DEBUG));

            return $logger;
        } catch (\Throwable $e) {
            return null;
        }
    }

    private function safeLog(string $level, string $message, array $context = []): void
    {
        try {
            $logger = $this->getLogger();
            if ($logger) {
                $logger->$level($message, $context);
            }
        } catch (\Throwable $e) {
            // Monolog no disponible
        }
        try {
            \PrestaShopLogger::addLog('[Datafast] ' . $message, $level === 'error' ? 3 : 1);
        } catch (\Throwable $e) {
            // PrestaShopLogger no disponible
        }
    }

    private function validateTransaction(string $resultCode): bool
    {
        $testMode = Configuration::get('DATAFAST_DEV', null);
        if (in_array($resultCode, Constants::TRANSACTION_APPROVED_TEST, true) && $testMode) {
            return true;
        }
        if ($resultCode === Constants::TRANSACTION_APPROVED_PROD && !$testMode) {
            return true;
        }

        return false;
    }

    private function validateTransactionRefund(string $resultCode): bool
    {
        return $this->validateTransaction($resultCode);
    }

    /**
     * Registra en BD un reverso automático por discrepancia de monto sin permitir que un error SQL rompa el flujo.
     *
     * @param array<string, mixed> $objResponseRefund
     */
    private function recordAutoRefund(int $cartId, int $customerId, string $originalTxId, array $objResponseRefund, string $refundResp): void
    {
        try {
            DatafastCardWallet::ensureSchema();

            $refundId = (string) ($objResponseRefund['id'] ?? '');
            $refundPaymentType = (string) ($objResponseRefund['paymentType'] ?? '');
            $refundAmount = (string) ($objResponseRefund['amount'] ?? '0');
            $refundMerchantTxId = (string) ($objResponseRefund['merchantTransactionId'] ?? '');
            $refundResultCode = (string) ($objResponseRefund['result']['code'] ?? '');
            $refundDescription = (string) ($objResponseRefund['result']['description'] ?? '');
            $refundExtended = (string) ($objResponseRefund['resultDetails']['ExtendedDescription'] ?? '');
            if ($refundExtended === '') {
                $refundExtended = $refundDescription;
            }
            $refundRefNo = substr((string) ($objResponseRefund['resultDetails']['ReferenceNo'] ?? ''), 0, 60);
            $refundBatchNo = substr((string) ($objResponseRefund['resultDetails']['BatchNo'] ?? ''), 0, 60);
            $refundResponse = substr((string) ($objResponseRefund['resultDetails']['Response'] ?? ''), 0, 60);
            $refundAuthCode = substr((string) ($objResponseRefund['resultDetails']['AuthCode'] ?? ''), 0, 60);
            $refundAcquirerCode = substr((string) ($objResponseRefund['resultDetails']['AcquirerCode'] ?? ''), 0, 60);
            $refundTotalAmount = (string) ($objResponseRefund['resultDetails']['TotalAmount'] ?? '0');
            $refundInterest = (string) ($objResponseRefund['resultDetails']['Interest'] ?? '0');
            $refundTimestamp = (string) ($objResponseRefund['timestamp'] ?? '');

            if ($this->validateTransactionRefund($refundResultCode) && $originalTxId !== '') {
                $updateSql = 'UPDATE `' . _DB_PREFIX_ . 'datafast_transactions`
                              SET `status` = 2
                              WHERE `transaction_id` = \'' . pSQL($originalTxId) . '\'
                              AND `status` = 1';
                Db::getInstance()->execute($updateSql);
            }

            $insertSql = 'INSERT INTO `' . _DB_PREFIX_ . 'datafast_transactions`
                (`cart_id`, `customer_id`, `transaction_id`, `payment_type`, `amount`,
                 `merchant_transactionId`, `result_code`, `result_description`, `extended_description`,
                 `reference_no`, `batch_no`, `response`, `auth_code`, `acquirer_code`,
                 `total_amount`, `interest`, `timestamp`, `response_json`, `status`, `updated_at`)
                VALUES (
                    ' . (int) $cartId . ',
                    \'' . pSQL((string) $customerId) . '\',
                    \'' . pSQL($refundId) . '\',
                    \'' . pSQL($refundPaymentType) . '\',
                    ' . (float) $refundAmount . ',
                    \'' . pSQL($refundMerchantTxId) . '\',
                    \'' . pSQL($refundResultCode) . '\',
                    \'' . pSQL($refundDescription) . '\',
                    \'' . pSQL($refundExtended) . '\',
                    \'' . pSQL($refundRefNo) . '\',
                    \'' . pSQL($refundBatchNo) . '\',
                    \'' . pSQL($refundResponse) . '\',
                    \'' . pSQL($refundAuthCode) . '\',
                    \'' . pSQL($refundAcquirerCode) . '\',
                    ' . (float) $refundTotalAmount . ',
                    ' . (float) $refundInterest . ',
                    \'' . pSQL($refundTimestamp) . '\',
                    \'' . pSQL($refundResp) . '\',
                    1,
                    \'' . date('Y-m-d H:i:s') . '\'
                )';
            Db::getInstance()->execute($insertSql);
        } catch (\Throwable $e) {
            $this->safeLog('error', 'Error registrando auto-refund en BD: ' . $e->getMessage());
        }
    }

    private function addTransaction($cartId, $customerId, $amount, $accepted, $paymentRequest, $paymentResponse, $payerData = null, $usedSavedCardId = null): void
    {
        try {
            DatafastCardWallet::ensureSchema();

            $checkoutId = (string) ($paymentResponse['id'] ?? '');
            $transactionId = (string) ($paymentResponse['id'] ?? '');
            $resultCode = (string) ($paymentResponse['result']['code'] ?? '');
            $resultDescription = (string) ($paymentResponse['result']['description'] ?? '');
            $requestJson = json_encode($paymentRequest, JSON_UNESCAPED_UNICODE) ?: '{}';
            $responseJson = json_encode($paymentResponse, JSON_UNESCAPED_UNICODE) ?: '{}';
            $timestamp = (string) ($paymentResponse['timestamp'] ?? '');
            $status = $accepted ? '1' : '0';

            $txAmount = (float) ($paymentResponse['amount'] ?? $amount ?? 0);
            $paymentType = substr((string) ($paymentResponse['paymentType'] ?? ''), 0, 95);
            $paymentBrand = substr((string) ($paymentResponse['paymentBrand'] ?? ''), 0, 95);
            $merchantTxId = substr((string) ($paymentResponse['merchantTransactionId'] ?? ''), 0, 95);

            $extendedDescription = (string) ($paymentResponse['resultDetails']['ExtendedDescription'] ?? '');
            if ($extendedDescription === '') {
                $extendedDescription = $resultDescription;
            }
            $response = substr((string) ($paymentResponse['resultDetails']['Response'] ?? ''), 0, 60);
            $acquirerResponse = substr((string) ($paymentResponse['resultDetails']['AcquirerResponse'] ?? ''), 0, 60);
            $authCode = substr((string) ($paymentResponse['resultDetails']['AuthCode'] ?? ''), 0, 60);
            $acquirerCode = substr((string) ($paymentResponse['resultDetails']['AcquirerCode'] ?? ''), 0, 60);
            $batchNo = substr((string) ($paymentResponse['resultDetails']['BatchNo'] ?? ''), 0, 60);
            $interest = (float) str_replace(',', '', (string) ($paymentResponse['resultDetails']['Interest'] ?? 0));
            $totalAmount = (float) str_replace(',', '', (string) ($paymentResponse['resultDetails']['TotalAmount'] ?? $txAmount));
            $referenceNo = substr((string) ($paymentResponse['resultDetails']['ReferenceNo'] ?? ''), 0, 60);
            $bin = substr((string) ($paymentResponse['card']['bin'] ?? ''), 0, 20);
            $last4Digits = substr((string) ($paymentResponse['card']['last4Digits'] ?? ''), 0, 4);
            $email = substr((string) ($paymentResponse['customer']['email'] ?? ''), 0, 195);
            $shopperMid = substr((string) ($paymentResponse['customParameters']['SHOPPER_MID'] ?? ''), 0, 195);
            $shopperTid = substr((string) ($paymentResponse['customParameters']['SHOPPER_TID'] ?? ''), 0, 195);

            if ($accepted) {
                $registrationId = (string) ($paymentResponse['registrationId'] ?? '');
                if (($registrationId !== '' || ($usedSavedCardId !== null && $usedSavedCardId > 0)) && (int) $customerId > 0) {
                    DatafastCardWallet::saveOrUpdateFromPayment(
                        (int) $customerId,
                        $registrationId,
                        is_array($paymentResponse) ? $paymentResponse : [],
                        is_array($payerData) ? $payerData : null,
                        $usedSavedCardId
                    );
                }
            }

            $query = 'INSERT INTO `' . _DB_PREFIX_ . 'datafast_transactions`
                (`cart_id`, `customer_id`, `transaction_id`, `checkout_id`, `payment_type`,
                 `payment_brand`, `amount`, `merchant_transactionId`, `result_code`,
                 `result_description`, `extended_description`, `acquirer_response`, `response`,
                 `auth_code`, `acquirer_code`, `batch_no`, `interest`, `total_amount`,
                 `reference_no`, `bin`, `last_4_Digits`, `email`, `shopper_mid`, `shopper_tid`,
                 `timestamp`, `request_json`, `response_json`, `status`, `updated_at`)
                VALUES (
                    ' . (int) $cartId . ',
                    \'' . pSQL((string) $customerId) . '\',
                    \'' . pSQL($transactionId) . '\',
                    \'' . pSQL($checkoutId) . '\',
                    \'' . pSQL($paymentType) . '\',
                    \'' . pSQL($paymentBrand) . '\',
                    ' . (float) $txAmount . ',
                    \'' . pSQL($merchantTxId) . '\',
                    \'' . pSQL($resultCode) . '\',
                    \'' . pSQL($resultDescription) . '\',
                    \'' . pSQL($extendedDescription) . '\',
                    \'' . pSQL($acquirerResponse) . '\',
                    \'' . pSQL($response) . '\',
                    \'' . pSQL($authCode) . '\',
                    \'' . pSQL($acquirerCode) . '\',
                    \'' . pSQL($batchNo) . '\',
                    ' . (float) $interest . ',
                    ' . (float) $totalAmount . ',
                    \'' . pSQL($referenceNo) . '\',
                    \'' . pSQL($bin) . '\',
                    \'' . pSQL($last4Digits) . '\',
                    \'' . pSQL($email) . '\',
                    \'' . pSQL($shopperMid) . '\',
                    \'' . pSQL($shopperTid) . '\',
                    \'' . pSQL($timestamp) . '\',
                    \'' . pSQL($requestJson) . '\',
                    \'' . pSQL($responseJson) . '\',
                    ' . (int) $status . ',
                    \'' . date('Y-m-d H:i:s') . '\'
                )';
            Db::getInstance()->execute($query);
        } catch (\Throwable $e) {
            $this->safeLog('error', 'Error al guardar transacción: ' . $e->getMessage());
        }
    }
}
