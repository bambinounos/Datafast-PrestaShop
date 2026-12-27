<?php

use datafast\payment\PayerNormalizer;
use datafast\payment\PaymentService;
use datafast\payment\datafast\payment\Config;
use datafast\payment\datafast\payment\model\Payment;
use datafast\payment\model\Amount;
use datafast\payment\model\CartInfo;
use datafast\payment\model\CustomerInfo;
use datafast\payment\model\ProductInfo;
use datafast\payment\model\DatafastPaymentLink;

/**
 * Página pública de pago por link (sin login / sin registro del cliente).
 * Soporta tarjetas nacionales (Ecuador) e internacionales (Colombia, EE. UU., etc.)
 * y muestra el widget seguro COPYandPAY de Datafast.
 */
class datafastPaylinkModuleFrontController extends ModuleFrontController
{
    public $auth = false;
    public $ssl = true;

    public function initContent()
    {
        parent::initContent();

        $this->context->smarty->assign(
            'datafast_theme_has_helpers',
            is_file(_PS_THEME_DIR_ . 'templates/_partials/helpers.tpl')
        );

        DatafastPaymentLink::ensureSchemaColumns();

        $token = trim((string) Tools::getValue('t'));
        $link = DatafastPaymentLink::getByToken($token);

        if (!$link) {
            $this->renderMessage('Este link de pago no es válido o no existe.');

            return;
        }
        if ($link['status'] === DatafastPaymentLink::STATUS_PAID) {
            $this->renderMessage('Este link de pago ya fue pagado. ¡Gracias por su compra!');

            return;
        }
        if ($link['status'] === DatafastPaymentLink::STATUS_CANCELLED) {
            $this->renderMessage('Este link de pago fue cancelado por el comercio.');

            return;
        }
        if (DatafastPaymentLink::isExpired($link)) {
            DatafastPaymentLink::markStatus($token, DatafastPaymentLink::STATUS_EXPIRED);
            $this->renderMessage('Este link de pago expiró. Solicite uno nuevo al comercio.');

            return;
        }

        $initialCountry = PayerNormalizer::normalizeCountryIso(
            (string) Tools::getValue('payer_country', $link['payer_country'] ?? 'EC'),
            'EC'
        );
        $initialDocType = strtoupper((string) Tools::getValue(
            'payer_doc_type',
            $link['payer_doc_type'] ?? ($initialCountry === 'EC' ? 'IDCARD' : 'PASSPORT')
        ));

        $this->context->smarty->assign([
            'paylink_state' => 'form',
            'paylink_token' => $token,
            'paylink_amount' => number_format((float) $link['amount'], 2),
            'paylink_reference' => $link['reference'],
            'paylink_description' => $link['description'],
            'paylink_form_action' => $this->context->link->getModuleLink('datafast', 'paylink', ['t' => $token], true),
            'shop_name' => $this->context->shop->name,
            'paylink_error' => '',
            'issuing_countries' => PayerNormalizer::getCardIssuingCountries((int) $this->context->language->id),
            'payer_name' => Tools::getValue('payer_name', $link['payer_name']),
            'payer_email' => Tools::getValue('payer_email', $link['payer_email']),
            'payer_country' => $initialCountry,
            'payer_doc_type' => $initialDocType,
            'payer_dni' => Tools::getValue('payer_dni', $link['payer_dni']),
            'payer_phone' => Tools::getValue('payer_phone', $link['payer_phone']),
            'payer_city' => Tools::getValue('payer_city', $link['payer_city'] ?? ''),
        ]);

        if (Tools::isSubmit('submitDatafastPayer')) {
            $rawPayer = [
                'name' => trim((string) Tools::getValue('payer_name')),
                'email' => trim((string) Tools::getValue('payer_email')),
                'country' => PayerNormalizer::normalizeCountryIso((string) Tools::getValue('payer_country', 'EC')),
                'doc_type' => trim((string) Tools::getValue('payer_doc_type', 'AUTO')),
                'dni' => trim((string) Tools::getValue('payer_dni')),
                'phone' => trim((string) Tools::getValue('payer_phone')),
                'city' => trim((string) Tools::getValue('payer_city')),
            ];

            $validation = PayerNormalizer::validatePayerPayload([
                'full_name' => $rawPayer['name'],
                'email' => $rawPayer['email'],
                'billing_country' => $rawPayer['country'],
                'doc_type' => $rawPayer['doc_type'],
                'doc_id' => $rawPayer['dni'],
                'phone' => $rawPayer['phone'],
                'billing_city' => $rawPayer['city'] !== '' ? $rawPayer['city'] : ($rawPayer['country'] === 'EC' ? 'Quito' : ''),
            ]);

            if (!$validation['valid']) {
                $this->context->smarty->assign('paylink_error', $validation['first_error']);
            } else {
                $norm = $validation['data'];
                $rawPayer['doc_type'] = $norm['doc_type'];
                $rawPayer['dni'] = $norm['doc_raw'];
                DatafastPaymentLink::savePayer($token, $rawPayer);

                $checkoutId = $this->buildCheckout($link, $norm);
                if (empty($checkoutId)) {
                    $this->context->smarty->assign(
                        'paylink_error',
                        'No se pudo iniciar la sesión segura de pago con Datafast. Por favor, verifique sus datos e intente nuevamente.'
                    );
                } else {
                    DatafastPaymentLink::saveCheckoutId($token, $checkoutId);
                    $this->assignWidget($link, $token, $checkoutId, $norm);
                }
            }
        }

        $this->setTemplate('module:datafast/views/templates/front/paylink.tpl');
    }

    public function display()
    {
        try {
            return parent::display();
        } catch (\Throwable $e) {
            PrestaShopLogger::addLog('[Datafast] Fallo Smarty en paylink::display: ' . $e->getMessage(), 3);
            if (!headers_sent()) {
                http_response_code(200);
                header('Content-Type: text/html; charset=utf-8');
            }
            $msg = htmlspecialchars((string) ($this->context->smarty->getTemplateVars('paylink_message') ?: 'Enlace de pago temporalmente no disponible. Por favor, recargue la página.'), ENT_QUOTES, 'UTF-8');
            echo '<!DOCTYPE html><html lang="es"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Pago en línea</title></head>'
                . '<body style="font-family:sans-serif;background:#f8fafc;padding:24px;"><div style="max-width:600px;margin:30px auto;background:#fff;padding:24px;border-radius:10px;border:1px solid #cbd5e1;">'
                . '<h3>Pago en línea — Datafast</h3><p>' . $msg . '</p></div></body></html>';
            exit;
        }
    }

    private function renderMessage(string $message): void
    {
        $this->context->smarty->assign([
            'paylink_state' => 'message',
            'paylink_message' => $message,
            'shop_name' => $this->context->shop->name,
        ]);
        $this->setTemplate('module:datafast/views/templates/front/paylink.tpl');
    }

    /**
     * Construye el checkout en Datafast reutilizando PaymentService/Config/PayerNormalizer,
     * soportando pagadores nacionales e internacionales.
     *
     * @param array<string, mixed> $link
     * @param array<string, string> $normPayer
     */
    private function buildCheckout(array $link, array $normPayer): string
    {
        try {
            $request = (new Config())->getDatafastRequest();

            $amount = new Amount();
            $amount->setTotal((float) $link['amount']);
            $amount->setSubtotalIVA((float) $link['amount_ivaimp']);
            $amount->setSubtotalIVA0((float) $link['amount_iva0']);

            $reference = ($link['reference'] !== '' && $link['reference'] !== null)
                ? PayerNormalizer::normalizeStreet((string) $link['reference'], 'Punto de venta')
                : 'Punto de venta';

            $customerInfo = new CustomerInfo(
                $normPayer['given_name'],
                '',
                $normPayer['surname'],
                PayerNormalizer::resolveClientIp(),
                'PL' . (int) $link['id_paymentlink'],
                (string) $link['token'],
                $normPayer['email'],
                $normPayer['doc_id'],
                $normPayer['phone'],
                $reference,
                'EC',
                $normPayer['billing_street'] !== '' ? $normPayer['billing_street'] : $reference,
                $normPayer['billing_country'],
                $normPayer['billing_postcode'],
                $normPayer['doc_type'],
                $normPayer['billing_city'],
                'Quito',
                '000000'
            );

            $payment = new Payment();
            $payment->setRequest($request);
            $payment->setAmount($amount);
            $payment->setProductInfo([$this->buildProductInfo($link)]);
            $payment->setCustomerInfo($customerInfo);
            $payment->setRegistrations([]);
            $payment->setCartInfo(new CartInfo(0));

            return (string) (new PaymentService())->requestCheckoutId($payment);
        } catch (\Throwable $e) {
            PrestaShopLogger::addLog('[Datafast] paylink buildCheckout error: ' . $e->getMessage(), 3);

            return '';
        }
    }

    /**
     * @return ProductInfo[]
     */
    private function buildProductInfo(array $link): array
    {
        $items = [];
        if ($link['link_type'] === DatafastPaymentLink::TYPE_CATALOG && !empty($link['product_refs'])) {
            $refs = json_decode($link['product_refs'], true);
            if (is_array($refs)) {
                $idLang = (int) $this->context->language->id;
                foreach ($refs as $ref) {
                    $idProduct = (int) ($ref['id_product'] ?? 0);
                    $qty = (int) ($ref['qty'] ?? 1);
                    if ($idProduct <= 0) {
                        continue;
                    }
                    $product = new Product($idProduct, false, $idLang);
                    $name = is_array($product->name) ? (string) reset($product->name) : (string) $product->name;
                    if ($name === '') {
                        $name = 'Producto #' . $idProduct;
                    }
                    $price = (float) Product::getPriceStatic($idProduct, true, 0, 2);
                    $items[] = new ProductInfo($name, $name, $price, $qty > 0 ? $qty : 1);
                }
            }
        }

        if (count($items) === 0) {
            $name = ($link['reference'] !== '' && $link['reference'] !== null) ? $link['reference'] : 'Pago';
            $desc = ($link['description'] !== '' && $link['description'] !== null) ? $link['description'] : 'Pago por link Datafast';
            $items[] = new ProductInfo($name, $desc, (float) $link['amount'], 1);
        }

        return $items;
    }

    /**
     * @param array<string, mixed> $link
     * @param array<string, string> $normPayer
     */
    private function assignWidget(array $link, string $token, string $checkoutId, array $normPayer): void
    {
        $request = (new Config())->getDatafastRequest();

        $style = (Configuration::get('DATAFAST_STYLE') == '1') ? 'card' : 'plain';
        $requirecvv = (Configuration::get('DATAFAST_CVV') == '1') ? 'true' : 'false';
        $isInternational = ($normPayer['billing_country'] !== 'EC');

        $termtypes = [];
        $defaultTermType = '00';
        $defaultInstallments = '0';
        if (!$isInternational && class_exists('DatafastInstallments')) {
            $rows = DatafastInstallments::getsInstallmentsTermTypeConfiguration();
            if ($rows) {
                $i = 0;
                foreach ($rows as $row) {
                    $termtypes[$i]['name'] = $row['name'];
                    $termtypes[$i]['code'] = $row['code'];
                    if ($i === 0) {
                        $defaultTermType = $row['codeTermType'];
                        $defaultInstallments = $row['installments'];
                    }
                    ++$i;
                }
            }
        }

        $this->context->smarty->assign([
            'paylink_state' => 'widget',
            'checkScript' => $request->getCheckoutScript() . $checkoutId,
            'action' => $this->context->link->getModuleLink('datafast', 'paylinkresult', ['t' => $token], true),
            'style' => $style,
            'requirecvv' => $requirecvv,
            'customertoken' => 'false',
            'termtypes' => $termtypes,
            'defaultTermType' => $defaultTermType,
            'defaultInstallments' => $defaultInstallments,
            'is_international' => $isInternational,
            'payer_country_iso' => $normPayer['billing_country'],
            'card_holder_suggestion' => $normPayer['card_holder'],
            'removetoken' => '',
        ]);
    }
}
