<?php
/**
 * Upgrade 2.8.0 — Separación Titular vs. Envío, Billetera Multi-Tarjeta (estilo Amazon)
 * y Soporte de Tarjetas Internacionales (Checkout y Links de Pago).
 */
if (!defined('_PS_VERSION_')) {
    exit;
}

function upgrade_module_2_8_0($module)
{
    include_once __DIR__ . '/../src/classes/datafast/payment/model/DatafastCardWallet.php';
    include_once __DIR__ . '/../src/classes/datafast/payment/model/DatafastPaymentLink.php';

    if (class_exists('\datafast\payment\model\DatafastCardWallet')) {
        \datafast\payment\model\DatafastCardWallet::ensureSchema();
    }
    if (class_exists('\datafast\payment\model\DatafastPaymentLink')) {
        \datafast\payment\model\DatafastPaymentLink::ensureSchemaColumns();
    }

    Configuration::updateValue('DATAFAST_VERSION', '2.8.0');

    return true;
}
