<?php

namespace datafast\payment;

/**
 * Normaliza y valida los datos del titular de la tarjeta (customer.* + billing.*)
 * y de la dirección de entrega (shipping.*) conforme a las reglas estrictas de
 * Datafast Dataweb Fase 2 (OPPWA + motor antifraude RedShield + 3D Secure 2.x).
 *
 * Esto permite desacoplar completamente los datos bancarios de la tarjeta respecto
 * de los datos de envío y cuenta del comprador en PrestaShop.
 */
class PayerNormalizer
{
    public const DOC_TYPE_IDCARD = 'IDCARD';
    public const DOC_TYPE_PASSPORT = 'PASSPORT';

    /**
     * Países frecuentes al inicio del selector para minimizar fricción en Ecuador,
     * países vecinos (Colombia, Perú, etc.) y mercados habituales.
     *
     * @var array<string, string>
     */
    private const PRIORITY_COUNTRIES = [
        'EC' => 'Ecuador',
        'CO' => 'Colombia',
        'PE' => 'Perú',
        'US' => 'Estados Unidos',
        'PA' => 'Panamá',
        'CL' => 'Chile',
        'MX' => 'México',
        'ES' => 'España',
        'AR' => 'Argentina',
        'BR' => 'Brasil',
        'CA' => 'Canadá',
        'BO' => 'Bolivia',
        'VE' => 'Venezuela',
        'CR' => 'Costa Rica',
        'UY' => 'Uruguay',
        'PY' => 'Paraguay',
        'DO' => 'República Dominicana',
        'GT' => 'Guatemala',
        'SV' => 'El Salvador',
        'HN' => 'Honduras',
        'NI' => 'Nicaragua',
        'DE' => 'Alemania',
        'FR' => 'Francia',
        'IT' => 'Italia',
        'GB' => 'Reino Unido',
        'PT' => 'Portugal',
        'NL' => 'Países Bajos',
        'CH' => 'Suiza',
        'CN' => 'China',
    ];

    /**
     * Devuelve el listado de países emisores de tarjeta (ISO-2 => Nombre),
     * garantizando que todos los países estén disponibles aunque la tienda
     * solo tenga envíos físicos activos dentro de Ecuador.
     *
     * @return array<int, array{iso: string, name: string}>
     */
    public static function getCardIssuingCountries(?int $idLang = null): array
    {
        $result = [];
        $seen = [];

        foreach (self::PRIORITY_COUNTRIES as $iso => $name) {
            $result[] = ['iso' => $iso, 'name' => $name];
            $seen[$iso] = true;
        }

        if (class_exists('\Country') && $idLang !== null && $idLang > 0) {
            try {
                // $onlyActive = false para incluir países de emisión de tarjeta aunque no tengan envío activo
                $psCountries = \Country::getCountries($idLang, false);
                if (is_array($psCountries)) {
                    $extra = [];
                    foreach ($psCountries as $row) {
                        $iso = strtoupper(trim((string) ($row['iso_code'] ?? '')));
                        $name = trim((string) ($row['name'] ?? ($row['country'] ?? '')));
                        if (strlen($iso) === 2 && $name !== '' && !isset($seen[$iso])) {
                            $extra[] = ['iso' => $iso, 'name' => $name];
                            $seen[$iso] = true;
                        }
                    }
                    usort($extra, static function (array $a, array $b): int {
                        return strcasecmp($a['name'], $b['name']);
                    });
                    $result = array_merge($result, $extra);
                }
            } catch (\Throwable $e) {
                // Si PrestaShop no está cargado (p. ej. tests unitarios), basta con el catálogo base
            }
        }

        return $result;
    }

    /**
     * Valida y normaliza el documento de identidad del titular de la tarjeta.
     *
     * Reglas de Datafast Dataweb Fase 2:
     * - customer.identificationDocId: AlfNum {1,10} obligatorio.
     * - No admite Consumidor Final (9999999999 / 9999999999999) ni cadenas de ceros.
     * - Para RUC ecuatoriano (13 dígitos), se recorta a los primeros 10 caracteres.
     * - Para documentos extranjeros (p. ej. cédula colombiana de 6-10 dígitos) o pasaportes
     *   alfanuméricos, usa PASSPORT y recorta de forma segura a máximo 10 caracteres.
     *
     * @return array{valid: bool, doc_type: string, doc_id: string, raw_clean: string, error: string}
     */
    public static function normalizeDocument(
        ?string $rawDoc,
        string $countryIso = 'EC',
        string $requestedType = 'AUTO'
    ): array {
        $countryIso = self::normalizeCountryIso($countryIso);
        $raw = trim((string) $rawDoc);

        if ($raw === '') {
            return [
                'valid' => false,
                'doc_type' => $countryIso === 'EC' ? self::DOC_TYPE_IDCARD : self::DOC_TYPE_PASSPORT,
                'doc_id' => '',
                'raw_clean' => '',
                'error' => 'Por favor, ingrese el número de identificación del titular registrado en el banco emisor de la tarjeta.',
            ];
        }

        $digitsOnly = preg_replace('/\D/', '', $raw) ?? '';
        $alnumOnly = preg_replace('/[^A-Z0-9]/', '', strtoupper($raw)) ?? '';

        // Bloquear Consumidor Final o valores ficticios repetidos que RedShield rechaza siempre
        if ($alnumOnly !== '' && (
            preg_match('/^9{8,15}$/', $digitsOnly)
            || preg_match('/^0{5,15}$/', $digitsOnly)
            || in_array($alnumOnly, ['CONSUMIDORFINAL', 'SN', 'NA', 'NINGUNO'], true)
        )) {
            return [
                'valid' => false,
                'doc_type' => $countryIso === 'EC' ? self::DOC_TYPE_IDCARD : self::DOC_TYPE_PASSPORT,
                'doc_id' => '',
                'raw_clean' => '',
                'error' => 'El banco y Datafast no permiten procesar pagos con tarjeta usando Consumidor Final (9999999999). Ingrese la identificación real del titular de la tarjeta.',
            ];
        }

        $reqUpper = strtoupper(trim($requestedType));
        $hasLetters = (bool) preg_match('/[A-Z]/i', $raw);

        // Determinar si se procesa como cédula/RUC ecuatoriano (IDCARD) o pasaporte/documento exterior (PASSPORT)
        $usePassport = ($countryIso !== 'EC')
            || ($reqUpper === self::DOC_TYPE_PASSPORT)
            || ($hasLetters && $reqUpper !== self::DOC_TYPE_IDCARD);

        if (!$usePassport) {
            if ($hasLetters) {
                return [
                    'valid' => false,
                    'doc_type' => self::DOC_TYPE_IDCARD,
                    'doc_id' => '',
                    'raw_clean' => $alnumOnly,
                    'error' => 'La cédula o RUC ecuatoriano solo debe contener números. Si utiliza pasaporte o documento extranjero, seleccione la opción Pasaporte / Exterior.',
                ];
            }

            $len = strlen($digitsOnly);
            if ($len === 9) {
                // Cédula a la que se le omitió el cero inicial (ej. provincias 01..09)
                $normalizedFull = str_pad($digitsOnly, 10, '0', STR_PAD_LEFT);
                $docId = $normalizedFull;
            } elseif ($len === 10) {
                $normalizedFull = $digitsOnly;
                $docId = $digitsOnly;
            } elseif ($len === 12) {
                // RUC sin el cero inicial
                $normalizedFull = str_pad($digitsOnly, 13, '0', STR_PAD_LEFT);
                $docId = substr($normalizedFull, 0, 10);
            } elseif ($len === 13) {
                // RUC ecuatoriano: Datafast exige recortar a máximo 10 caracteres (AlfNum 10{1,10})
                $normalizedFull = $digitsOnly;
                $docId = substr($digitsOnly, 0, 10);
            } else {
                return [
                    'valid' => false,
                    'doc_type' => self::DOC_TYPE_IDCARD,
                    'doc_id' => '',
                    'raw_clean' => $digitsOnly,
                    'error' => 'Ingrese un número de cédula (10 dígitos) o RUC (13 dígitos) válido del titular de la tarjeta.',
                ];
            }

            return [
                'valid' => true,
                'doc_type' => self::DOC_TYPE_IDCARD,
                'doc_id' => $docId,
                'raw_clean' => $normalizedFull,
                'error' => '',
            ];
        }

        // Modo PASSPORT / Documento extranjero (Colombia, Perú, EE. UU., pasaportes globales)
        $alnumLen = strlen($alnumOnly);
        if ($alnumLen < 5) {
            return [
                'valid' => false,
                'doc_type' => self::DOC_TYPE_PASSPORT,
                'doc_id' => '',
                'raw_clean' => $alnumOnly,
                'error' => 'Por favor, ingrese un documento de identidad o pasaporte válido del titular de la tarjeta (mínimo 5 caracteres).',
            ];
        }

        // Datafast Dataweb limita customer.identificationDocId a 10 caracteres alfanuméricos
        $docId = substr($alnumOnly, 0, 10);

        return [
            'valid' => true,
            'doc_type' => self::DOC_TYPE_PASSPORT,
            'doc_id' => $docId,
            'raw_clean' => substr($alnumOnly, 0, 20),
            'error' => '',
        ];
    }

    /**
     * Valida y normaliza nombres y apellidos del titular cumpliendo AlfNum {3,48} de Datafast.
     *
     * @return array{valid: bool, given_name: string, surname: string, card_holder: string, error: string}
     */
    public static function normalizePersonNames(
        ?string $givenName,
        ?string $surname = null,
        ?string $fullNameFallback = null
    ): array {
        $given = self::cleanText((string) $givenName);
        $sur = self::cleanText((string) $surname);

        if ($given === '' && $sur === '' && $fullNameFallback !== null) {
            $full = self::cleanText($fullNameFallback);
            $parts = preg_split('/\s+/', $full, 2) ?: [];
            $given = trim((string) ($parts[0] ?? ''));
            $sur = trim((string) ($parts[1] ?? ''));
            if ($sur === '' && $given !== '') {
                $sur = $given;
            }
        }

        if (mb_strlen($given, 'UTF-8') < 2) {
            return [
                'valid' => false,
                'given_name' => $given,
                'surname' => $sur,
                'card_holder' => '',
                'error' => 'Por favor, ingrese el nombre del titular de la tarjeta (mínimo 2 caracteres).',
            ];
        }

        if (mb_strlen($sur, 'UTF-8') < 2) {
            return [
                'valid' => false,
                'given_name' => $given,
                'surname' => $sur,
                'card_holder' => '',
                'error' => 'Por favor, ingrese el apellido del titular de la tarjeta (mínimo 2 caracteres).',
            ];
        }

        // Datafast especifica mínimo 3 caracteres en customer.givenName y customer.surname
        $apiGiven = $given;
        if (mb_strlen($apiGiven, 'UTF-8') === 2) {
            $apiGiven .= ' ' . mb_substr($sur, 0, 1, 'UTF-8');
        }
        $apiSur = $sur;
        if (mb_strlen($apiSur, 'UTF-8') === 2) {
            $apiSur = mb_substr($given, 0, 1, 'UTF-8') . ' ' . $apiSur;
        }

        $apiGiven = mb_substr($apiGiven, 0, 48, 'UTF-8');
        $apiSur = mb_substr($apiSur, 0, 48, 'UTF-8');

        $cardHolder = self::toAsciiCardHolder($given . ' ' . $sur);

        return [
            'valid' => true,
            'given_name' => $apiGiven,
            'surname' => $apiSur,
            'card_holder' => $cardHolder,
            'error' => '',
        ];
    }

    /**
     * Valida y normaliza el correo electrónico del titular registrado en el banco (6..128 chars).
     *
     * @return array{valid: bool, email: string, error: string}
     */
    public static function normalizeEmail(?string $rawEmail): array
    {
        $email = trim((string) $rawEmail);
        $isValidFormat = class_exists('\Validate')
            ? \Validate::isEmail($email)
            : (bool) filter_var($email, FILTER_VALIDATE_EMAIL);

        if ($email === '' || !$isValidFormat || strlen($email) < 6 || strlen($email) > 128) {
            return [
                'valid' => false,
                'email' => $email,
                'error' => 'Por favor, ingrese un correo electrónico válido (el registrado en el banco emisor de la tarjeta).',
            ];
        }

        return [
            'valid' => true,
            'email' => $email,
            'error' => '',
        ];
    }

    /**
     * Valida y normaliza el teléfono celular del titular (7..20 dígitos útiles, máx. 25 chars en API).
     * Soporta formatos nacionales (0991234567) e internacionales (+57 300 123 4567).
     *
     * @return array{valid: bool, phone: string, error: string}
     */
    public static function normalizePhone(?string $rawPhone): array
    {
        $digits = preg_replace('/\D/', '', (string) $rawPhone) ?? '';

        if (strlen($digits) < 7 || strlen($digits) > 20 || preg_match('/^0{7,}$/', $digits)) {
            return [
                'valid' => false,
                'phone' => $digits,
                'error' => 'Por favor, ingrese el número de teléfono celular válido registrado en el banco del titular (mínimo 7 dígitos).',
            ];
        }

        return [
            'valid' => true,
            'phone' => substr($digits, 0, 25),
            'error' => '',
        ];
    }

    /**
     * Normaliza código de país ISO 3166-1 alpha-2 en mayúsculas.
     */
    public static function normalizeCountryIso(?string $iso, string $fallback = 'EC'): string
    {
        $clean = strtoupper(preg_replace('/[^A-Za-z]/', '', (string) $iso) ?? '');
        if (strlen($clean) === 2) {
            return $clean;
        }

        return $fallback;
    }

    /**
     * Normaliza una línea de dirección (street1) dentro del límite AlfNum {1,100} de Datafast.
     */
    public static function normalizeStreet(?string $street, string $fallback = 'Direccion principal'): string
    {
        $clean = self::cleanText((string) $street);
        if ($clean === '') {
            $clean = $fallback;
        }

        return mb_substr($clean, 0, 100, 'UTF-8');
    }

    /**
     * Normaliza ciudad dentro del límite AlfNum {1,50} de Datafast.
     */
    public static function normalizeCity(?string $city, string $countryIso = 'EC'): string
    {
        $clean = self::cleanText((string) $city);
        if ($clean === '') {
            $clean = ($countryIso === 'EC') ? 'Quito' : 'Ciudad';
        }

        return mb_substr($clean, 0, 50, 'UTF-8');
    }

    /**
     * Normaliza código postal evitando vacíos que generan rechazos estructurales.
     */
    public static function normalizePostcode(?string $postcode, string $fallback = '000000'): string
    {
        $clean = trim(preg_replace('/[^A-Za-z0-9\- ]/', '', (string) $postcode) ?? '');
        if ($clean === '' || $clean === '0') {
            return $fallback;
        }

        return substr($clean, 0, 16);
    }

    /**
     * Valida y normaliza un formulario completo de datos bancarios del titular de tarjeta.
     *
     * @param array<string, mixed> $input
     * @return array{
     *   valid: bool,
     *   errors: array<string, string>,
     *   first_error: string,
     *   data: array{
     *     given_name: string,
     *     surname: string,
     *     card_holder: string,
     *     doc_type: string,
     *     doc_id: string,
     *     doc_raw: string,
     *     email: string,
     *     phone: string,
     *     billing_country: string,
     *     billing_city: string,
     *     billing_street: string,
     *     billing_postcode: string
     *   }
     * }
     */
    public static function validatePayerPayload(array $input): array
    {
        $errors = [];

        $countryIso = self::normalizeCountryIso((string) ($input['billing_country'] ?? 'EC'));
        $requestedDocType = (string) ($input['doc_type'] ?? 'AUTO');

        $names = self::normalizePersonNames(
            isset($input['given_name']) ? (string) $input['given_name'] : null,
            isset($input['surname']) ? (string) $input['surname'] : null,
            isset($input['full_name']) ? (string) $input['full_name'] : null
        );
        if (!$names['valid']) {
            $fieldKey = mb_strlen(trim((string) ($input['given_name'] ?? '')), 'UTF-8') < 2 ? 'given_name' : 'surname';
            if (isset($input['full_name']) && !isset($input['given_name'])) {
                $fieldKey = 'full_name';
            }
            $errors[$fieldKey] = $names['error'];
        }

        $doc = self::normalizeDocument((string) ($input['doc_id'] ?? ''), $countryIso, $requestedDocType);
        if (!$doc['valid']) {
            $errors['doc_id'] = $doc['error'];
        }

        $email = self::normalizeEmail((string) ($input['email'] ?? ''));
        if (!$email['valid']) {
            $errors['email'] = $email['error'];
        }

        $phone = self::normalizePhone((string) ($input['phone'] ?? ''));
        if (!$phone['valid']) {
            $errors['phone'] = $phone['error'];
        }

        $rawCity = trim((string) ($input['billing_city'] ?? ''));
        $rawStreet = trim((string) ($input['billing_street'] ?? ''));

        // Cuando la tarjeta es emitida en el exterior, exigimos ciudad para evitar enviar una ciudad ecuatoriana
        if ($countryIso !== 'EC' && mb_strlen($rawCity, 'UTF-8') < 2) {
            $errors['billing_city'] = 'Por favor, ingrese la ciudad correspondiente a su tarjeta emitida en el exterior.';
        }

        $city = self::normalizeCity($rawCity, $countryIso);
        $streetFallback = $rawCity !== '' ? ('Domicilio bancario ' . $city) : 'Domicilio bancario principal';
        $street = self::normalizeStreet($rawStreet, $streetFallback);
        $postcode = self::normalizePostcode((string) ($input['billing_postcode'] ?? '000000'));

        $firstError = '';
        foreach ($errors as $msg) {
            $firstError = $msg;
            break;
        }

        return [
            'valid' => count($errors) === 0,
            'errors' => $errors,
            'first_error' => $firstError,
            'data' => [
                'given_name' => $names['given_name'],
                'surname' => $names['surname'],
                'card_holder' => $names['card_holder'],
                'doc_type' => $doc['doc_type'],
                'doc_id' => $doc['doc_id'],
                'doc_raw' => $doc['raw_clean'],
                'email' => $email['email'],
                'phone' => $phone['phone'],
                'billing_country' => $countryIso,
                'billing_city' => $city,
                'billing_street' => $street,
                'billing_postcode' => $postcode,
            ],
        ];
    }

    /**
     * Obtiene la IP pública real del comprador incluso detrás de Cloudflare o proxy inverso,
     * para evitar falsos positivos de geolocalización en RedShield.
     */
    public static function resolveClientIp(): string
    {
        $candidates = [];

        if (!empty($_SERVER['HTTP_CF_CONNECTING_IP'])) {
            $candidates[] = trim((string) $_SERVER['HTTP_CF_CONNECTING_IP']);
        }
        if (!empty($_SERVER['HTTP_X_REAL_IP'])) {
            $candidates[] = trim((string) $_SERVER['HTTP_X_REAL_IP']);
        }
        if (!empty($_SERVER['HTTP_X_FORWARDED_FOR'])) {
            $forwarded = explode(',', (string) $_SERVER['HTTP_X_FORWARDED_FOR']);
            foreach ($forwarded as $ipPart) {
                $candidates[] = trim($ipPart);
            }
        }
        if (class_exists('\Tools') && method_exists('\Tools', 'getRemoteAddr')) {
            $candidates[] = trim((string) \Tools::getRemoteAddr());
        }
        if (!empty($_SERVER['REMOTE_ADDR'])) {
            $candidates[] = trim((string) $_SERVER['REMOTE_ADDR']);
        }

        // Priorizar IP pública enrutable
        foreach ($candidates as $ip) {
            if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false) {
                return $ip;
            }
        }

        // En ambiente local / LAN aceptar cualquier IP válida
        foreach ($candidates as $ip) {
            if (filter_var($ip, FILTER_VALIDATE_IP) !== false) {
                return $ip;
            }
        }

        return '127.0.0.1';
    }

    /**
     * Convierte un nombre en formato limpio mayúsculas ASCII apto para el campo impreso en la tarjeta.
     */
    public static function toAsciiCardHolder(string $fullName): string
    {
        $map = [
            'á' => 'A', 'é' => 'E', 'í' => 'I', 'ó' => 'O', 'ú' => 'U', 'ü' => 'U', 'ñ' => 'N',
            'Á' => 'A', 'É' => 'E', 'Í' => 'I', 'Ó' => 'O', 'Ú' => 'U', 'Ü' => 'U', 'Ñ' => 'N',
            'à' => 'A', 'è' => 'E', 'ì' => 'I', 'ò' => 'O', 'ù' => 'U',
            'À' => 'A', 'È' => 'E', 'Ì' => 'I', 'Ò' => 'O', 'Ù' => 'U',
            'ã' => 'A', 'õ' => 'O', 'ç' => 'C', 'Ã' => 'A', 'Õ' => 'O', 'Ç' => 'C',
        ];
        $trans = strtr($fullName, $map);
        $upper = strtoupper($trans);
        $clean = preg_replace('/[^A-Z ]/', ' ', $upper) ?? '';
        $clean = trim(preg_replace('/\s+/', ' ', $clean) ?? '');

        return substr($clean, 0, 48);
    }

    /**
     * Limpia caracteres de control, etiquetas HTML y símbolos que provocan errores 200.100.x en OPPWA.
     */
    private static function cleanText(string $value): string
    {
        $noTags = strip_tags($value);
        $noSymbols = preg_replace('/[<>{}\[\]|\\\\^~@#$%*=+;:"\/?`]/u', ' ', $noTags) ?? '';
        $collapsed = preg_replace('/\s+/u', ' ', $noSymbols) ?? '';

        return trim($collapsed);
    }
}
