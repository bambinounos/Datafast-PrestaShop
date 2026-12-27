<?php


namespace datafast\payment\model;

/**
 * Acceso a datos para los Links de Pago de Datafast.
 *
 * Sigue el patrón de SQL crudo + pSQL() usado en el resto del módulo
 * (controllers/front/result.php, datafast.php). Las clases del core de
 * PrestaShop se referencian con barra invertida inicial por estar dentro
 * de un namespace.
 */
class DatafastPaymentLink
{
    const STATUS_PENDING = 'pending';
    const STATUS_PAID = 'paid';
    const STATUS_EXPIRED = 'expired';
    const STATUS_CANCELLED = 'cancelled';

    const TYPE_AMOUNT = 'amount';
    const TYPE_CATALOG = 'catalog';

    const DEFAULT_EXPIRY_DAYS = 7;

    private static bool $schemaChecked = false;

    /**
     * Garantiza de forma idempotente las columnas internacionales del pagador
     * (`payer_country`, `payer_doc_type`, `payer_city`) en instalaciones existentes.
     */
    public static function ensureSchemaColumns(): void
    {
        if (self::$schemaChecked || !class_exists('\Db')) {
            return;
        }
        self::$schemaChecked = true;

        try {
            $db = \Db::getInstance();
            $table = _DB_PREFIX_ . 'datafast_paymentlinks';
            $colsRes = $db->executeS('SHOW COLUMNS FROM `' . pSQL($table) . '`');
            if (!is_array($colsRes) || empty($colsRes)) {
                return;
            }
            $existing = [];
            foreach ($colsRes as $col) {
                if (!empty($col['Field'])) {
                    $existing[strtolower((string) $col['Field'])] = true;
                }
            }
            $additions = [
                'payer_country' => 'VARCHAR(2) DEFAULT \'EC\'',
                'payer_doc_type' => 'VARCHAR(16) DEFAULT \'IDCARD\'',
                'payer_city' => 'VARCHAR(64) DEFAULT NULL',
            ];
            foreach ($additions as $colName => $def) {
                if (!isset($existing[$colName])) {
                    $db->execute('ALTER TABLE `' . pSQL($table) . '` ADD COLUMN `' . pSQL($colName) . '` ' . $def);
                }
            }
        } catch (\Throwable $e) {
            // Ignorar silenciosamente si la tabla aún no fue creada
        }
    }

    /**
     * Crea un link de pago y retorna el token generado (64 hex / 256 bits).
     *
     * @param array $data amount, amount_iva0, amount_ivaimp, amount_iva,
     *                    reference, description, currency, link_type,
     *                    product_refs (string JSON), expires_at (opcional)
     */
    public static function createLink(array $data): string
    {
        self::ensureSchemaColumns();
        $token = bin2hex(random_bytes(32));
        $now = date('Y-m-d H:i:s');

        $expiryDays = (int) \Configuration::get('DATAFAST_PAYLINK_EXPIRY_DAYS');
        if ($expiryDays <= 0) {
            $expiryDays = self::DEFAULT_EXPIRY_DAYS;
        }
        $expiresAt = (!empty($data['expires_at']))
            ? $data['expires_at']
            : date('Y-m-d H:i:s', strtotime('+' . $expiryDays . ' days'));

        $payerCountry = strtoupper(substr(trim((string) ($data['payer_country'] ?? 'EC')), 0, 2)) ?: 'EC';
        $payerDocType = strtoupper(substr(trim((string) ($data['payer_doc_type'] ?? ($payerCountry === 'EC' ? 'IDCARD' : 'PASSPORT'))), 0, 16));

        $sql = 'INSERT INTO `' . _DB_PREFIX_ . 'datafast_paymentlinks`
            (`token`, `reference`, `description`, `amount`, `amount_iva0`,
             `amount_ivaimp`, `amount_iva`, `currency`, `link_type`,
             `product_refs`, `payer_name`, `payer_email`, `payer_dni`, `payer_phone`,
             `payer_country`, `payer_doc_type`, `payer_city`,
             `status`, `expires_at`, `created_at`, `updated_at`)
            VALUES (
                \'' . pSQL($token) . '\',
                \'' . pSQL($data['reference'] ?? '') . '\',
                \'' . pSQL($data['description'] ?? '') . '\',
                ' . (float) ($data['amount'] ?? 0) . ',
                ' . (float) ($data['amount_iva0'] ?? 0) . ',
                ' . (float) ($data['amount_ivaimp'] ?? 0) . ',
                ' . (float) ($data['amount_iva'] ?? 0) . ',
                \'' . pSQL($data['currency'] ?? 'USD') . '\',
                \'' . pSQL($data['link_type'] ?? self::TYPE_AMOUNT) . '\',
                \'' . pSQL($data['product_refs'] ?? '') . '\',
                ' . (!empty($data['payer_name']) ? '\'' . pSQL($data['payer_name']) . '\'' : 'NULL') . ',
                ' . (!empty($data['payer_email']) ? '\'' . pSQL($data['payer_email']) . '\'' : 'NULL') . ',
                ' . (!empty($data['payer_dni']) ? '\'' . pSQL($data['payer_dni']) . '\'' : 'NULL') . ',
                ' . (!empty($data['payer_phone']) ? '\'' . pSQL($data['payer_phone']) . '\'' : 'NULL') . ',
                \'' . pSQL($payerCountry) . '\',
                \'' . pSQL($payerDocType) . '\',
                ' . (!empty($data['payer_city']) ? '\'' . pSQL($data['payer_city']) . '\'' : 'NULL') . ',
                \'' . self::STATUS_PENDING . '\',
                \'' . pSQL($expiresAt) . '\',
                \'' . pSQL($now) . '\',
                \'' . pSQL($now) . '\'
            )';
        \Db::getInstance()->execute($sql);

        return $token;
    }

    /**
     * @return array|null fila completa o null si no existe.
     */
    public static function getByToken(string $token): ?array
    {
        if ($token === '') {
            return null;
        }
        $sql = 'SELECT * FROM `' . _DB_PREFIX_ . 'datafast_paymentlinks`
                WHERE `token` = \'' . pSQL($token) . '\'';
        $row = \Db::getInstance()->getRow($sql);

        return $row ? $row : null;
    }

    /**
     * Indica si un link puede usarse para pagar (pendiente y no expirado).
     */
    public static function isUsable(array $link): bool
    {
        if (($link['status'] ?? '') !== self::STATUS_PENDING) {
            return false;
        }

        return !self::isExpired($link);
    }

    public static function isExpired(array $link): bool
    {
        $expiresAt = $link['expires_at'] ?? null;

        return $expiresAt && strtotime($expiresAt) < time();
    }

    /**
     * Guarda los datos del pagador ingresados en la página pública.
     */
    public static function savePayer(string $token, array $payer): void
    {
        self::ensureSchemaColumns();
        $country = strtoupper(substr(trim((string) ($payer['country'] ?? 'EC')), 0, 2)) ?: 'EC';
        $docType = strtoupper(substr(trim((string) ($payer['doc_type'] ?? ($country === 'EC' ? 'IDCARD' : 'PASSPORT'))), 0, 16));
        $city = trim((string) ($payer['city'] ?? ''));

        $sql = 'UPDATE `' . _DB_PREFIX_ . 'datafast_paymentlinks` SET
                `payer_name` = \'' . pSQL($payer['name'] ?? '') . '\',
                `payer_email` = \'' . pSQL($payer['email'] ?? '') . '\',
                `payer_dni` = \'' . pSQL($payer['dni'] ?? '') . '\',
                `payer_phone` = \'' . pSQL($payer['phone'] ?? '') . '\',
                `payer_country` = \'' . pSQL($country) . '\',
                `payer_doc_type` = \'' . pSQL($docType) . '\',
                `payer_city` = ' . ($city !== '' ? '\'' . pSQL($city) . '\'' : 'NULL') . ',
                `updated_at` = \'' . date('Y-m-d H:i:s') . '\'
                WHERE `token` = \'' . pSQL($token) . '\'';
        \Db::getInstance()->execute($sql);
    }

    public static function saveCheckoutId(string $token, string $checkoutId): void
    {
        $sql = 'UPDATE `' . _DB_PREFIX_ . 'datafast_paymentlinks` SET
                `checkout_id` = \'' . pSQL($checkoutId) . '\',
                `updated_at` = \'' . date('Y-m-d H:i:s') . '\'
                WHERE `token` = \'' . pSQL($token) . '\'';
        \Db::getInstance()->execute($sql);
    }

    /**
     * Marca el link como pagado de forma idempotente (solo si está pendiente).
     *
     * @return bool true si esta llamada fue la que efectivamente lo marcó.
     */
    public static function markPaid(string $token, ?int $idOrder, ?int $idCart, ?string $idTransaction): bool
    {
        $sql = 'UPDATE `' . _DB_PREFIX_ . 'datafast_paymentlinks` SET
                `status` = \'' . self::STATUS_PAID . '\',
                `id_order` = ' . ($idOrder ? (int) $idOrder : 'NULL') . ',
                `id_cart` = ' . ($idCart ? (int) $idCart : 'NULL') . ',
                `id_transaction` = \'' . pSQL((string) $idTransaction) . '\',
                `paid_at` = \'' . date('Y-m-d H:i:s') . '\',
                `updated_at` = \'' . date('Y-m-d H:i:s') . '\'
                WHERE `token` = \'' . pSQL($token) . '\'
                AND `status` = \'' . self::STATUS_PENDING . '\'';
        \Db::getInstance()->execute($sql);

        return (int) \Db::getInstance()->Affected_Rows() > 0;
    }

    public static function markStatus(string $token, string $status): void
    {
        $sql = 'UPDATE `' . _DB_PREFIX_ . 'datafast_paymentlinks` SET
                `status` = \'' . pSQL($status) . '\',
                `updated_at` = \'' . date('Y-m-d H:i:s') . '\'
                WHERE `token` = \'' . pSQL($token) . '\'';
        \Db::getInstance()->execute($sql);
    }

    /**
     * @return array filas de links ordenadas de la más reciente a la más antigua.
     */
    public static function listLinks(int $limit = 200): array
    {
        $sql = 'SELECT * FROM `' . _DB_PREFIX_ . 'datafast_paymentlinks`
                ORDER BY `id_paymentlink` DESC';
        if ($limit > 0) {
            $sql .= ' LIMIT ' . (int) $limit;
        }
        $rows = \Db::getInstance()->executeS($sql);

        return is_array($rows) ? $rows : [];
    }
}
