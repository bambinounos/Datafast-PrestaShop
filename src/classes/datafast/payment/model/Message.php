<?php

namespace datafast\payment\datafast\payment\model;

class Message
{
    /**
     * Mensajes claros en español formal ("usted") para códigos Datafast / OPPWA / RedShield / 3DS 2.x.
     *
     * @var array<string, string>
     */
    private static array $messageCodes = [
        '000.000.000' => 'Transacción aprobada exitosamente.',
        '000.100.112' => 'Solicitud procesada con éxito.',
        '000.100.110' => 'Solicitud procesada con éxito.',
        '100.100.100' => 'La tarjeta no dispone de cuenta de crédito habilitada.',
        '100.100.303' => 'La tarjeta ingresada se encuentra expirada.',
        '100.100.402' => 'Los datos del titular no coinciden con los registrados en el banco emisor.',
        '100.150.100' => 'Cuenta corriente no asociada a la tarjeta.',
        '100.150.205' => 'Cuenta de ahorros no asociada a la tarjeta.',
        '100.380.306' => 'No se recibió número de autorización del banco emisor.',
        '100.380.401' => 'No se completó la autenticación de seguridad 3D Secure con su banco (código OTP incorrecto o rechazado).',
        '100.380.501' => 'Se agotó el tiempo límite para ingresar el código de verificación 3D Secure de su banco.',
        '100.390.103' => 'El banco emisor no pudo validar la autenticación 3D Secure de la tarjeta.',
        '100.390.107' => 'El banco emisor rechazó o no soporta la autenticación 3D Secure para esta operación.',
        '100.390.111' => 'Error de comunicación con el directorio de autenticación 3D Secure del banco.',
        '100.390.112' => 'Error técnico en el servidor 3D Secure del banco emisor.',
        '100.390.115' => 'Fallo de autenticación 3D Secure en la red de la tarjeta.',
        '100.390.116' => 'El sistema de seguridad 3D Secure del banco emisor denegó el inicio de la autenticación (código 100.390.116).',
        '100.396.103' => 'El tiempo de espera de la verificación bancaria expiró antes de confirmarse.',
        '100.400.147' => 'La transacción fue bloqueada preventivamente por validación antifraude (verifique que documento, correo, celular y país coincidan con el titular de la tarjeta).',
        '100.400.311' => 'Transacción rechazada por formato inválido en uno de los campos.',
        '100.550.310' => 'El monto supera el cupo o límite diario autorizado para su tarjeta.',
        '200.100.101' => 'El servidor de pagos rechazó el formato de uno de los datos del titular. Verifique identificación, correo y teléfono.',
        '200.100.103' => 'La solicitud de pago contiene un parámetro con formato no admitido.',
        '500.100.201' => 'Error de configuración en el código de establecimiento (MID).',
        '600.200.100' => 'El método o marca de pago seleccionado no es válido para este comercio.',
        '600.200.201' => 'Esta marca de tarjeta o tipo de operación no se encuentra habilitada en el comercio.',
        '700.100.200' => 'El plan de financiamiento o interés seleccionado no es válido para esta tarjeta.',
        '700.300.700' => 'La solicitud de reverso fue declinada.',
        '800.100.100' => 'Transacción no autorizada por su banco emisor. Por favor, consulte con su banco o intente con otra tarjeta.',
        '800.100.151' => 'El número de tarjeta ingresado no es válido.',
        '800.100.152' => 'Los datos ingresados de su tarjeta (número, vencimiento o CVV) son incorrectos.',
        '800.100.155' => 'Fondos o cupo disponible insuficientes en la tarjeta.',
        '800.100.156' => 'El monto es inferior al mínimo permitido por el banco.',
        '800.100.157' => 'La fecha de vencimiento ingresada es incorrecta.',
        '800.100.159' => 'Transacción no autorizada por restricción de seguridad del banco emisor.',
        '800.100.165' => 'Transacción no autorizada por bloqueo de la tarjeta en el banco emisor.',
        '800.100.168' => 'Su tarjeta tiene restringidas las compras en línea o internacionales en su banco emisor.',
        '800.100.170' => 'Operación no permitida por el banco emisor para este tipo de tarjeta.',
        '800.100.171' => 'Transacción declinada por seguridad del banco emisor.',
        '800.100.174' => 'Monto inválido para la operación solicitada.',
        '800.100.176' => 'Transacción rechazada temporalmente por el banco. Por favor, intente nuevamente.',
        '800.100.179' => 'Se ha superado la cantidad o frecuencia máxima de compras permitida por su banco.',
        '800.100.190' => 'El tipo de crédito (diferido) no está autorizado para esta tarjeta. Seleccione Crédito Corriente.',
        '800.100.197' => 'La transacción fue cancelada por el usuario.',
        '800.100.402' => 'Los datos del titular de la tarjeta no coinciden con los registrados en el banco.',
        '800.100.501' => 'Código de comercio inactivo en la red adquirente.',
        '800.300.101' => 'Transacción detenida por control preventivo de seguridad (RedShield).',
        '800.300.401' => 'Transacción detenida por validación geográfica o perfil de riesgo.',
        '900.100.201' => 'En este momento el sistema de su banco emisor no se encuentra en línea. Intente en unos minutos.',
        '900.100.300' => 'Tiempo de respuesta agotado con su banco emisor. Por favor, intente nuevamente.',
    ];

    public static function getClientMessageDescription(string $code, string $fallbackBankMessage = ''): string
    {
        if ($code !== '' && isset(self::$messageCodes[$code])) {
            return self::$messageCodes[$code];
        }

        if (strpos($code, '100.390.') === 0 || strpos($code, '100.380.') === 0) {
            return 'No fue posible completar la verificación de seguridad 3D Secure con el banco emisor (' . $code . ').';
        }
        if (strpos($code, '800.300.') === 0 || strpos($code, '100.400.') === 0) {
            return 'La operación fue detenida preventivamente por el filtro de seguridad antifraude (' . $code . '). Verifique que los datos del titular coincidan con su banco.';
        }
        if (strpos($code, '200.100.') === 0 || strpos($code, '200.300.') === 0) {
            return 'Uno de los parámetros del titular no superó la validación de formato de la pasarela (' . $code . ').';
        }

        if (trim($fallbackBankMessage) !== '') {
            return trim($fallbackBankMessage);
        }

        return 'Su banco emisor no autorizó la transacción. Verifique los datos del titular de la tarjeta o comuníquese con su banco.';
    }

    public static function getMessageDescription(string $code): string
    {
        return self::getClientMessageDescription($code);
    }

    /**
     * Devuelve sugerencias prácticas y amables para que el comprador pueda corregir
     * la causa del rechazo y completar su compra sin abandonar el carrito.
     *
     * @return string[]
     */
    public static function getActionableAdvice(string $code): array
    {
        if (in_array($code, ['800.100.190', '700.100.200'], true)) {
            return [
                'Seleccione la opción "Corriente" en Tipo de Crédito (las tarjetas de débito y las tarjetas emitidas en el exterior no admiten pagos diferidos).',
            ];
        }

        if (in_array($code, ['100.380.401', '100.380.501', '100.396.103'], true) || strpos($code, '100.390.') === 0 || strpos($code, '100.380.') === 0) {
            return [
                'Verifique que la identificación, correo electrónico y número celular ingresados en la zona de pago sean exactamente los registrados en su banco emisor para 3D Secure.',
                'En compras de monto elevado, confirme en la aplicación móvil o banca en línea de su banco que su cupo para compras por internet esté habilitado por el valor total.',
                'Si el banco emisor presenta intermitencia en su servidor 3D Secure (p. ej. 100.390.116), puede intentar con una tarjeta de otra entidad bancaria.',
            ];
        }

        if (in_array($code, ['100.400.147', '800.100.402', '100.100.402', '800.300.101', '800.300.401'], true)) {
            return [
                'Si está pagando con la tarjeta de un familiar, cónyuge o empresa, elija la pestaña "Tarjeta de familiar / empresa / exterior" e ingrese la identificación, correo y celular del dueño de esa tarjeta.',
                'Si su tarjeta fue emitida fuera de Ecuador (por ejemplo, en Colombia o EE. UU.), seleccione el país correcto de emisión de la tarjeta y tipo de identificación Pasaporte / Documento extranjero.',
            ];
        }

        if (in_array($code, ['800.100.168', '800.100.170', '800.100.100', '100.550.310'], true)) {
            return [
                'Verifique en la aplicación móvil de su banco que su tarjeta tenga activadas las compras por internet (y compras internacionales si su tarjeta es del exterior) por el monto total del pedido.',
                'También puede volver al pago e intentar con otra tarjeta sin perder sus productos ni modificar su dirección de envío.',
            ];
        }

        return [
            'Confirme que la identificación, el correo electrónico y el celular en la sección del titular coincidan con los registrados en el banco de la tarjeta.',
            'Si paga con la tarjeta de un familiar o una tarjeta del exterior, seleccione la pestaña "Tarjeta de familiar / empresa / exterior".',
            'Verifique el código CVV, la fecha de vencimiento y que las compras en línea estén habilitadas en la app de su banco.',
        ];
    }

    /**
     * Genera una guía de diagnóstico técnico para el administrador en el Backoffice
     * cuando ocurre un rechazo relacionado con permisos del MID, RedShield o 3DS.
     */
    public static function getAdminDiagnostic(string $code, string $rawResponseJson = ''): ?string
    {
        if ($code === '' || in_array($code, ['000.000.000', '000.100.110', '000.100.112', '000.200.100'], true)) {
            return null;
        }

        if (in_array($code, ['100.400.147', '800.300.101', '800.300.401'], true)) {
            return 'Bloqueo preventivo RedShield / Antifraude (' . $code . '): Si los datos del tarjetahabiente eran reales y la tarjeta fue emitida en el exterior (p. ej. Colombia), solicite a su ejecutivo de Datafast verificar que su MID / perfil RISK tenga permitidos pagos transfronterizos de ese país bajo 3D Secure 2.0.';
        }

        if (in_array($code, ['600.200.100', '600.200.201', '500.100.201'], true)) {
            return 'Restricción de canal o marca en el MID (' . $code . '): La marca de la tarjeta o la aceptación de BINs internacionales no está habilitada en el Entity ID / MID actual en Datafast. Solicite a soporte técnico de Datafast activar dicha marca o pagos internacionales en su MID.';
        }

        if (in_array($code, ['100.380.401', '100.380.501', '100.396.103'], true) || strpos($code, '100.390.') === 0) {
            return 'Rechazo en directorio / autenticación 3D Secure (' . $code . '): Si es 100.390.116 ("Access denied to authentication system"), el servidor 3DS del banco emisor (p. ej. Banco del Pacífico) o el canal 3DS 2.0 del MID denegó el inicio del desafío OTP. Si se repite con un banco o en montos altos, solicite a Datafast (`servbdpago@datafast.com.ec`) revisar el enrolamiento 3DS 2.0 y límites de ticket de su MID.';
        }

        if ($code === '800.100.190') {
            return 'Tipo de crédito diferido rechazado por el emisor (800.100.190): Común en tarjetas de débito, tarjetas internacionales o BINs de bancos no adscritos al plan de diferido seleccionado.';
        }

        if (strpos($code, '200.100.') === 0 || $code === '100.400.311') {
            $detail = '';
            if ($rawResponseJson !== '') {
                $decoded = json_decode($rawResponseJson, true);
                if (is_array($decoded) && !empty($decoded['result']['parameterErrors'])) {
                    $detail = ' Parámetros observados: ' . json_encode($decoded['result']['parameterErrors'], JSON_UNESCAPED_UNICODE);
                }
            }

            return 'Error de validación de formato en Dataweb (' . $code . ').' . $detail;
        }

        return null;
    }
}
