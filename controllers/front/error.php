<?php

use datafast\payment\datafast\payment\model\Message;

if (!defined('_PS_VERSION_')) {
    exit;
}

/**
 * Controlador de presentación de errores de pago Datafast.
 *
 * Cuenta con doble nivel de protección anti-página-en-blanco:
 * 1. Usa la herencia estándar `{extends file='page.tpl'}` compatible con cualquier tema PS 1.7 / 8 / 9.
 * 2. Si el motor Smarty o un override del tema lanzara cualquier excepción/error fatal en `display()`,
 *    intercepta `\Throwable` y renderiza un comprobante HTML autónomo de emergencia (0 dependencias).
 */
class datafastErrorModuleFrontController extends ModuleFrontController
{
    public $auth = false;
    public $ssl = true;

    private string $resolvedErrorMessage = '';
    private string $resolvedErrorCode = '';
    private string $resolvedBankDetail = '';
    private string $resolvedRetryUrl = '';
    private string $resolvedCartUrl = '';
    /** @var string[] */
    private array $resolvedAdvice = [];

    public function initContent()
    {
        try {
            parent::initContent();
        } catch (\Throwable $e) {
            // Si algún hook del tema falla en parent::initContent(), continuamos con el respaldo
            PrestaShopLogger::addLog('[Datafast] Advertencia en error::initContent: ' . $e->getMessage(), 2);
        }

        $cookie = Context::getContext()->cookie;
        $urlCode = preg_replace('/[^A-Za-z0-9._\-]/', '', (string) Tools::getValue('code')) ?? '';

        $errorCode = ($cookie && !empty($cookie->errorCode)) ? (string) $cookie->errorCode : $urlCode;
        $errorMessage = ($cookie && !empty($cookie->errorMessage)) ? (string) $cookie->errorMessage : '';
        $errorBankDetail = ($cookie && !empty($cookie->errorBankDetail)) ? (string) $cookie->errorBankDetail : '';

        if ($errorMessage === '' && $errorCode !== '') {
            $errorMessage = Message::getClientMessageDescription($errorCode);
        }
        if ($errorMessage === '') {
            $errorMessage = 'No fue posible completar el pago con la tarjeta indicada. Por favor, verifique los datos del titular o intente con otra tarjeta.';
        }

        $defaultOrderUrl = $this->context->link->getPageLink('order', true, null, ['step' => 3]);
        $retryUrl = ($cookie && !empty($cookie->errorRetryUrl)) ? (string) $cookie->errorRetryUrl : $defaultOrderUrl;
        $cartUrl = $this->context->link->getPageLink('cart', true);

        $isPaidPendingOrder = ($errorCode === 'PAID_ORDER_PENDING_SYNC');
        $adviceList = $isPaidPendingOrder
            ? ['Conserve el código de referencia/autorización mostrado arriba y contáctenos por WhatsApp o correo para confirmar su pedido sin realizar un nuevo cobro.']
            : Message::getActionableAdvice($errorCode);

        $this->resolvedErrorMessage = $errorMessage;
        $this->resolvedErrorCode = $errorCode;
        $this->resolvedBankDetail = ($errorBankDetail !== '' && $errorBankDetail !== $errorMessage) ? $errorBankDetail : '';
        $this->resolvedRetryUrl = $retryUrl;
        $this->resolvedCartUrl = $cartUrl;
        $this->resolvedAdvice = $adviceList;

        $this->context->smarty->assign([
            'error_msg' => $this->resolvedErrorMessage,
            'error_code' => $this->resolvedErrorCode,
            'error_bank_detail' => $this->resolvedBankDetail,
            'is_paid_pending_sync' => $isPaidPendingOrder,
            'advice_list' => $this->resolvedAdvice,
            'redirect' => $this->resolvedRetryUrl,
            'cart_url' => $this->resolvedCartUrl,
        ]);

        try {
            $this->setTemplate('module:datafast/views/templates/front/error.tpl');
        } catch (\Throwable $e) {
            PrestaShopLogger::addLog('[Datafast] Fallo en setTemplate(error.tpl), activando vista HTML de emergencia: ' . $e->getMessage(), 3);
            $this->renderEmergencyHtmlAndExit();
        }
    }

    public function display()
    {
        try {
            return parent::display();
        } catch (\Throwable $e) {
            PrestaShopLogger::addLog('[Datafast] Fallo Smarty en display(error.tpl), activando vista HTML de emergencia: ' . $e->getMessage(), 3);
            $this->renderEmergencyHtmlAndExit();

            return true;
        }
    }

    /**
     * Renderiza una página HTML completa, limpia y responsiva sin depender de Smarty ni del tema activo.
     * Garantiza que jamás pueda mostrarse una pantalla en blanco al comprador.
     */
    private function renderEmergencyHtmlAndExit(): void
    {
        if (!headers_sent()) {
            http_response_code(200);
            header('Content-Type: text/html; charset=utf-8');
        }

        $shopName = htmlspecialchars((string) ($this->context->shop->name ?? 'Tienda en línea'), ENT_QUOTES, 'UTF-8');
        $msg = htmlspecialchars($this->resolvedErrorMessage, ENT_QUOTES, 'UTF-8');
        $code = htmlspecialchars($this->resolvedErrorCode, ENT_QUOTES, 'UTF-8');
        $detail = htmlspecialchars($this->resolvedBankDetail, ENT_QUOTES, 'UTF-8');
        $retry = htmlspecialchars($this->resolvedRetryUrl !== '' ? $this->resolvedRetryUrl : 'index.php?controller=order', ENT_QUOTES, 'UTF-8');
        $cart = htmlspecialchars($this->resolvedCartUrl !== '' ? $this->resolvedCartUrl : 'index.php?controller=cart', ENT_QUOTES, 'UTF-8');

        $tipsHtml = '';
        foreach ($this->resolvedAdvice as $tip) {
            $tipsHtml .= '<li style="margin-bottom:6px;">' . htmlspecialchars($tip, ENT_QUOTES, 'UTF-8') . '</li>';
        }

        echo '<!DOCTYPE html><html lang="es"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">'
            . '<title>Estado del pago — ' . $shopName . '</title></head>'
            . '<body style="background:#f1f5f9;margin:0;padding:24px;font-family:-apple-system,BlinkMacSystemFont,Segoe UI,Roboto,sans-serif;color:#1e293b;">'
            . '<main style="max-width:700px;margin:24px auto;background:#fff;border-radius:12px;padding:28px;box-shadow:0 4px 16px rgba(15,23,42,0.08);">'
            . '<div style="font-size:13px;font-weight:600;color:#64748b;margin-bottom:6px;">' . $shopName . '</div>'
            . '<h2 style="color:#991b1b;margin:0 0 14px;font-size:21px;">No pudimos completar su pago</h2>'
            . '<div style="background:#fef2f2;border:1px solid #fecaca;color:#991b1b;padding:14px 16px;border-radius:8px;line-height:1.5;">'
            . '<strong>Detalle:</strong> ' . $msg
            . ($detail !== '' ? '<div style="font-size:12.5px;margin-top:4px;">Respuesta del banco: ' . $detail . '</div>' : '')
            . ($code !== '' ? '<div style="font-size:12px;margin-top:5px;">Código de referencia: <code>' . $code . '</code></div>' : '')
            . '</div>'
            . ($tipsHtml !== '' ? '<div style="background:#f8fafc;border:1px solid #cbd5e1;border-radius:8px;padding:16px;margin:16px 0;">'
                . '<strong style="display:block;margin-bottom:8px;">Recomendaciones para completar su pago:</strong>'
                . '<ul style="margin:0;padding-left:20px;line-height:1.5;">' . $tipsHtml . '</ul></div>' : '')
            . '<p style="font-size:13.5px;color:#475569;margin-bottom:18px;">Sus productos y su dirección de entrega siguen guardados en su carrito.</p>'
            . '<div style="display:flex;flex-wrap:wrap;gap:12px;">'
            . '<a href="' . $retry . '" style="background:#0f4c81;color:#fff;text-decoration:none;padding:11px 20px;border-radius:7px;font-weight:600;">Volver a intentar el pago</a>'
            . '<a href="' . $cart . '" style="background:#f1f5f9;color:#334155;border:1px solid #cbd5e1;text-decoration:none;padding:11px 18px;border-radius:7px;font-weight:600;">Revisar mi carrito</a>'
            . '</div></main></body></html>';
        exit;
    }
}
