<?php

use datafast\payment\model\DatafastCardWallet;
use datafast\payment\model\Environment;

if (!defined('_PS_VERSION_')) {
    exit;
}

/**
 * Elimina de forma segura una tarjeta tokenizada de la billetera del cliente,
 * verificando estrictamente la propiedad (`customer_id`) del usuario autenticado.
 */
class datafastAjaxcallModuleFrontController extends ModuleFrontController
{
    public $ssl = true;
    public $ajax = true;

    public function initContent()
    {
        parent::initContent();
        header('Content-Type: application/json; charset=utf-8');

        $isJsonRequest = ((string) Tools::getValue('format') === 'json') || ((int) Tools::getValue('card_id') > 0);

        if (!$this->context->customer || !$this->context->customer->isLogged()) {
            $this->outputResult($isJsonRequest, false, 'Debe iniciar sesión para gestionar sus tarjetas guardadas.');
        }

        $csrfProvided = trim((string) Tools::getValue('csrf_token'));
        if ($isJsonRequest && ($csrfProvided === '' || !hash_equals(Tools::getToken(false), $csrfProvided))) {
            $this->outputResult(true, false, 'Su sesión expiró. Recargue la página e intente nuevamente.');
        }

        $customerId = (int) $this->context->customer->id;
        $cardId = (int) Tools::getValue('card_id');
        $rawToken = trim((string) Tools::getValue('token'));

        $ownedCard = null;
        if ($cardId > 0) {
            $ownedCard = DatafastCardWallet::getOwnedCardById($cardId, $customerId);
        } elseif ($rawToken !== '') {
            $ownedCard = DatafastCardWallet::getOwnedCardByToken($rawToken, $customerId);
        }

        if (!$ownedCard) {
            $this->outputResult($isJsonRequest, false, 'La tarjeta indicada no existe o ya fue eliminada.');
        }

        $tokenToDelete = (string) $ownedCard['token'];
        $responseJson = $this->deleteCardRequest($tokenToDelete);
        $response = json_decode($responseJson, true);
        $resultCode = is_array($response) ? (string) ($response['result']['code'] ?? '') : '';

        // Códigos de baja exitosa en OPPWA o de token ya inexistente/expirado en la bóveda remota
        $canRemoveLocally = in_array($resultCode, [
            '000.000.000',
            '000.200.100',
            '000.100.112',
            '000.100.110',
        ], true)
            || strpos($resultCode, '100.390.') === 0
            || strpos($resultCode, '200.300.404') === 0
            || strpos($resultCode, '700.400.') === 0
            || strpos($resultCode, '800.900.') === 0;

        if ($canRemoveLocally) {
            DatafastCardWallet::deactivateOwnedCard((int) $ownedCard['id'], $customerId);
            $this->outputResult($isJsonRequest, true, 'Tarjeta eliminada exitosamente.');
        }

        $this->outputResult($isJsonRequest, false, 'No fue posible eliminar la tarjeta en este momento. Intente nuevamente.');
    }

    private function outputResult(bool $asJson, bool $success, string $message): void
    {
        if ($asJson) {
            echo json_encode([
                'success' => $success,
                'message' => $message,
            ], JSON_UNESCAPED_UNICODE);
        } else {
            echo $success ? 'true' : 'false';
        }
        exit;
    }

    private function deleteCardRequest(string $token): string
    {
        $ambiente = Configuration::get('DATAFAST_DEV', null);
        $prodUrl = Configuration::get('DATAFAST_PRODULR', null);
        $devUrl = Configuration::get('DATAFAST_DEVURL', null);
        $entity = (string) Configuration::get('DATAFAST_ENTITY_ID', null);
        $bearer = (string) Configuration::get('DATAFAST_BEARER_TOKEN', null);

        $route = 'registrations/' . rawurlencode($token);
        if ($ambiente == '1') {
            $url = (($devUrl ?? '') == '2' ? Environment::TEST2 : Environment::TEST) . $route;
            $verifyPeer = false;
        } else {
            $url = (($prodUrl ?? '') == '2' ? Environment::PRODUCTION2 : Environment::PRODUCTION) . $route;
            $verifyPeer = true;
        }

        $url .= '?entityId=' . urlencode($entity);
        if ($ambiente == '1') {
            $url .= '&testMode=EXTERNAL';
        }

        $ch = curl_init();
        curl_setopt($ch, CURLOPT_URL, $url);
        curl_setopt($ch, CURLOPT_HTTPHEADER, ['Authorization: Bearer ' . $bearer]);
        curl_setopt($ch, CURLOPT_CUSTOMREQUEST, 'DELETE');
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, $verifyPeer);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 8);
        curl_setopt($ch, CURLOPT_TIMEOUT, 15);
        $responseData = curl_exec($ch);
        if (curl_errno($ch) || $responseData === false) {
            $error = curl_error($ch);
            curl_close($ch);

            return (string) json_encode(['error' => $error]);
        }
        curl_close($ch);

        return (string) $responseData;
    }
}
