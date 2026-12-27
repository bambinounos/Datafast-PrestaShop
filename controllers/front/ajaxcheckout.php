<?php

use datafast\payment\PayerNormalizer;
use datafast\payment\PaymentService;
use datafast\payment\datafast\payment\model\Payment;
use datafast\payment\model\CartInfo;
use datafast\payment\model\CustomerInfo;
use datafast\payment\model\DatafastCardWallet;

if (!defined('_PS_VERSION_')) {
    exit;
}

/**
 * Genera bajo demanda (vía AJAX) el checkoutId de Datafast en el paso de pago,
 * manteniendo los datos bancarios del titular de la tarjeta (propia, de un familiar,
 * corporativa o internacional) completamente separados de la dirección de envío
 * y de la cuenta del cliente en PrestaShop.
 */
class datafastAjaxcheckoutModuleFrontController extends ModuleFrontController
{
    public $ssl = true;
    public $ajax = true;

    public function initContent()
    {
        parent::initContent();
        header('Content-Type: application/json; charset=utf-8');

        try {
            $rawInput = (string) file_get_contents('php://input');
            $jsonInput = json_decode($rawInput, true);
            if (!is_array($jsonInput)) {
                $jsonInput = [];
            }

            $csrfToken = trim((string) Tools::getValue('csrf_token', $jsonInput['csrf_token'] ?? ''));
            if ($csrfToken === '' || !hash_equals(Tools::getToken(false), $csrfToken)) {
                $this->respondJson([
                    'success' => false,
                    'error' => 'Su sesión de compra se actualizó. Por favor, recargue la página e intente nuevamente.',
                ], 403);
            }

            $cart = $this->context->cart;
            if (!$cart || !$cart->id || !$cart->id_customer || (!$cart->isVirtualCart() && !$cart->id_address_delivery) || !$cart->id_address_invoice) {
                $this->respondJson([
                    'success' => false,
                    'error' => 'No se encontró un carrito activo válido. Por favor, verifique su dirección de entrega.',
                ], 400);
            }

            $customer = new Customer((int) $cart->id_customer);
            if (!Validate::isLoadedObject($customer)) {
                $this->respondJson([
                    'success' => false,
                    'error' => 'No se pudo verificar la sesión del comprador.',
                ], 400);
            }

            $amount = $this->module->getCartAmount($cart);
            if ($amount->getTotal() <= 0) {
                $this->respondJson([
                    'success' => false,
                    'error' => 'El total del pedido debe ser mayor a $0.00.',
                ], 400);
            }

            $payerMode = trim((string) Tools::getValue('payer_mode', $jsonInput['payer_mode'] ?? 'account'));
            if (!in_array($payerMode, ['saved_card', 'account', 'third_party'], true)) {
                $payerMode = 'account';
            }

            $isLogged = $this->context->customer && $this->context->customer->isLogged();
            $customerId = (int) $customer->id;
            $savedCardId = null;
            $registrations = [];
            $normalizedPayer = [];

            if ($payerMode === 'saved_card') {
                if (!$isLogged) {
                    $this->respondJson([
                        'success' => false,
                        'error' => 'Debe iniciar sesión para pagar con una tarjeta guardada.',
                    ], 401);
                }

                $savedCardId = (int) Tools::getValue('saved_card_id', $jsonInput['saved_card_id'] ?? 0);
                $savedCard = DatafastCardWallet::getOwnedCardById($savedCardId, $customerId);
                if (!$savedCard) {
                    $this->respondJson([
                        'success' => false,
                        'error' => 'La tarjeta guardada seleccionada no está disponible. Por favor, elija otra tarjeta o ingrese una nueva.',
                    ], 404);
                }

                $defaultPayer = $this->module->extractDefaultPayerFromContext();
                $cardInput = [
                    'given_name' => ($savedCard['payer_given_name'] ?? '') !== '' ? $savedCard['payer_given_name'] : $defaultPayer['given_name'],
                    'surname' => ($savedCard['payer_surname'] ?? '') !== '' ? $savedCard['payer_surname'] : $defaultPayer['surname'],
                    'billing_country' => ($savedCard['billing_country'] ?? '') !== '' ? $savedCard['billing_country'] : $defaultPayer['billing_country'],
                    'doc_type' => ($savedCard['payer_doc_type'] ?? '') !== '' ? $savedCard['payer_doc_type'] : $defaultPayer['doc_type'],
                    'doc_id' => ($savedCard['payer_doc_id'] ?? '') !== '' ? $savedCard['payer_doc_id'] : $defaultPayer['doc_id'],
                    'email' => ($savedCard['payer_email'] ?? '') !== '' ? $savedCard['payer_email'] : $defaultPayer['email'],
                    'phone' => ($savedCard['payer_phone'] ?? '') !== '' ? $savedCard['payer_phone'] : $defaultPayer['phone'],
                    'billing_city' => ($savedCard['billing_city'] ?? '') !== '' ? $savedCard['billing_city'] : $defaultPayer['billing_city'],
                    'billing_street' => ($savedCard['billing_street'] ?? '') !== '' ? $savedCard['billing_street'] : $defaultPayer['billing_street'],
                    'billing_postcode' => ($savedCard['billing_postcode'] ?? '') !== '' ? $savedCard['billing_postcode'] : $defaultPayer['billing_postcode'],
                ];

                // Permitir completar datos faltantes en tarjetas heredadas de versiones anteriores (v2.7.x)
                foreach (['doc_id', 'phone', 'email', 'billing_city'] as $overrideKey) {
                    $overrideVal = trim((string) Tools::getValue($overrideKey, $jsonInput[$overrideKey] ?? ''));
                    if ($overrideVal !== '') {
                        $cardInput[$overrideKey] = $overrideVal;
                    }
                }

                $validation = PayerNormalizer::validatePayerPayload($cardInput);
                if (!$validation['valid']) {
                    $this->respondJson([
                        'success' => false,
                        'needs_profile_completion' => true,
                        'errors' => $validation['errors'],
                        'error' => 'Para usar esta tarjeta guardada, confirme por única vez el dato bancario faltante: ' . $validation['first_error'],
                    ]);
                }

                $normalizedPayer = $validation['data'];
                $registrations = [(string) $savedCard['token']];
            } else {
                $payerInput = [
                    'given_name' => (string) Tools::getValue('given_name', $jsonInput['given_name'] ?? ''),
                    'surname' => (string) Tools::getValue('surname', $jsonInput['surname'] ?? ''),
                    'billing_country' => (string) Tools::getValue('billing_country', $jsonInput['billing_country'] ?? 'EC'),
                    'doc_type' => (string) Tools::getValue('doc_type', $jsonInput['doc_type'] ?? 'AUTO'),
                    'doc_id' => (string) Tools::getValue('doc_id', $jsonInput['doc_id'] ?? ''),
                    'email' => (string) Tools::getValue('email', $jsonInput['email'] ?? ''),
                    'phone' => (string) Tools::getValue('phone', $jsonInput['phone'] ?? ''),
                    'billing_city' => (string) Tools::getValue('billing_city', $jsonInput['billing_city'] ?? ''),
                    'billing_street' => (string) Tools::getValue('billing_street', $jsonInput['billing_street'] ?? ''),
                    'billing_postcode' => (string) Tools::getValue('billing_postcode', $jsonInput['billing_postcode'] ?? '000000'),
                ];

                $validation = PayerNormalizer::validatePayerPayload($payerInput);
                if (!$validation['valid']) {
                    $this->respondJson([
                        'success' => false,
                        'errors' => $validation['errors'],
                        'error' => $validation['first_error'],
                    ]);
                }

                $normalizedPayer = $validation['data'];
                $registrations = [];
            }

            $shippingInfo = $this->module->extractShippingInfoFromCart($cart);

            $customerInfo = new CustomerInfo(
                $normalizedPayer['given_name'],
                '',
                $normalizedPayer['surname'],
                PayerNormalizer::resolveClientIp(),
                (string) $customerId,
                (string) $cart->id,
                $normalizedPayer['email'],
                $normalizedPayer['doc_id'],
                $normalizedPayer['phone'],
                $shippingInfo['street'],
                $shippingInfo['country_iso'],
                $normalizedPayer['billing_street'],
                $normalizedPayer['billing_country'],
                $normalizedPayer['billing_postcode'],
                $normalizedPayer['doc_type'],
                $normalizedPayer['billing_city'],
                $shippingInfo['city'],
                $shippingInfo['postcode']
            );

            $request = $this->module->getDatafastRequest();
            $payment = new Payment();
            $payment->setCartInfo(new CartInfo((int) $cart->id));
            $payment->setProductInfo([$this->module->getCartProductInfo($cart)]);
            $payment->setCustomerInfo($customerInfo);
            $payment->setRegistrations($registrations);
            $payment->setAmount($amount);
            $payment->setRequest($request);

            $paymentService = new PaymentService();
            $checkoutDetails = $paymentService->requestCheckoutWithDetails($payment);
            $checkoutId = $checkoutDetails['checkoutId'];

            if ($checkoutId === '') {
                $code = $checkoutDetails['resultCode'];
                $userMsg = 'No fue posible iniciar la sesión segura con Datafast. Por favor, verifique los datos del titular e intente nuevamente.';
                if (strpos($code, '200.100.') === 0 || strpos($code, '100.400.') === 0) {
                    $userMsg = 'El servidor bancario rechazó el formato de uno de los datos del titular (' . $code . '). Verifique identificación, correo y teléfono.';
                }
                $this->respondJson([
                    'success' => false,
                    'result_code' => $code,
                    'error' => $userMsg,
                ]);
            }

            DatafastCardWallet::saveCheckoutContext(
                $checkoutId,
                (int) $cart->id,
                $customerId,
                $payerMode,
                $savedCardId,
                $normalizedPayer,
                $checkoutDetails['payloadSummary']
            );

            $actionParams = ['datafastId' => $checkoutId];
            if ($payerMode === 'third_party') {
                $actionParams['thirdParty'] = '1';
            }
            if ($savedCardId !== null && $savedCardId > 0) {
                $actionParams['savedCardId'] = (string) $savedCardId;
            }

            $actionUrl = $this->context->link->getModuleLink('datafast', 'result', $actionParams, true);
            $scriptUrl = $request->getCheckoutScript() . urlencode($checkoutId);
            $allowSaveCard = ($payerMode !== 'saved_card')
                && $isLogged
                && ((string) Configuration::get('DATAFAST_CUSTOMERTOKEN') === '1');

            $this->respondJson([
                'success' => true,
                'checkoutId' => $checkoutId,
                'scriptUrl' => $scriptUrl,
                'actionUrl' => $actionUrl,
                'payerMode' => $payerMode,
                'isSavedCard' => ($payerMode === 'saved_card'),
                'isInternational' => ($normalizedPayer['billing_country'] !== 'EC'),
                'countryIso' => $normalizedPayer['billing_country'],
                'cardHolderSuggestion' => $normalizedPayer['card_holder'],
                'allowSaveCard' => $allowSaveCard,
            ]);
        } catch (\Throwable $e) {
            PrestaShopLogger::addLog('[Datafast] ajaxcheckout error: ' . $e->getMessage(), 3);
            $this->respondJson([
                'success' => false,
                'error' => 'Ocurrió un inconveniente temporal al preparar el formulario de pago. Por favor, intente nuevamente.',
            ], 500);
        }
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function respondJson(array $payload, int $httpCode = 200): void
    {
        http_response_code($httpCode);
        echo json_encode($payload, JSON_UNESCAPED_UNICODE);
        exit;
    }
}
