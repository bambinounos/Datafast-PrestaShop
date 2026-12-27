<?php

namespace datafast\payment;

use Monolog\Handler\StreamHandler;
use Monolog\Logger;
use datafast\payment\model\Constants;
use datafast\payment\model\DatafastRequest;
use datafast\payment\datafast\payment\model\Payment;

class PaymentService
{
    /**
     * Solicita un checkoutId a Datafast y devuelve únicamente el ID (retrocompatible).
     */
    public function requestCheckoutId(Payment $payment): string
    {
        $details = $this->requestCheckoutWithDetails($payment);

        return $details['checkoutId'];
    }

    /**
     * Solicita un checkoutId a Datafast retornando también código/detalle de error
     * y el resumen sanitizado del payload enviado (sin credenciales secretas) para auditoría.
     *
     * @return array{checkoutId: string, resultCode: string, resultDescription: string, payloadSummary: array<string, mixed>}
     */
    public function requestCheckoutWithDetails(Payment $payment): array
    {
        $result = [
            'checkoutId' => '',
            'resultCode' => '',
            'resultDescription' => '',
            'payloadSummary' => [],
        ];

        try {
            $datafastRequest = $payment->getRequest();
            $checkOutUri = $datafastRequest->getUrlRequest() . 'checkouts';

            $authbearer = $this->getAuth($datafastRequest);
            $initBody = $this->buildInitialBody($payment);
            $itemsBody = $this->addItemsToBody($payment);
            $registrations = $this->getRegistrations($payment);

            $ambiente = $datafastRequest->isTestMode();
            if ($ambiente == '1' || $ambiente === true) {
                $verifyPeer = false;
                $riskBody = $this->getRiskParams($payment);
                $bodyArray = array_merge($initBody, $itemsBody, $riskBody, $registrations);
            } else {
                $verifyPeer = true;
                $bodyArray = array_merge($initBody, $itemsBody, $registrations);
            }

            // Resumen seguro para trazabilidad en datafast_transactions (sin entityId ni tokens)
            $summary = $bodyArray;
            unset($summary['entityId']);
            foreach (array_keys($summary) as $k) {
                if (strpos((string) $k, 'registrations[') === 0) {
                    $summary[$k] = '[TOKEN]';
                }
            }
            $result['payloadSummary'] = $summary;

            $body = http_build_query($bodyArray);
            $ch = curl_init();
            curl_setopt($ch, CURLOPT_URL, $checkOutUri);
            curl_setopt($ch, CURLOPT_HTTPHEADER, [$authbearer]);
            curl_setopt($ch, CURLOPT_POST, 1);
            curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
            curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, $verifyPeer);
            curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
            curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 10);
            curl_setopt($ch, CURLOPT_TIMEOUT, 25);
            $response = curl_exec($ch);

            if (curl_errno($ch) || $response === false) {
                $error = curl_error($ch);
                curl_close($ch);
                $this->safeLog('error', 'cURL error requesting checkoutId: ' . $error);
                $result['resultDescription'] = $error;

                return $result;
            }
            curl_close($ch);

            $this->safeLog('debug', 'Response Body', (array) $response);

            $objRequest = json_decode($response, true);
            if (!is_array($objRequest) || !isset($objRequest['result']['code'])) {
                $this->safeLog('error', 'Invalid checkout response: ' . ($response ?: '(empty)'));
                $result['resultDescription'] = 'Respuesta inválida del servidor de pagos.';

                return $result;
            }

            $resultCode = (string) $objRequest['result']['code'];
            $result['resultCode'] = $resultCode;
            $result['resultDescription'] = (string) ($objRequest['result']['description'] ?? '');

            if ($resultCode === '000.200.100' || $resultCode === '000.000.000') {
                $result['checkoutId'] = (string) ($objRequest['id'] ?? '');
            } else {
                $this->safeLog('error', 'Checkout creation rejected [' . $resultCode . ']: ' . $result['resultDescription'], [
                    'parameterErrors' => $objRequest['result']['parameterErrors'] ?? [],
                ]);
            }
        } catch (\Throwable $e) {
            $this->safeLog('error', 'Error trying to get checkoutId: ' . $e->getMessage());
            $result['resultDescription'] = $e->getMessage();
        }

        return $result;
    }

    private function getAuth(DatafastRequest $datafastRequest): string
    {
        return 'Authorization: Bearer ' . $datafastRequest->getBearerToken();
    }

    /**
     * Construye el cuerpo principal hacia POST /v1/checkouts aplicando las reglas de
     * Datafast Dataweb Fase 2 y manteniendo estrictamente separados:
     * - Titular y domicilio bancario de la tarjeta: customer.* y billing.*
     * - Destino de entrega del pedido en PrestaShop: shipping.*
     *
     * @return array<string, mixed>
     */
    public function buildInitialBody(Payment $payment): array
    {
        $amount = $payment->getAmount();
        $customer = $payment->getCustomerInfo();
        $datafastRequest = $payment->getRequest();

        $billingCountry = PayerNormalizer::normalizeCountryIso((string) $customer->getBillingCountry(), 'EC');
        $shippingCountry = PayerNormalizer::normalizeCountryIso((string) $customer->getCountry(), 'EC');

        $names = PayerNormalizer::normalizePersonNames(
            (string) $customer->getGivenName(),
            (string) $customer->getSurname()
        );
        $givenName = $names['valid'] ? $names['given_name'] : mb_substr(trim((string) $customer->getGivenName()) ?: 'Cliente', 0, 48, 'UTF-8');
        $surname = $names['valid'] ? $names['surname'] : mb_substr(trim((string) $customer->getSurname()) ?: 'Titular', 0, 48, 'UTF-8');
        $middleName = mb_substr(trim((string) $customer->getMiddleName()), 0, 48, 'UTF-8');

        $docNorm = PayerNormalizer::normalizeDocument(
            (string) $customer->getIdentificationDocId(),
            $billingCountry,
            $customer->getIdentificationDocType()
        );
        $docType = $docNorm['valid'] ? $docNorm['doc_type'] : $customer->getIdentificationDocType();
        $docId = $docNorm['valid']
            ? $docNorm['doc_id']
            : substr(preg_replace('/[^A-Z0-9]/', '', strtoupper((string) $customer->getIdentificationDocId())) ?? '', 0, 10);

        $phoneNorm = PayerNormalizer::normalizePhone((string) $customer->getPhoneNumber());
        $phone = $phoneNorm['valid']
            ? $phoneNorm['phone']
            : substr(preg_replace('/\D/', '', (string) $customer->getPhoneNumber()) ?? '', 0, 25);

        $rawIp = trim((string) $customer->getIp());
        $clientIp = ($rawIp !== '' && $rawIp !== '0.0.0.0' && filter_var($rawIp, FILTER_VALIDATE_IP) !== false)
            ? $rawIp
            : PayerNormalizer::resolveClientIp();

        $billingCity = PayerNormalizer::normalizeCity($customer->getBillingCity(), $billingCountry);
        $billingStreet = PayerNormalizer::normalizeStreet((string) $customer->getBillingAddress(), 'Domicilio ' . $billingCity);
        $billingPostcode = PayerNormalizer::normalizePostcode((string) $customer->getBillingPostCode());

        $shippingCity = PayerNormalizer::normalizeCity($customer->getShippingCity(), $shippingCountry);
        $shippingStreet = PayerNormalizer::normalizeStreet((string) $customer->getShippingAddress(), $billingStreet);
        $shippingPostcode = PayerNormalizer::normalizePostcode($customer->getShippingPostCode());

        return [
            'entityId' => $datafastRequest->getEntityId(),
            'amount' => $this->toDecimalNumber($amount->getTotal()),
            'currency' => DatafastRequest::CURRENCY,
            'paymentType' => DatafastRequest::PAYMENT_TYPE,
            'customer.givenName' => $givenName,
            'customer.middleName' => $middleName,
            'customer.surname' => $surname,
            'customer.ip' => $clientIp,
            'customer.merchantCustomerId' => (string) $customer->getMerchantCustomerId(),
            'merchantTransactionId' => $datafastRequest->getPrefijoTrx() . date('YmdHisv'),
            'customer.email' => substr(trim((string) $customer->getEmail()), 0, 128),
            'customer.identificationDocType' => $docType,
            'customer.identificationDocId' => $docId,
            'customer.phone' => $phone,

            // Datos de facturación bancaria del titular de la tarjeta
            'billing.street1' => $billingStreet,
            'billing.city' => $billingCity,
            'billing.country' => $billingCountry,
            'billing.postcode' => $billingPostcode,

            // Datos de entrega del pedido en PrestaShop (independientes del titular de la tarjeta)
            'shipping.street1' => $shippingStreet,
            'shipping.city' => $shippingCity,
            'shipping.country' => $shippingCountry,
            'shipping.postcode' => $shippingPostcode,

            'risk.parameters[USER_DATA2]' => $datafastRequest->getRisk(),

            'customParameters[SHOPPER_MID]' => $datafastRequest->getMid(),
            'customParameters[SHOPPER_TID]' => $datafastRequest->getTid(),
            'customParameters[SHOPPER_ECI]' => $datafastRequest->getEci(),
            'customParameters[SHOPPER_PSERV]' => $datafastRequest->getProveedor(),

            'customParameters[SHOPPER_VAL_BASE0]' => $this->toDecimalNumber($amount->getSubtotalIVA0()),
            'customParameters[SHOPPER_VAL_BASEIMP]' => $this->toDecimalNumber($amount->getSubtotalIVA()),
            'customParameters[SHOPPER_VAL_IVA]' => $this->toDecimalNumber($amount->getIva()),
            'customParameters[SHOPPER_VERSIONDF]' => '2',
        ];
    }

    /**
     * @return array<string, string>
     */
    protected function buildInitialBodyRefund(DatafastRequest $request): array
    {
        return [
            'entityId' => $request->getEntityId(),
            'paymentType' => DatafastRequest::PAYMENT_TYPEREFUND,
            'currency' => DatafastRequest::CURRENCY,
            'amount' => $this->toDecimalNumber($request->getAmount()),
            'customParameters[SHOPPER_VERSIONDF]' => '2',
        ];
    }

    private function toDecimalNumber(float $number): string
    {
        return number_format(round($number, 2), 2, '.', '');
    }

    /**
     * @return array<string, mixed>
     */
    protected function addItemsToBody(Payment $payment): array
    {
        $body = [];
        $productCount = 0;
        foreach ($payment->getProductInfo() as $allProducts) {
            if (!is_iterable($allProducts)) {
                continue;
            }
            foreach ($allProducts as $product) {
                $name = mb_substr(trim(strip_tags((string) $product->getName())) ?: ('Item ' . ($productCount + 1)), 0, 255, 'UTF-8');
                $desc = mb_substr(trim(strip_tags((string) $product->getDescription())) ?: $name, 0, 255, 'UTF-8');
                $body['cart.items[' . $productCount . '].name'] = $name;
                $body['cart.items[' . $productCount . '].description'] = $desc;
                $body['cart.items[' . $productCount . '].price'] = $this->toDecimalNumber((float) $product->getPrice());
                $body['cart.items[' . $productCount . '].quantity'] = (int) $product->getQuantity();
                ++$productCount;
            }
        }

        return $body;
    }

    /**
     * @return array<string, string>
     */
    private function getRiskParams(Payment $payment): array
    {
        return [
            'testMode' => 'EXTERNAL',
        ];
    }

    /**
     * @return array<string, string>
     */
    private function getRiskParamsRefund(DatafastRequest $request): array
    {
        return [
            'testMode' => 'EXTERNAL',
        ];
    }

    /**
     * Soporta tanto filas de BD `[['token' => '...']]` como arreglos planos de tokens `['...']`.
     *
     * @return array<string, string>
     */
    private function getRegistrations(Payment $payment): array
    {
        $registrations = [];
        $seen = [];
        $registrationsCount = 0;

        foreach ($payment->getRegistrations() as $entry) {
            if (is_string($entry)) {
                $token = trim($entry);
                if ($token !== '' && !isset($seen[$token])) {
                    $registrations['registrations[' . $registrationsCount . '].id'] = $token;
                    $seen[$token] = true;
                    ++$registrationsCount;
                }
            } elseif (is_iterable($entry)) {
                foreach ($entry as $subValue) {
                    $token = is_string($subValue) ? trim($subValue) : '';
                    if ($token !== '' && !isset($seen[$token])) {
                        $registrations['registrations[' . $registrationsCount . '].id'] = $token;
                        $seen[$token] = true;
                        ++$registrationsCount;
                    }
                }
            }
        }

        return $registrations;
    }

    private function getLogger(): ?Logger
    {
        try {
            $logFolder = Constants::LOGGER_FOLDER;
            if (!file_exists($logFolder)) {
                mkdir($logFolder, 0777, true);
            }
            $logger = new Logger('PaymentService');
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
            // Logger no disponible
        }
    }

    public function processPayment(DatafastRequest $datafastRequest): string
    {
        try {
            $resourcePathUri = $datafastRequest->getResourcePathUri() . '?entityId=' . $datafastRequest->getEntityId();
            $authBearer = $this->getAuth($datafastRequest);

            $ambiente = $datafastRequest->isTestMode();
            $verifyPeer = !($ambiente == '1' || $ambiente === true);

            $ch = curl_init();
            curl_setopt($ch, CURLOPT_URL, $resourcePathUri);
            curl_setopt($ch, CURLOPT_HTTPHEADER, [$authBearer]);
            curl_setopt($ch, CURLOPT_CUSTOMREQUEST, 'GET');
            curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, $verifyPeer);
            curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
            curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 10);
            curl_setopt($ch, CURLOPT_TIMEOUT, 25);
            $response = curl_exec($ch);
            if (curl_errno($ch) || $response === false) {
                $error = curl_error($ch);
                curl_close($ch);

                return $error;
            }
            curl_close($ch);

            return $response;
        } catch (\Throwable $e) {
            $this->safeLog('error', 'Error trying to process payment.', $e->getTrace());

            return '';
        }
    }

    public function requestRefund(DatafastRequest $datafastRequest): string
    {
        $response = '';

        try {
            $checkOutUri = $datafastRequest->getResourcePathUriRefund() . '/' . $datafastRequest->getTransactionId();
            $authbearer = $this->getAuth($datafastRequest);
            $body = $this->buildInitialBodyRefund($datafastRequest);

            $ambiente = $datafastRequest->isTestMode();
            if ($ambiente == '1' || $ambiente === true) {
                $verifyPeer = false;
                $riskBody = $this->getRiskParamsRefund($datafastRequest);
                $body = array_merge($body, $riskBody);
            } else {
                $verifyPeer = true;
            }

            $body = http_build_query($body);
            $ch = curl_init();
            curl_setopt($ch, CURLOPT_URL, $checkOutUri);
            curl_setopt($ch, CURLOPT_HTTPHEADER, [$authbearer]);
            curl_setopt($ch, CURLOPT_POST, 1);
            curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
            curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, $verifyPeer);
            curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
            curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 10);
            curl_setopt($ch, CURLOPT_TIMEOUT, 25);
            $response = curl_exec($ch);

            if (curl_errno($ch) || $response === false) {
                $error = curl_error($ch);
                curl_close($ch);

                return $error;
            }
            curl_close($ch);

            $this->safeLog('debug', 'Response Body', (array) $response);
        } catch (\Throwable $e) {
            $this->safeLog('error', 'Error trying to process refund.', $e->getTrace());
        }

        return $response;
    }
}
