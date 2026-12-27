<?php
include_once __DIR__ . '/src/classes/datafast/payment/model/Environment.php';
include_once __DIR__ . '/src/classes/datafast/payment/model/DatafastCardWallet.php';

use datafast\payment\model\DatafastCardWallet;
use datafast\payment\model\Environment;

require_once __DIR__ . '/../../config/config.inc.php';
require_once __DIR__ . '/../../init.php';

$context = Context::getContext();
if (!$context || !$context->customer || !$context->customer->isLogged() || !isset($_GET['token'])) {
    echo 'false';
    exit;
}

$customerId = (int) $context->customer->id;
$token = trim((string) $_GET['token']);
$ownedCard = DatafastCardWallet::getOwnedCardByToken($token, $customerId);

if (!$ownedCard) {
    echo 'false';
    exit;
}

$responseJson = deleteCardRequest((string) $ownedCard['token']);
$response = json_decode($responseJson, true);
$resultCode = is_array($response) ? (string) ($response['result']['code'] ?? '') : '';

if (in_array($resultCode, ['000.000.000', '000.200.100', '000.100.112', '000.100.110'], true)
    || strpos($resultCode, '100.390.') === 0
    || strpos($resultCode, '200.300.404') === 0) {
    DatafastCardWallet::deactivateOwnedCard((int) $ownedCard['id'], $customerId);
    echo 'true';
} else {
    echo 'false';
}
exit;

function deleteCardRequest(string $token): string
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
    $responseData = curl_exec($ch);
    if (curl_errno($ch) || $responseData === false) {
        $error = curl_error($ch);
        curl_close($ch);

        return (string) json_encode(['error' => $error]);
    }
    curl_close($ch);

    return (string) $responseData;
}
