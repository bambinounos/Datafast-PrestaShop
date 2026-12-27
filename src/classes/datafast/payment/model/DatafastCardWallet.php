<?php

namespace datafast\payment\model;

/**
 * Gestiona la billetera segura de múltiples tarjetas tokenizadas por cliente
 * (estilo Amazon) y el contexto efímero de cada checkoutId.
 *
 * Cumplimiento PCI-DSS:
 * - Jamás almacena números completos de tarjeta (PAN) ni códigos CVV.
 * - Únicamente conserva el token opaco `registrationId` emitido por Datafast,
 *   metadatos visuales enmascarados (marca, últimos 4 dígitos, vencimiento, titular)
 *   y los datos de validación bancaria del titular asociados a esa tarjeta
 *   (para que una tarjeta guardada de un familiar o del exterior apruebe en próximos pagos).
 */
class DatafastCardWallet
{
    private static bool $schemaChecked = false;

    /**
     * Garantiza de forma idempotente las columnas extendidas en `datafast_customertoken`
     * y la tabla `datafast_checkout_context`.
     */
    public static function ensureSchema(): void
    {
        if (self::$schemaChecked || !class_exists('\Db')) {
            return;
        }
        self::$schemaChecked = true;

        try {
            $db = \Db::getInstance();
            $tokenTable = _DB_PREFIX_ . 'datafast_customertoken';

            $existingCols = [];
            $colsRes = $db->executeS('SHOW COLUMNS FROM `' . pSQL($tokenTable) . '`');
            if (is_array($colsRes)) {
                foreach ($colsRes as $col) {
                    if (!empty($col['Field'])) {
                        $existingCols[strtolower((string) $col['Field'])] = true;
                    }
                }
            }

            if (!empty($existingCols)) {
                $newColumns = [
                    'brand' => 'VARCHAR(32) DEFAULT NULL',
                    'last4' => 'VARCHAR(4) DEFAULT NULL',
                    'holder_name' => 'VARCHAR(100) DEFAULT NULL',
                    'expiry_month' => 'VARCHAR(4) DEFAULT NULL',
                    'expiry_year' => 'VARCHAR(6) DEFAULT NULL',
                    'payer_given_name' => 'VARCHAR(64) DEFAULT NULL',
                    'payer_surname' => 'VARCHAR(64) DEFAULT NULL',
                    'payer_doc_type' => 'VARCHAR(16) DEFAULT NULL',
                    'payer_doc_id' => 'VARCHAR(20) DEFAULT NULL',
                    'payer_email' => 'VARCHAR(128) DEFAULT NULL',
                    'payer_phone' => 'VARCHAR(30) DEFAULT NULL',
                    'billing_country' => 'VARCHAR(2) DEFAULT NULL',
                    'billing_city' => 'VARCHAR(64) DEFAULT NULL',
                    'billing_street' => 'VARCHAR(120) DEFAULT NULL',
                    'billing_postcode' => 'VARCHAR(20) DEFAULT NULL',
                ];

                foreach ($newColumns as $colName => $definition) {
                    if (!isset($existingCols[$colName])) {
                        $db->execute(
                            'ALTER TABLE `' . pSQL($tokenTable) . '` ADD COLUMN `' . pSQL($colName) . '` ' . $definition
                        );
                    }
                }
            }

            // Ampliar columnas estrechas en datafast_transactions que causan fallos en MySQL STRICT_TRANS_TABLES
            $trxTable = _DB_PREFIX_ . 'datafast_transactions';
            $trxCols = $db->executeS('SHOW COLUMNS FROM `' . pSQL($trxTable) . '`');
            if (is_array($trxCols) && !empty($trxCols)) {
                $db->execute('ALTER TABLE `' . pSQL($trxTable) . '` MODIFY COLUMN `result_description` TEXT DEFAULT NULL');
                $db->execute('ALTER TABLE `' . pSQL($trxTable) . '` MODIFY COLUMN `extended_description` TEXT DEFAULT NULL');
                $db->execute('ALTER TABLE `' . pSQL($trxTable) . '` MODIFY COLUMN `acquirer_response` VARCHAR(64) DEFAULT NULL');
                $db->execute('ALTER TABLE `' . pSQL($trxTable) . '` MODIFY COLUMN `response` VARCHAR(64) DEFAULT NULL');
                $db->execute('ALTER TABLE `' . pSQL($trxTable) . '` MODIFY COLUMN `auth_code` VARCHAR(64) DEFAULT NULL');
                $db->execute('ALTER TABLE `' . pSQL($trxTable) . '` MODIFY COLUMN `acquirer_code` VARCHAR(64) DEFAULT NULL');
                $db->execute('ALTER TABLE `' . pSQL($trxTable) . '` MODIFY COLUMN `batch_no` VARCHAR(64) DEFAULT NULL');
                $db->execute('ALTER TABLE `' . pSQL($trxTable) . '` MODIFY COLUMN `reference_no` VARCHAR(64) DEFAULT NULL');
            }

            $engine = defined('_MYSQL_ENGINE_') ? _MYSQL_ENGINE_ : 'InnoDB';
            $db->execute(
                'CREATE TABLE IF NOT EXISTS `' . _DB_PREFIX_ . 'datafast_checkout_context` (
                    `id_context` INT(11) NOT NULL AUTO_INCREMENT PRIMARY KEY,
                    `checkout_id` VARCHAR(120) NOT NULL,
                    `cart_id` INT(11) NOT NULL DEFAULT 0,
                    `customer_id` INT(11) NOT NULL DEFAULT 0,
                    `saved_card_id` INT(11) DEFAULT NULL,
                    `payer_mode` VARCHAR(24) NOT NULL DEFAULT \'account\',
                    `payer_json` TEXT DEFAULT NULL,
                    `request_summary_json` TEXT DEFAULT NULL,
                    `created_at` DATETIME NOT NULL,
                    UNIQUE KEY `uniq_checkout_id` (`checkout_id`),
                    KEY `idx_cart_id` (`cart_id`)
                ) ENGINE=' . $engine . ' DEFAULT CHARSET=utf8mb4'
            );
        } catch (\Throwable $e) {
            if (class_exists('\PrestaShopLogger')) {
                \PrestaShopLogger::addLog('[Datafast] ensureSchema error: ' . $e->getMessage(), 2);
            }
        }
    }

    /**
     * Registra el contexto del pagador vinculado a un checkoutId para recuperarlo con certeza
     * tras la redirección de 3D Secure 2.x (sin depender únicamente de cookies cross-site).
     *
     * @param array<string, mixed> $payerData
     * @param array<string, mixed> $requestSummary
     */
    public static function saveCheckoutContext(
        string $checkoutId,
        int $cartId,
        int $customerId,
        string $payerMode,
        ?int $savedCardId,
        array $payerData,
        array $requestSummary = []
    ): void {
        if ($checkoutId === '' || !class_exists('\Db')) {
            return;
        }
        self::ensureSchema();

        try {
            $db = \Db::getInstance();
            $now = date('Y-m-d H:i:s');
            $payerJson = json_encode($payerData, JSON_UNESCAPED_UNICODE) ?: '{}';
            $reqJson = json_encode($requestSummary, JSON_UNESCAPED_UNICODE) ?: '{}';

            // Limpieza ligera de registros efímeros de más de 30 días
            $db->execute(
                'DELETE FROM `' . _DB_PREFIX_ . 'datafast_checkout_context`
                 WHERE `created_at` < \'' . pSQL(date('Y-m-d H:i:s', strtotime('-30 days'))) . '\''
            );

            $db->execute(
                'DELETE FROM `' . _DB_PREFIX_ . 'datafast_checkout_context`
                 WHERE `checkout_id` = \'' . pSQL($checkoutId) . '\''
            );

            $sql = 'INSERT INTO `' . _DB_PREFIX_ . 'datafast_checkout_context`
                (`checkout_id`, `cart_id`, `customer_id`, `saved_card_id`, `payer_mode`, `payer_json`, `request_summary_json`, `created_at`)
                VALUES (
                    \'' . pSQL($checkoutId) . '\',
                    ' . (int) $cartId . ',
                    ' . (int) $customerId . ',
                    ' . ($savedCardId !== null && $savedCardId > 0 ? (int) $savedCardId : 'NULL') . ',
                    \'' . pSQL($payerMode) . '\',
                    \'' . pSQL($payerJson) . '\',
                    \'' . pSQL($reqJson) . '\',
                    \'' . pSQL($now) . '\'
                )';
            $db->execute($sql);
        } catch (\Throwable $e) {
            // No interrumpir el pago si falla la bitácora contextual
        }
    }

    /**
     * Recupera el contexto del pagador asociado al checkoutId retornado por Datafast.
     *
     * @return array<string, mixed>|null
     */
    public static function getCheckoutContext(string $checkoutId, int $cartId = 0): ?array
    {
        if (!class_exists('\Db')) {
            return null;
        }
        self::ensureSchema();

        try {
            $db = \Db::getInstance();
            $row = null;

            if ($checkoutId !== '') {
                $row = $db->getRow(
                    'SELECT * FROM `' . _DB_PREFIX_ . 'datafast_checkout_context`
                     WHERE `checkout_id` = \'' . pSQL($checkoutId) . '\''
                );
            }

            if (!$row && $cartId > 0) {
                $row = $db->getRow(
                    'SELECT * FROM `' . _DB_PREFIX_ . 'datafast_checkout_context`
                     WHERE `cart_id` = ' . (int) $cartId . '
                     ORDER BY `id_context` DESC'
                );
            }

            if (!is_array($row) || empty($row)) {
                return null;
            }

            $row['payer'] = json_decode((string) ($row['payer_json'] ?? '{}'), true) ?: [];
            $row['request_summary'] = json_decode((string) ($row['request_summary_json'] ?? '{}'), true) ?: [];

            return $row;
        } catch (\Throwable $e) {
            return null;
        }
    }

    /**
     * Devuelve todas las tarjetas activas del cliente autenticado para mostrarlas
     * en la billetera del checkout (sin exponer el token secreto a la plantilla).
     *
     * @return array<int, array<string, mixed>>
     */
    public static function getCustomerCardsForUi(int $customerId): array
    {
        $rows = self::getActiveCardsRaw($customerId);
        $cards = [];
        $idx = 1;

        foreach ($rows as $row) {
            $brandCode = strtoupper(trim((string) ($row['brand'] ?? '')));
            $brandLabel = self::formatBrandLabel($brandCode);
            $last4 = trim((string) ($row['last4'] ?? ''));
            $holder = trim((string) ($row['holder_name'] ?? ''));
            if ($holder === '') {
                $holder = trim(((string) ($row['payer_given_name'] ?? '')) . ' ' . ((string) ($row['payer_surname'] ?? '')));
            }

            $expMonth = trim((string) ($row['expiry_month'] ?? ''));
            $expYear = trim((string) ($row['expiry_year'] ?? ''));
            $expiry = '';
            if ($expMonth !== '' && $expYear !== '') {
                $shortYear = strlen($expYear) === 4 ? substr($expYear, 2, 2) : $expYear;
                $expiry = str_pad($expMonth, 2, '0', STR_PAD_LEFT) . '/' . $shortYear;
            }

            $countryIso = strtoupper(trim((string) ($row['billing_country'] ?? 'EC'))) ?: 'EC';
            $maskedTitle = $last4 !== ''
                ? ($brandLabel . ' •••• ' . $last4)
                : ($brandLabel . ' guardada #' . $idx);

            $cards[] = [
                'id' => (int) $row['id'],
                'brand_code' => $brandCode !== '' ? $brandCode : 'CARD',
                'brand_label' => $brandLabel,
                'last4' => $last4,
                'masked_title' => $maskedTitle,
                'holder_name' => $holder !== '' ? strtoupper($holder) : 'Titular registrado',
                'expiry' => $expiry,
                'country_iso' => $countryIso,
                'is_international' => ($countryIso !== 'EC'),
                'payer_email' => (string) ($row['payer_email'] ?? ''),
            ];
            ++$idx;
        }

        return $cards;
    }

    /**
     * Obtiene una tarjeta activa verificando estrictamente que pertenezca al cliente en sesión.
     *
     * @return array<string, mixed>|null
     */
    public static function getOwnedCardById(int $cardId, int $customerId): ?array
    {
        if ($cardId <= 0 || $customerId <= 0 || !class_exists('\Db')) {
            return null;
        }
        self::ensureSchema();

        $sql = 'SELECT * FROM `' . _DB_PREFIX_ . 'datafast_customertoken`
                WHERE `id` = ' . (int) $cardId . '
                AND `customer_id` = \'' . pSQL((string) $customerId) . '\'
                AND `status` = \'1\'
                AND `token` <> \'\'';
        $row = \Db::getInstance()->getRow($sql);

        return is_array($row) && !empty($row) ? $row : null;
    }

    /**
     * Obtiene una tarjeta activa por token verificando estrictamente que pertenezca al cliente en sesión.
     *
     * @return array<string, mixed>|null
     */
    public static function getOwnedCardByToken(string $token, int $customerId): ?array
    {
        if ($token === '' || $customerId <= 0 || !class_exists('\Db')) {
            return null;
        }
        self::ensureSchema();

        $sql = 'SELECT * FROM `' . _DB_PREFIX_ . 'datafast_customertoken`
                WHERE `token` = \'' . pSQL($token) . '\'
                AND `customer_id` = \'' . pSQL((string) $customerId) . '\'
                AND `status` = \'1\'';
        $row = \Db::getInstance()->getRow($sql);

        return is_array($row) && !empty($row) ? $row : null;
    }

    /**
     * Guarda o actualiza de forma idempotente una tarjeta tokenizada tras un cobro aprobado,
     * vinculando los metadatos enmascarados y los datos de verificación bancaria de su titular.
     *
     * @param array<string, mixed> $paymentResponse
     * @param array<string, mixed>|null $payerData
     */
    public static function saveOrUpdateFromPayment(
        int $customerId,
        string $registrationId,
        array $paymentResponse,
        ?array $payerData = null,
        ?int $usedSavedCardId = null
    ): void {
        if ($customerId <= 0 || !class_exists('\Db')) {
            return;
        }
        self::ensureSchema();

        $db = \Db::getInstance();
        $now = date('Y-m-d H:i:s');

        $brand = strtoupper(substr(trim((string) ($paymentResponse['paymentBrand'] ?? '')), 0, 32));
        $last4 = substr(preg_replace('/\D/', '', (string) ($paymentResponse['card']['last4Digits'] ?? '')) ?? '', 0, 4);
        $holder = trim((string) ($paymentResponse['card']['holder'] ?? ($payerData['card_holder'] ?? '')));
        $holder = mb_substr($holder, 0, 100, 'UTF-8');
        $expMonth = substr(preg_replace('/\D/', '', (string) ($paymentResponse['card']['expiryMonth'] ?? '')) ?? '', 0, 4);
        $expYear = substr(preg_replace('/\D/', '', (string) ($paymentResponse['card']['expiryYear'] ?? '')) ?? '', 0, 6);

        // Si el cliente pagó usando una tarjeta guardada existente (p. ej. heredada de v2.7.4),
        // completamos sus metadatos visuales y de titular sin crear otra fila.
        if ($usedSavedCardId !== null && $usedSavedCardId > 0) {
            $owned = self::getOwnedCardById($usedSavedCardId, $customerId);
            if ($owned) {
                self::updateCardRow((int) $owned['id'], $registrationId !== '' ? $registrationId : (string) $owned['token'], $brand, $last4, $holder, $expMonth, $expYear, $payerData, $now);

                return;
            }
        }

        if ($registrationId === '') {
            return;
        }

        // 1. Verificar si este registrationId ya existe para este cliente
        $existingByToken = $db->getRow(
            'SELECT `id` FROM `' . _DB_PREFIX_ . 'datafast_customertoken`
             WHERE `token` = \'' . pSQL($registrationId) . '\'
             AND `customer_id` = \'' . pSQL((string) $customerId) . '\''
        );

        if (is_array($existingByToken) && !empty($existingByToken['id'])) {
            self::updateCardRow((int) $existingByToken['id'], $registrationId, $brand, $last4, $holder, $expMonth, $expYear, $payerData, $now);

            return;
        }

        // 2. Evitar duplicar visualmente el mismo plástico activo (misma marca, últimos 4 y vencimiento)
        if ($brand !== '' && $last4 !== '' && $expMonth !== '' && $expYear !== '') {
            $existingSamePlastic = $db->getRow(
                'SELECT `id` FROM `' . _DB_PREFIX_ . 'datafast_customertoken`
                 WHERE `customer_id` = \'' . pSQL((string) $customerId) . '\'
                 AND `status` = \'1\'
                 AND `brand` = \'' . pSQL($brand) . '\'
                 AND `last4` = \'' . pSQL($last4) . '\'
                 AND `expiry_month` = \'' . pSQL($expMonth) . '\'
                 AND `expiry_year` = \'' . pSQL($expYear) . '\''
            );
            if (is_array($existingSamePlastic) && !empty($existingSamePlastic['id'])) {
                self::updateCardRow((int) $existingSamePlastic['id'], $registrationId, $brand, $last4, $holder, $expMonth, $expYear, $payerData, $now);

                return;
            }
        }

        // 3. Insertar nueva tarjeta en la billetera del cliente
        $given = mb_substr((string) ($payerData['given_name'] ?? ''), 0, 64, 'UTF-8');
        $sur = mb_substr((string) ($payerData['surname'] ?? ''), 0, 64, 'UTF-8');
        $docType = substr((string) ($payerData['doc_type'] ?? ''), 0, 16);
        $docId = substr((string) ($payerData['doc_raw'] ?? ($payerData['doc_id'] ?? '')), 0, 20);
        $email = substr((string) ($payerData['email'] ?? ''), 0, 128);
        $phone = substr((string) ($payerData['phone'] ?? ''), 0, 30);
        $bCountry = substr((string) ($payerData['billing_country'] ?? 'EC'), 0, 2);
        $bCity = mb_substr((string) ($payerData['billing_city'] ?? ''), 0, 64, 'UTF-8');
        $bStreet = mb_substr((string) ($payerData['billing_street'] ?? ''), 0, 120, 'UTF-8');
        $bPost = substr((string) ($payerData['billing_postcode'] ?? '000000'), 0, 20);

        $sql = 'INSERT INTO `' . _DB_PREFIX_ . 'datafast_customertoken`
            (`customer_id`, `token`, `status`, `brand`, `last4`, `holder_name`,
             `expiry_month`, `expiry_year`, `payer_given_name`, `payer_surname`,
             `payer_doc_type`, `payer_doc_id`, `payer_email`, `payer_phone`,
             `billing_country`, `billing_city`, `billing_street`, `billing_postcode`, `updated_at`)
            VALUES (
                \'' . pSQL((string) $customerId) . '\',
                \'' . pSQL($registrationId) . '\',
                \'1\',
                \'' . pSQL($brand) . '\',
                \'' . pSQL($last4) . '\',
                \'' . pSQL($holder) . '\',
                \'' . pSQL($expMonth) . '\',
                \'' . pSQL($expYear) . '\',
                \'' . pSQL($given) . '\',
                \'' . pSQL($sur) . '\',
                \'' . pSQL($docType) . '\',
                \'' . pSQL($docId) . '\',
                \'' . pSQL($email) . '\',
                \'' . pSQL($phone) . '\',
                \'' . pSQL($bCountry) . '\',
                \'' . pSQL($bCity) . '\',
                \'' . pSQL($bStreet) . '\',
                \'' . pSQL($bPost) . '\',
                \'' . pSQL($now) . '\'
            )';
        $db->execute($sql);
    }

    /**
     * Desactiva (soft-delete status = 2) una tarjeta verificando propiedad del cliente.
     */
    public static function deactivateOwnedCard(int $cardId, int $customerId): bool
    {
        if ($cardId <= 0 || $customerId <= 0 || !class_exists('\Db')) {
            return false;
        }
        self::ensureSchema();

        $sql = 'UPDATE `' . _DB_PREFIX_ . 'datafast_customertoken`
                SET `status` = \'2\', `updated_at` = \'' . pSQL(date('Y-m-d H:i:s')) . '\'
                WHERE `id` = ' . (int) $cardId . '
                AND `customer_id` = \'' . pSQL((string) $customerId) . '\'
                AND `status` = \'1\'';
        \Db::getInstance()->execute($sql);

        return (int) \Db::getInstance()->Affected_Rows() > 0;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public static function getActiveCardsRaw(int $customerId): array
    {
        if ($customerId <= 0 || !class_exists('\Db')) {
            return [];
        }
        self::ensureSchema();

        $sql = 'SELECT * FROM `' . _DB_PREFIX_ . 'datafast_customertoken`
                WHERE `customer_id` = \'' . pSQL((string) $customerId) . '\'
                AND `status` = \'1\'
                AND `token` <> \'\'
                ORDER BY `updated_at` DESC, `id` DESC';
        $rows = \Db::getInstance()->executeS($sql);

        return is_array($rows) ? $rows : [];
    }

    public static function formatBrandLabel(string $brandCode): string
    {
        $map = [
            'VISA' => 'Visa',
            'MASTER' => 'Mastercard',
            'MASTERCARD' => 'Mastercard',
            'AMEX' => 'American Express',
            'DINERS' => 'Diners Club',
            'DISCOVER' => 'Discover',
            'ALIA' => 'Alia',
        ];

        return $map[strtoupper($brandCode)] ?? ($brandCode !== '' ? ucfirst(strtolower($brandCode)) : 'Tarjeta');
    }

    /**
     * @param array<string, mixed>|null $payerData
     */
    private static function updateCardRow(
        int $id,
        string $token,
        string $brand,
        string $last4,
        string $holder,
        string $expMonth,
        string $expYear,
        ?array $payerData,
        string $now
    ): void {
        $sets = [
            '`token` = \'' . pSQL($token) . '\'',
            '`status` = \'1\'',
            '`updated_at` = \'' . pSQL($now) . '\'',
        ];
        if ($brand !== '') {
            $sets[] = '`brand` = \'' . pSQL($brand) . '\'';
        }
        if ($last4 !== '') {
            $sets[] = '`last4` = \'' . pSQL($last4) . '\'';
        }
        if ($holder !== '') {
            $sets[] = '`holder_name` = \'' . pSQL($holder) . '\'';
        }
        if ($expMonth !== '') {
            $sets[] = '`expiry_month` = \'' . pSQL($expMonth) . '\'';
        }
        if ($expYear !== '') {
            $sets[] = '`expiry_year` = \'' . pSQL($expYear) . '\'';
        }

        if (is_array($payerData) && !empty($payerData)) {
            $fieldsMap = [
                'payer_given_name' => mb_substr((string) ($payerData['given_name'] ?? ''), 0, 64, 'UTF-8'),
                'payer_surname' => mb_substr((string) ($payerData['surname'] ?? ''), 0, 64, 'UTF-8'),
                'payer_doc_type' => substr((string) ($payerData['doc_type'] ?? ''), 0, 16),
                'payer_doc_id' => substr((string) ($payerData['doc_raw'] ?? ($payerData['doc_id'] ?? '')), 0, 20),
                'payer_email' => substr((string) ($payerData['email'] ?? ''), 0, 128),
                'payer_phone' => substr((string) ($payerData['phone'] ?? ''), 0, 30),
                'billing_country' => substr((string) ($payerData['billing_country'] ?? ''), 0, 2),
                'billing_city' => mb_substr((string) ($payerData['billing_city'] ?? ''), 0, 64, 'UTF-8'),
                'billing_street' => mb_substr((string) ($payerData['billing_street'] ?? ''), 0, 120, 'UTF-8'),
                'billing_postcode' => substr((string) ($payerData['billing_postcode'] ?? ''), 0, 20),
            ];
            foreach ($fieldsMap as $col => $val) {
                if ($val !== '') {
                    $sets[] = '`' . $col . '` = \'' . pSQL($val) . '\'';
                }
            }
        }

        $sql = 'UPDATE `' . _DB_PREFIX_ . 'datafast_customertoken`
                SET ' . implode(', ', $sets) . '
                WHERE `id` = ' . (int) $id;
        \Db::getInstance()->execute($sql);
    }
}
