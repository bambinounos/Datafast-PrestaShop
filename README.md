# Datafast - Módulo de Pagos para PrestaShop

Módulo de pagos de **Datafast** para PrestaShop. Permite procesar pagos con tarjeta de crédito/débito a través de la pasarela Datafast en tiendas PrestaShop.

## Compatibilidad

| Componente    | Versión soportada       |
|---------------|-------------------------|
| PHP           | >= 8.1                  |
| PrestaShop    | 1.7.x - 9.x            |
| Moneda        | USD                     |

## Funcionalidades

- Pago con tarjeta de crédito y débito (Visa, Mastercard, American Express, Diners Club, Discover, Alia)
- **Separación total entre Envío y Titular de la Tarjeta (estilo Amazon)**: permite pagar con tarjetas propias, de un familiar/cónyuge, corporativas o emitidas en el exterior sin modificar la cuenta ni la dirección de entrega del pedido en PrestaShop
- **Billetera segura multi-tarjeta (PCI-DSS)**: guarda múltiples tarjetas tokenizadas por cliente conservando el perfil de verificación bancaria de cada titular
- **Soporte para tarjetas internacionales** (Colombia, Perú, EE. UU., Europa, etc.) en Checkout y Links de Pago, con selección automática de pasaporte/documento exterior y crédito corriente
- Tipos de crédito configurables (corriente, diferido con/sin interés, diferido plus)
- Reembolsos desde el backoffice y diagnóstico técnico de rechazos de MID / RedShield / 3D Secure 2.x
- Ambientes de prueba y producción
- Recuperación de transacciones y panel de auditoría en el backoffice
- **Links de pago** — cobra sin datáfono: genera un enlace, envíalo por WhatsApp/Telegram y el cliente paga **sin registrarse** en la tienda

## Instalación

1. Copiar la carpeta `datafast` en el directorio `modules/` de PrestaShop
2. Acceder al backoffice > Módulos > Buscar "Datafast"
3. Instalar y configurar con las credenciales proporcionadas por Datafast

### Configuración requerida

- **Entity ID**: Proporcionado por Datafast
- **Authorization Bearer**: Token de autenticación
- **MID**: Merchant ID
- **TID**: Terminal ID
- **RISK**: Parámetro de riesgo
- **PROVEEDOR**: Identificador de proveedor (SHOPPER_PSERV)
- **ECI**: Valor de seguridad ECI (SHOPPER_ECI)
- **PREFIJO TRX**: Prefijo para identificar transacciones

## Links de Pago (cobra sin datáfono)

Permite cobrar a clientes **sin un datáfono físico** y **sin que el cliente se registre** en la tienda. Ideal para ventas en local físico o a distancia, compartiendo un enlace por WhatsApp, Telegram o correo.

**Flujo:**
1. En *Módulos → Datafast → Configurar → "Links de Pago"*, genera un link indicando un **monto libre** (con o sin IVA) o seleccionando **productos del catálogo**.
2. Copia la URL o usa el botón **"Enviar por WhatsApp"** y compártela con tu cliente.
3. El cliente abre el link (sin iniciar sesión), ingresa sus datos básicos (nombre, correo, cédula, teléfono) y paga con su tarjeta mediante el widget seguro de Datafast.
4. Al aprobarse el pago se crea automáticamente un **pedido** con un cliente invitado, se descuenta stock (en links de catálogo) y la transacción queda registrada.

**Características:**
- Reutiliza las **mismas credenciales Dataweb** del botón de pago (no requiere credenciales adicionales).
- Token opaco e irrepetible; el monto se valida del lado del servidor (no manipulable desde la URL).
- Expiración configurable y de un solo uso (no permite pagos duplicados); verificación de monto con reverso automático ante discrepancias.
- Listado de links generados con su estado (pendiente, pagado, expirado, cancelado) y enlace directo al pedido.

> 📘 **Guía para el personal de tienda:** pasos para generar y enviar links, ver [`docs/GUIA-LINKS-DE-PAGO.md`](docs/GUIA-LINKS-DE-PAGO.md).

## Integración Externa con Dolibarr ERP/CRM (datafastpaylink)

El módulo incluye un endpoint REST (`paylinkapi`) y sistema de webhooks para integrarse de forma nativa con el módulo de Dolibarr **`datafastpaylink`** (v1.2.0):

- **Creación remota de links:** Dolibarr puede emitir enlaces de pago con el saldo de una factura y precargar automáticamente los datos del pagador (Nombre tal cual figura en la tarjeta, Cédula/RUC, correo y teléfono).
- **Notificación por Webhook:** Al aprobarse un cobro en Datafast, PrestaShop notifica inmediatamente a Dolibarr (`/public/webhook.php`) para registrar el pago y asentar el valor líquido en la cuenta bancaria.
- **Autenticación Multi-Canal:** Seguridad por Clave Secreta API compatible con Cloudflare, proxies inversos y servidores Apache/Nginx/FastCGI.
- **Configuración en Backoffice:** En *Módulos → Datafast → Links de Pago*, copie la **URL Endpoint API** y la **Clave Secreta API**, y pegue la **URL de Webhook de Dolibarr**.

## Changelog

### v2.8.0 (2026-12-26)
Separación profesional Envío vs. Pago, Billetera Multi-Tarjeta (estilo Amazon) y Soporte Internacional (Colombia / Exterior):
- **Zona de pago desacoplada del envío (`ajaxcheckout` + `datafastPayment.tpl`):** El cliente puede pagar con su tarjeta, editar al vuelo su correo/celular/cédula registrados en el banco o elegir la pestaña *"Tarjeta de familiar / empresa / exterior"* sin alterar su cuenta ni la dirección de entrega en PrestaShop.
- **Carga instantánea sin bloqueo en Checkout:** `hookPaymentOptions()` ya no realiza llamadas cURL bloqueantes ni oculta silenciosamente Datafast cuando a la dirección de PrestaShop le falta cédula o celular.
- **Billetera segura de múltiples tarjetas (`DatafastCardWallet`):** Permite guardar varias tarjetas tokenizadas (propias o de familiares/empresa), recordando los metadatos bancarios de cada titular y verificando estrictamente la propiedad (`customer_id` + CSRF) al pagar o eliminar.
- **Soporte para tarjetas internacionales (Checkout y Links de Pago):** Selector de país de emisión de la tarjeta (Ecuador, Colombia, Perú, EE. UU., etc.), soporte automático de `PASSPORT` / documentos extranjeros (6 a 20 caracteres ajustados al estándar Dataweb Fase 2), recorte automático de RUC de 13 a 10 caracteres, bloqueo preventivo de Consumidor Final (`9999999999`) y fijación automática de Crédito Corriente (`00`) en tarjetas del exterior.
- **Corrección crítica de payload Datafast (`PaymentService`):** Corregida la inversión entre `billing.street1` y `shipping.street1`, añadidos `billing.city`, `shipping.city`, `shipping.postcode`, `identificationDocType` dinámico y detección de IP pública real detrás de Cloudflare/proxies.
- **Recuperación amigable ante rechazos y blindaje total anti-página-en-blanco (WSOD):**
  - Migración de todas las vistas públicas (`error.tpl`, `paylink.tpl`, `paylinkSuccess.tpl`) a la herencia estándar `{extends file='page.tpl'}` compatible con cualquier tema de PrestaShop 1.7, 8 y 9, más renderizador HTML autónomo de emergencia en `display()` en caso de fallos de compilación Smarty del tema.
  - Recuperación automática del carrito tras saltos cross-site de **3D Secure** (cuando el navegador bloquea cookies `SameSite`), idempotencia ante recargas (`Order::getIdByCartId`) y protección contra dobles cobros si falla el servidor SMTP o un hook externo después de aprobarse el pago.
  - Ampliación automática de columnas `TEXT` / `VARCHAR(64)` en `ps_datafast_transactions` para evitar rechazos SQL en servidores con MySQL estricto (`STRICT_TRANS_TABLES`).
  - Soporte de códigos 3DS 2.x (`100.390.116`, `100.380.401/501`), sugerencias prácticas para el comprador y diagnóstico técnico de permisos del MID / RedShield en el Backoffice.

### v2.7.4 (2026-08-20)
Configuración visual de Webhook de Dolibarr / ERP:
- **Panel de Webhook en Backoffice:** Campo para guardar la URL de Webhook de Dolibarr directamente desde la pestaña *Links de Pago*.
- **Despacho Seguro de Webhook:** Envío de notificación con autenticación multi-canal (Query `api_key`, `X-Datafast-Api-Key` y `Authorization: Bearer`).

### v2.7.3 (2026-08-20)
Corrección crítica en validación de API Key:
- **Corrección de flujo de autenticación:** Eliminada la comprobación prematura en memoria que bloqueaba la consulta SQL de respaldo en servidores con configuraciones globales (`id_shop = NULL`).

### v2.7.2 (2026-08-20)
Consulta directa en base de datos para verificación de API Key:
- **Respaldo directo SQL:** Consulta directa en la tabla `configuration` para validar la API Key independientemente de la tienda seleccionada en multitienda o del caché de configuración de PrestaShop.

### v2.7.1 (2026-08-20)
Corrección de autenticación API para integración con Dolibarr y servidores con FastCGI / Nginx / Apache:
- **Autenticación Multi-Canal:** Detección de API Key vía `getallheaders()`, `$_SERVER['HTTP_X_DATAFAST_API_KEY']`, `Authorization: Bearer`, `$_SERVER['REDIRECT_HTTP_AUTHORIZATION']` y parámetro `api_key`.
- **Persistencia Global de Clave API:** Almacenamiento y consulta a nivel global (`Configuration::getGlobalValue`) para garantizar coincidencia entre Front-Office y Back-Office.

### v2.7.0 (2026-08-20)
API REST y Webhook para integración de Links de Pago con **Dolibarr ERP/CRM** y sistemas externos:
- **Endpoint API (`paylinkapi`):** Permite crear links de pago con datos de cliente y consultar su estado en tiempo real mediante autenticación por Clave API (`X-Datafast-Api-Key`).
- **Webhook de Notificación:** Notifica automáticamente a Dolibarr (o URLs externas) al completarse y aprobarse un pago en Datafast.
- **Precarga de Pagador:** Soporte para precargar datos de cliente (nombre, correo, cédula/RUC, teléfono) al crear el link vía API.
- **Panel de Integración:** Visualización y copiado de la Clave API y URL de Endpoint desde el backoffice de PrestaShop.

### v2.6.3 (2026-08-20)
Mejoras informativas y tono formal (de usted) en el formulario de link de pago público:
- **Claridad de datos bancarios:** Se incorporó un aviso explicativo y textos de ayuda en cada campo indicando que los datos deben coincidir con los registrados en la entidad bancaria emisora (para evitar rechazos de 3D Secure / antifraude).
- **Nombre en la tarjeta:** Se especificó explícitamente que el nombre debe coincidir tal cual figura impreso en el plástico de la tarjeta.
- **Tono formal:** Adaptación de todos los textos, validaciones y comprobantes a lenguaje formal ("de usted").

### v2.6.2 (2026-08-14)
Corrección crítica: las páginas públicas del módulo (link de pago, comprobante y página
de error) caían con **HTTP 500** en PrestaShop 8.2+/9.x con el tema classic.

#### Causa raíz
Los temas classic 2.2+ (PS 8.x) y 3.x (PS 9.x) movieron el renderizado del logo a la
función Smarty `{renderLogo}`, definida en `_partials/helpers.tpl` y llamada por
`_partials/header.tpl`. El layout del tema incluye `helpers.tpl` antes que
`header.tpl`, pero las páginas públicas del módulo son documentos HTML completos que no
pasan por el layout e incluían `header.tpl` directamente → Smarty lanzaba
`SmartyCompilerException: unknown tag 'renderLogo'` → fatal con página en blanco.

#### Corrección
- `paylink.php`, `paylinkresult.php` y `error.php` asignan `datafast_theme_has_helpers`
  (true solo si el tema activo provee `templates/_partials/helpers.tpl`, verificado con
  `is_file(_PS_THEME_DIR_ . 'templates/_partials/helpers.tpl')`).
- `paylink.tpl`, `paylinkSuccess.tpl` y `error.tpl` incluyen `_partials/helpers.tpl`
  antes que `_partials/header.tpl`, únicamente cuando la bandera está activa.

#### Compatibilidad
En temas sin `helpers.tpl` (p. ej. classic de PS 1.7) la bandera es false y el
comportamiento es idéntico al anterior: la compatibilidad 1.7.6.0+ queda intacta.

#### Verificación
- Reproducción local del error exacto del servidor con Smarty 4.5.5 (la versión que
  corre la tienda afectada): sin el fix falla con `unknown tag 'renderLogo'`; con el
  fix, las 5 combinaciones plantilla/estado (message, form, widget, error, comprobante)
  renderizan y muestran el logo.
- Escenario PS 1.7 (tema sin `helpers.tpl`): renderiza igual que antes del cambio.

### v2.6.1 (2026-06-07)
Correcciones de compatibilidad con **PrestaShop 9** detectadas al verificar contra el core 9.0.3:
- Eliminada la llamada a `StockAvailable::setProductDependsOnStock()` (método inexistente en PS9) en la creación del producto genérico, que hacía que los links de **monto libre** cayeran siempre a modo solo-registro en vez de crear el pedido. La orderabilidad del producto virtual se mantiene con `setProductOutOfStock` + `setQuantity`.
- Removida la propiedad `$guestAllowed` de los controladores públicos (no existe en el core PS9; el acceso sin login se controla con `$auth = false`).

### v2.6.0 (2026-06-07)
Nueva funcionalidad: **Links de Pago** (cobra sin datáfono / sin registro del cliente).

#### Funcionalidad
- Generador de links de pago en el backoffice (*Configurar → Links de Pago*): monto libre (con/sin IVA) o productos del catálogo, con botón "Enviar por WhatsApp" y listado de links con su estado.
- Página pública de pago **sin login** (`controllers/front/paylink.php`): formulario mínimo del pagador + widget COPYandPAY de Datafast.
- Confirmación y creación de **pedido invitado** (`controllers/front/paylinkresult.php`): cliente `is_guest`, dirección, carrito y `validateOrder`; descuento de stock en links de catálogo.
- Nueva tabla `ps_datafast_paymentlinks` y helper `DatafastPaymentLink`; script de actualización `upgrade/upgrade-2.6.0.php`.
- Producto genérico virtual + `SpecificPrice` por carrito para fijar el total exacto en links de monto libre.

#### Seguridad
- Token opaco de 256 bits; monto siempre resuelto del lado del servidor (no manipulable por URL).
- Expiración configurable, un solo uso e idempotencia (sin pedidos duplicados al recargar).
- Verificación de monto contra la respuesta de Datafast con reverso automático ante discrepancias.

#### Reutilización
- Reutiliza las credenciales Dataweb existentes y los servicios `Config`/`PaymentService`/modelos **sin modificar el flujo de checkout actual** (todo es aditivo).

### v2.2.0 – v2.5.3 (2026-02 / 2026-03)
Correcciones de compatibilidad con **PrestaShop 9**: creación de `config.xml`, conversión de los endpoints AJAX a `ModuleFrontController` (`ajaxcall`, `ajaxtest`), uso de `$this->trans()`, constructor liviano sin I/O de archivos en el arranque, y arreglos del widget de pago y del botón de eliminar tipo de crédito (polyfill de `confirm_link`, error `headers already sent`).

### v2.1.0 (2026-02-25)
Auditoría de seguridad y compatibilidad con la documentación oficial de la API de Datafast.

#### Seguridad — SQL Injection
- Reemplazados todos los `str_replace("'","\'")` por `pSQL()` en queries SQL
- Protegido `$_GET["token"]` en `ajax-call.php` con `pSQL()`
- Protegido `$_POST['trxs']` en recuperación de transacciones con `pSQL()`
- Agregado `(int)` cast en IDs numéricos (`$id_transaction`, `$cart_id`) en queries UPDATE/INSERT
- Protegidos `$registrationId` y `$customer_id` con `pSQL()` en `result.php`
- Protegido `$this->name` con `pSQL()` y campos numéricos con `(int)` en `DatafastInstallments.php`

#### Seguridad — XSS
- Escapadas todas las variables de datos en templates Smarty con `|escape:'html':'UTF-8'`
- `confirmation.tpl`: Escapados `datafastBrand`, `datafastCardHolder`, `datafastAmount`, `datafastAuth` (datos de API visibles al cliente)
- `transactionsDetail.tpl`: Escapadas todas las variables de detalle de transacción
- `transactionsGrid.tpl`: Escapados inputs de búsqueda (`txtOrden`, `txtIdTrx`) y datos de tabla
- `error.tpl`: Escapado `{$error_msg}`
- Protegido `$refund_ExtendedDescription` con `htmlspecialchars()` en mensajes HTML dinámicos

#### Compatibilidad Datafast API
- **Fix crítico**: Corregido header `Authorization: Bearer` que contenía un TAB (`\t`) en lugar de espacio, violando RFC 6750. Afectaba `PaymentService.php`, `ajax-call.php`, `datafast.php` y `api/ajax-test-call.php`
- **Nuevo parámetro**: Agregado `customParameters[SHOPPER_ECI]` al request de checkout, requerido por la documentación de Datafast como valor de seguridad fijo. Incluye campo configurable `ECI` en el panel de administración
- **Cart items habilitados**: Reactivado el envío de items del carrito (`cart.items[n].name`, `description`, `price`, `quantity`) en el request de checkout. Estaba deshabilitado (`return []` en `addItemsToBody()`)
- **División por cero**: Protegido el cálculo de proporción de descuento (`$razon`) cuando los subtotales (`$subtotalIVA + $subtotalIVA0`) son 0

#### Limpieza de código
- Eliminado método muerto `getAuthRefund()` en `PaymentService.php`
- Removidos todos los `str_replace("'","\'")` residuales en `result.php`

### v2.0.0 (2026-02-24)
Actualización de compatibilidad para PHP 8.1+ y PrestaShop 9.x.

#### Cambios principales
- **PHP 8.1+**: Requisito mínimo actualizado de PHP 7.2 a PHP 8.1
- **PrestaShop 9.x**: Compatibilidad verificada con PrestaShop 9.0.3
- **Eliminada dependencia httpful**: Se removió `nategood/httpful` (abandonada). El módulo ya usaba cURL directamente
- **PHPUnit actualizado**: De ^8 a ^9 para compatibilidad con PHP 8.1

#### Fixes de tipos nullable (PHP 8.1 strict types)
- Todos los getters/setters de modelos (`PaymentResultDetails`, `PaymentCustomer`, `PaymentResult`, `PaymentResponse`, `PaymentCard`, `CardBrands`, `DatafastRequest`) actualizados con tipos nullable (`?string`, `?bool`, `?PaymentResult`, etc.)
- `PaymentResponse::paymentError()` corregido con parámetros default
- `DatafastRequest::setAmount()` acepta valores mixtos con cast interno a `(float)`

#### Fixes de null safety
- Valores de `Configuration::get()` en `Config.php` protegidos con `(string)($value ?? '')`
- Accesos a respuestas JSON de refund protegidos con `?? ''` (datafast.php y result.php)
- Valores de BD pasados a `round()` protegidos con `?? 0`
- `Tools::getValue('MD')` casteado a `(string)` antes de `trim()`

#### Fixes de rutas y constantes removidas
- Includes en `datafast.php` cambiados de rutas relativas a `__DIR__ . '/...'`
- `ajax-call.php`: Corregida ruta faltante de separador `/` en `dirname(__FILE__)`
- `api/ajax-test-call.php`: Include cambiado a usar `__DIR__`
- `_PS_BASE_URL_` (removida en PS 9) reemplazada por `$this->context->shop->getBaseURL(true)` y `Tools::getShopDomainSsl(true)`

#### Fixes de compatibilidad PrestaShop 9
- Removido `$this->registerHook('payment')` (hook legacy eliminado en PS 8+)
- Versión mínima PS actualizada a `1.7.0`
- `displayViewCustomerLink()`: Parámetros reordenados (required antes de optional)

#### Variables no inicializadas
- Inicializadas variables antes de su uso: `$arr`, `$txtOrden`, `$txtIdTrx`, `$data`, `$duplicates`, `$errorsTrxs`, `$success`, `$defaultTermType`, `$defaultInstallments`, `$response` en `requestRefund()`

#### Fix de páginas en blanco
Corregido el problema donde el módulo mostraba una **página en blanco** cuando ocurrían errores durante el proceso de pago (reportado en PHP 7.4 + PrestaShop 1.7.8).

**Causas raíz identificadas:**

| # | Causa | Efecto |
|---|-------|--------|
| 1 | `processPayment()` devolvía string vacío o error cURL → `json_decode()` retornaba `null` → acceso a `null["result"]["code"]` | Fatal Error sin captura |
| 2 | `PaymentResponse::paymentError()` llamaba constructor sin los 12 parámetros requeridos | `ArgumentCountError` |
| 3 | `hookPaymentOptions()` sin try/catch: si la API fallaba, el checkout completo se rompía | Página de checkout en blanco |
| 4 | Zero `try/catch` en todo `postProcess()` del controlador de resultado | Cualquier excepción = blank |
| 5 | `$paymentResponse['registrationId']` sin verificar existencia de la key | Warning/Fatal según PHP |

**Correcciones:**
- `try/catch(\Exception + \Error)` en `postProcess()` → redirige a página de error con mensaje amigable en lugar de página en blanco
- Validación de respuesta API (`json_decode`) antes de procesarla: si es `null`, redirige a error
- `try/catch` en `addTransaction()` para que un fallo en BD no rompa el flujo de pago
- `try/catch` en `hookPaymentOptions()`: si falla, retorna `[]` (oculta opción de pago en lugar de romper el checkout)
- Validación de `checkOutId` vacío antes de mostrar formulario de pago
- Validación de `$objResponseRefund` en refunds antes de acceder a keys
- Accesos a `paymentBrand`, `amount`, `AuthCode`, `holder` protegidos con `?? ''`
- `$registrationId` protegido con `?? ''`
- `addTransaction()` usa `pSQL()` para escapar valores en INSERT
- `return` después de `redirectTo()` para evitar ejecución de código residual

### v1.1.6 (original)
- Versión original del módulo para PHP 7.2+ y PrestaShop 1.7+

## Soporte

- **Issues**: [GitHub Issues](https://github.com/bambinounos/Datafast-PrestaShop/issues)
- **Autor original**: Sismetic (notificaciones@sismetic.com)

## Licencia

Módulo propietario de Datafast / Sismetic.
