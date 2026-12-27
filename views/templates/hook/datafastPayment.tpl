<section class="df-checkout-root" id="df-checkout-root">
    {* Barra superior que separa claramente la dirección de entrega respecto del pago *}
    <div class="df-shipping-banner">
        <div class="df-shipping-icon" aria-hidden="true">&#128230;</div>
        <div class="df-shipping-body">
            <div class="df-shipping-title">
                Dirección de entrega del pedido <span class="df-badge-neutral">Independiente del pago</span>
            </div>
            <div class="df-shipping-text">{$shippingSummary|escape:'html':'UTF-8'}</div>
            <div class="df-shipping-subtext">
                Puede pagar con su propia tarjeta, la de un familiar, empresa o emitida en el exterior sin modificar su envío ni su cuenta.
            </div>
        </div>
    </div>

    {* Pestañas estilo Amazon: Billetera guardada | Mi tarjeta | Tarjeta de otro titular / exterior *}
    <div class="df-payer-card">
        <div class="df-section-header">
            <span class="df-step-pill">1</span>
            <div>
                <h4 class="df-section-title">¿Con qué tarjeta desea realizar el pago?</h4>
                <p class="df-section-subtitle">Los datos bancarios de esta sección se usan únicamente para que el banco emisor apruebe la transacción (3D Secure).</p>
            </div>
        </div>

        <div class="df-mode-tabs" role="tablist" id="df-mode-tabs">
            {if count($savedCards) > 0}
                <button type="button"
                        class="df-mode-tab {if $initialPayerMode == 'saved_card'}is-active{/if}"
                        data-df-mode="saved_card"
                        id="df-tab-saved">
                    <span class="df-tab-icon">&#128274;</span>
                    <span>Mis tarjetas guardadas (<span id="df-saved-count">{count($savedCards)}</span>)</span>
                </button>
            {/if}
            <button type="button"
                    class="df-mode-tab {if $initialPayerMode == 'account'}is-active{/if}"
                    data-df-mode="account"
                    id="df-tab-account">
                <span class="df-tab-icon">&#128179;</span>
                <span>Mi tarjeta</span>
            </button>
            <button type="button"
                    class="df-mode-tab {if $initialPayerMode == 'third_party'}is-active{/if}"
                    data-df-mode="third_party"
                    id="df-tab-third-party">
                <span class="df-tab-icon">&#128101;</span>
                <span>Tarjeta de familiar / empresa / exterior</span>
            </button>
        </div>

        {* Mensajes de alerta o validación inline (sin alerts bruscos del navegador) *}
        <div id="df-global-alert" class="df-alert df-alert-error" style="display:none;" role="alert"></div>

        {* PANEL A: Billetera de múltiples tarjetas guardadas (estilo Amazon) *}
        <div id="df-panel-saved" class="df-panel" {if $initialPayerMode != 'saved_card'}style="display:none;"{/if}>
            <div class="df-saved-list" id="df-saved-list">
                {foreach from=$savedCards item=card name=savedLoop}
                    <label class="df-saved-item {if $smarty.foreach.savedLoop.first}is-selected{/if}" data-card-row="{$card.id|intval}">
                        <input type="radio"
                               name="df_saved_card_radio"
                               class="df-saved-radio"
                               value="{$card.id|intval}"
                               data-is-intl="{if $card.is_international}1{else}0{/if}"
                               data-country="{$card.country_iso|escape:'html':'UTF-8'}"
                               {if $smarty.foreach.savedLoop.first}checked{/if}>
                        <div class="df-saved-main">
                            <div class="df-saved-top">
                                <span class="df-brand-badge df-brand-{$card.brand_code|lower|escape:'html':'UTF-8'}">{$card.brand_label|escape:'html':'UTF-8'}</span>
                                <strong class="df-saved-mask">{$card.masked_title|escape:'html':'UTF-8'}</strong>
                                {if $card.expiry}
                                    <span class="df-saved-exp">Vence {$card.expiry|escape:'html':'UTF-8'}</span>
                                {/if}
                                {if $card.is_international}
                                    <span class="df-badge-intl">Exterior ({$card.country_iso|escape:'html':'UTF-8'})</span>
                                {/if}
                            </div>
                            <div class="df-saved-meta">
                                Titular: <strong>{$card.holder_name|escape:'html':'UTF-8'}</strong>
                                {if $card.payer_email}
                                    <span class="df-meta-sep">&middot;</span> {$card.payer_email|escape:'html':'UTF-8'}
                                {/if}
                            </div>
                        </div>
                        <button type="button"
                                class="df-btn-delete-card"
                                data-delete-card-id="{$card.id|intval}"
                                title="Eliminar esta tarjeta guardada">
                            Eliminar
                        </button>
                    </label>
                {/foreach}
            </div>

            {* Completar dato único en caso de tarjeta heredada de versión anterior sin cédula/teléfono *}
            <div id="df-legacy-completion" class="df-legacy-box" style="display:none;">
                <p class="df-legacy-help">
                    <strong>Verificación única requerida por el banco:</strong> complete el dato faltante del titular para continuar con su tarjeta guardada:
                </p>
                <div class="df-grid-2">
                    <div class="df-field">
                        <label class="df-label" for="df-legacy-doc">Identificación del titular (Cédula / RUC / Pasaporte)</label>
                        <input type="text" id="df-legacy-doc" class="df-input" value="{$defaultPayer.doc_id|escape:'html':'UTF-8'}" placeholder="Ej: 1712345678">
                    </div>
                    <div class="df-field">
                        <label class="df-label" for="df-legacy-phone">Celular registrado en el banco</label>
                        <input type="tel" id="df-legacy-phone" class="df-input" value="{$defaultPayer.phone|escape:'html':'UTF-8'}" placeholder="Ej: 0991234567">
                    </div>
                </div>
                <button type="button" class="df-btn-primary" id="df-btn-retry-saved">Confirmar y cargar tarjeta guardada</button>
            </div>
        </div>

        {* PANEL B: Resumen compacto para "Mi tarjeta" cuando los datos ya están completos *}
        <div id="df-panel-summary" class="df-panel" style="display:none;">
            <div class="df-summary-box">
                <div class="df-summary-info">
                    <div class="df-summary-line">
                        <strong id="df-sum-name">{$defaultPayer.given_name|escape:'html':'UTF-8'} {$defaultPayer.surname|escape:'html':'UTF-8'}</strong>
                        <span class="df-badge-country" id="df-sum-country">{$defaultPayer.billing_country|escape:'html':'UTF-8'}</span>
                    </div>
                    <div class="df-summary-details">
                        <span><strong>ID Banco:</strong> <span id="df-sum-doc">{$defaultPayer.doc_id|escape:'html':'UTF-8'}</span></span>
                        <span class="df-meta-sep">&middot;</span>
                        <span><strong>Correo Banco:</strong> <span id="df-sum-email">{$defaultPayer.email|escape:'html':'UTF-8'}</span></span>
                        <span class="df-meta-sep">&middot;</span>
                        <span><strong>Celular 3DS:</strong> <span id="df-sum-phone">{$defaultPayer.phone|escape:'html':'UTF-8'}</span></span>
                    </div>
                    <div class="df-summary-tip">
                        &#128161; ¿En su banco tiene registrado otro correo o celular? Edítelo aquí para evitar rechazos.
                    </div>
                </div>
                <div class="df-summary-actions">
                    <button type="button" class="df-btn-secondary" id="df-btn-edit-payer">
                        Editar datos bancarios
                    </button>
                </div>
            </div>
        </div>

        {* PANEL C: Formulario editable de Datos Bancarios del Titular (Mi tarjeta editada o Familiar/Exterior) *}
        <div id="df-panel-form" class="df-panel" style="display:none;">
            <div class="df-bank-notice" id="df-form-notice">
                <strong>Importante para evitar rechazos:</strong> ingrese los datos tal como están <strong>registrados en el banco emisor de la tarjeta</strong> (correo y celular donde el titular recibe notificaciones o códigos 3D Secure).
            </div>

            <div class="df-grid-2">
                <div class="df-field">
                    <label class="df-label" for="df-given-name">Nombre(s) del titular de la tarjeta <span class="df-req">*</span></label>
                    <input type="text" id="df-given-name" class="df-input" maxlength="48" placeholder="Ej: María Fernanda" autocomplete="cc-given-name">
                    <div class="df-field-error" data-error-for="given_name"></div>
                </div>
                <div class="df-field">
                    <label class="df-label" for="df-surname">Apellido(s) del titular de la tarjeta <span class="df-req">*</span></label>
                    <input type="text" id="df-surname" class="df-input" maxlength="48" placeholder="Ej: Gómez Pérez" autocomplete="cc-family-name">
                    <div class="df-field-error" data-error-for="surname"></div>
                </div>
            </div>

            <div class="df-grid-2">
                <div class="df-field">
                    <label class="df-label" for="df-billing-country">País donde se emitió la tarjeta <span class="df-req">*</span></label>
                    <select id="df-billing-country" class="df-select">
                        {foreach from=$issuingCountries item=c}
                            <option value="{$c.iso|escape:'html':'UTF-8'}">{$c.name|escape:'html':'UTF-8'} ({$c.iso|escape:'html':'UTF-8'})</option>
                        {/foreach}
                    </select>
                </div>
                <div class="df-field">
                    <label class="df-label" for="df-doc-type">Tipo de identificación del titular <span class="df-req">*</span></label>
                    <select id="df-doc-type" class="df-select">
                        <option value="IDCARD">Cédula / RUC (Ecuador)</option>
                        <option value="PASSPORT">Pasaporte / Documento extranjero</option>
                    </select>
                </div>
            </div>

            <div class="df-grid-2">
                <div class="df-field">
                    <label class="df-label" for="df-doc-id" id="df-doc-label">N.º de Cédula o RUC del titular <span class="df-req">*</span></label>
                    <input type="text" id="df-doc-id" class="df-input" maxlength="20" placeholder="Ej: 1712345678">
                    <small class="df-help" id="df-doc-help">Identificación del dueño de la tarjeta (no usar Consumidor Final).</small>
                    <div class="df-field-error" data-error-for="doc_id"></div>
                </div>
                <div class="df-field">
                    <label class="df-label" for="df-phone">Celular registrado en el banco (SMS / OTP) <span class="df-req">*</span></label>
                    <input type="tel" id="df-phone" class="df-input" maxlength="22" placeholder="Ej: 0991234567 o +573001234567">
                    <small class="df-help">Número móvil donde el banco envía códigos de seguridad 3D Secure.</small>
                    <div class="df-field-error" data-error-for="phone"></div>
                </div>
            </div>

            <div class="df-grid-2">
                <div class="df-field">
                    <label class="df-label" for="df-email">Correo electrónico registrado en el banco <span class="df-req">*</span></label>
                    <input type="email" id="df-email" class="df-input" maxlength="128" placeholder="correo.banco@ejemplo.com">
                    <small class="df-help">Correo asociado a la tarjeta en el banco emisor.</small>
                    <div class="df-field-error" data-error-for="email"></div>
                </div>
                <div class="df-field">
                    <label class="df-label" for="df-billing-city">Ciudad asociada a la tarjeta <span class="df-req">*</span></label>
                    <input type="text" id="df-billing-city" class="df-input" maxlength="50" placeholder="Ej: Quito, Guayaquil, Bogotá...">
                    <small class="df-help">Ciudad del domicilio bancario del titular.</small>
                    <div class="df-field-error" data-error-for="billing_city"></div>
                </div>
            </div>

            <div class="df-field">
                <label class="df-label" for="df-billing-street">Dirección de facturación de la tarjeta <span class="df-optional">(opcional si es local)</span></label>
                <input type="text" id="df-billing-street" class="df-input" maxlength="100" placeholder="Ej: Av. Amazonas y Naciones Unidas">
            </div>

            <div class="df-form-actions">
                <button type="button" class="df-btn-primary" id="df-btn-apply-payer">
                    Confirmar titular y cargar formulario de tarjeta
                </button>
                <button type="button" class="df-btn-link" id="df-btn-cancel-edit" style="display:none;">
                    Cancelar
                </button>
            </div>
        </div>
    </div>

    {* SECCIÓN 2: Contenedor dinámico del Widget Seguro PCI-DSS de Datafast *}
    <div class="df-widget-card" id="df-widget-card">
        <div class="df-section-header">
            <span class="df-step-pill">2</span>
            <div>
                <h4 class="df-section-title">Datos seguros de la tarjeta &mdash; Total: ${$orderTotalFormatted|escape:'html':'UTF-8'} USD</h4>
                <p class="df-section-subtitle">Conexión cifrada directa con Datafast (PCI-DSS / 3D Secure).</p>
            </div>
        </div>

        <div id="df-intl-banner" class="df-intl-notice" style="display:none;">
            &#127760; <strong>Tarjeta internacional detectada (<span id="df-intl-country-code">EXT</span>):</strong>
            por normativa de Datafast, las tarjetas emitidas fuera de Ecuador se procesan únicamente en <strong>Crédito Corriente (pago único)</strong>.
        </div>

        <div id="df-terms-warning" class="df-alert df-alert-warning" style="display:none;" role="alert">
            Por favor, marque la casilla <strong>&laquo;Estoy de acuerdo con los términos del servicio&raquo;</strong> de la tienda antes de pulsar Pagar.
        </div>

        <div id="df-widget-loading" class="df-loading-box" style="display:none;">
            <div class="df-spinner"></div>
            <span>Preparando conexión segura con Datafast...</span>
        </div>

        <div id="df-widget-placeholder" class="df-placeholder-box" style="display:none;">
            Complete y confirme arriba los datos bancarios del titular para habilitar el ingreso seguro de la tarjeta.
        </div>

        <div id="df-widget-mount"></div>
    </div>

    {* Configuración serializada para el controlador JS (evita conflictos de llaves con Smarty) *}
    <script type="application/json" id="df-checkout-config">
        {
            "ajaxCheckoutUrl": "{$ajaxCheckoutUrl|escape:'javascript'}",
            "ajaxDeleteCardUrl": "{$ajaxDeleteCardUrl|escape:'javascript'}",
            "csrfToken": "{$datafastCsrfToken|escape:'javascript'}",
            "initialMode": "{$initialPayerMode|escape:'javascript'}",
            "defaultPayer": {$defaultPayerJson nofilter},
            "defaultPayerValid": {if $defaultPayerValid}true{else}false{/if},
            "defaultPayerFirstError": "{$defaultPayerFirstError|escape:'javascript'}",
            "savedCards": {$savedCardsJson nofilter},
            "style": "{$style|escape:'javascript'}",
            "requireCvv": {$requirecvv},
            "customerTokenEnabled": {if $customertoken == '1'}true{else}false{/if},
            "defaultTermType": "{$defaultTermType|escape:'javascript'}",
            "defaultInstallments": "{$defaultInstallments|escape:'javascript'}",
            "corrienteOptionCode": "{$corrienteOptionCode|escape:'javascript'}",
            "termTypes": [
                {section name=co loop=$termtypes}
                    {
                        "code": "{$termtypes[co].code|escape:'javascript'}",
                        "name": "{$termtypes[co].name|escape:'javascript'}"
                    }{if !$smarty.section.co.last},{/if}
                {/section}
            ]
        }
    </script>

    {literal}
    <style>
        .df-checkout-root {
            margin: 12px 0 18px;
            font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, Helvetica, Arial, sans-serif;
            color: #1e293b;
            text-align: left;
        }
        .df-shipping-banner {
            display: flex;
            align-items: flex-start;
            gap: 12px;
            background: #f8fafc;
            border: 1px solid #cbd5e1;
            border-left: 4px solid #0284c7;
            border-radius: 8px;
            padding: 12px 14px;
            margin-bottom: 14px;
        }
        .df-shipping-icon {
            font-size: 20px;
            line-height: 1.2;
        }
        .df-shipping-title {
            font-size: 13px;
            font-weight: 700;
            color: #0f172a;
            display: flex;
            flex-wrap: wrap;
            align-items: center;
            gap: 8px;
        }
        .df-shipping-text {
            font-size: 13px;
            color: #334155;
            margin-top: 2px;
            font-weight: 500;
        }
        .df-shipping-subtext {
            font-size: 12px;
            color: #64748b;
            margin-top: 3px;
        }
        .df-badge-neutral {
            background: #e0f2fe;
            color: #0369a1;
            font-size: 11px;
            font-weight: 600;
            padding: 2px 8px;
            border-radius: 999px;
        }
        .df-payer-card, .df-widget-card {
            background: #ffffff;
            border: 1px solid #dbe3ec;
            border-radius: 10px;
            padding: 16px;
            margin-bottom: 14px;
            box-shadow: 0 1px 3px rgba(15, 23, 42, 0.04);
        }
        .df-section-header {
            display: flex;
            align-items: flex-start;
            gap: 10px;
            margin-bottom: 14px;
        }
        .df-step-pill {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            min-width: 24px;
            height: 24px;
            border-radius: 50%;
            background: #0f4c81;
            color: #ffffff;
            font-size: 12px;
            font-weight: 700;
            margin-top: 1px;
        }
        .df-section-title {
            margin: 0;
            font-size: 15px;
            font-weight: 700;
            color: #0f172a;
        }
        .df-section-subtitle {
            margin: 2px 0 0;
            font-size: 12.5px;
            color: #64748b;
        }
        .df-mode-tabs {
            display: flex;
            flex-wrap: wrap;
            gap: 8px;
            margin-bottom: 14px;
        }
        .df-mode-tab {
            flex: 1 1 auto;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            gap: 6px;
            padding: 9px 12px;
            font-size: 13px;
            font-weight: 600;
            color: #334155;
            background: #f1f5f9;
            border: 1px solid #cbd5e1;
            border-radius: 8px;
            cursor: pointer;
            transition: all 0.15s ease;
        }
        .df-mode-tab:hover {
            background: #e2e8f0;
            color: #0f172a;
        }
        .df-mode-tab.is-active {
            background: #eff6ff;
            color: #1d4ed8;
            border-color: #2563eb;
            box-shadow: 0 0 0 1px #2563eb inset;
        }
        .df-saved-list {
            display: flex;
            flex-direction: column;
            gap: 8px;
        }
        .df-saved-item {
            display: flex;
            align-items: center;
            gap: 12px;
            padding: 11px 13px;
            border: 1px solid #cbd5e1;
            border-radius: 8px;
            background: #f8fafc;
            cursor: pointer;
            margin: 0;
            transition: border-color 0.15s ease, background 0.15s ease;
        }
        .df-saved-item.is-selected {
            border-color: #2563eb;
            background: #eff6ff;
        }
        .df-saved-main {
            flex: 1;
            min-width: 0;
        }
        .df-saved-top {
            display: flex;
            flex-wrap: wrap;
            align-items: center;
            gap: 8px;
            font-size: 13.5px;
        }
        .df-saved-meta {
            font-size: 12px;
            color: #475569;
            margin-top: 3px;
        }
        .df-brand-badge {
            display: inline-block;
            padding: 2px 7px;
            font-size: 11px;
            font-weight: 700;
            text-transform: uppercase;
            border-radius: 4px;
            background: #1e293b;
            color: #ffffff;
        }
        .df-brand-visa { background: #1a1f71; }
        .df-brand-master, .df-brand-mastercard { background: #c2410c; }
        .df-brand-amex { background: #0284c7; }
        .df-brand-diners { background: #0f766e; }
        .df-saved-exp {
            font-size: 12px;
            color: #64748b;
        }
        .df-badge-intl, .df-badge-country {
            font-size: 11px;
            font-weight: 700;
            padding: 2px 7px;
            border-radius: 4px;
            background: #dbeafe;
            color: #1e40af;
        }
        .df-btn-delete-card {
            background: #ffffff;
            border: 1px solid #fca5a5;
            color: #dc2626;
            font-size: 12px;
            font-weight: 600;
            padding: 5px 10px;
            border-radius: 6px;
            cursor: pointer;
        }
        .df-btn-delete-card:hover {
            background: #fef2f2;
            border-color: #dc2626;
        }
        .df-summary-box {
            display: flex;
            flex-wrap: wrap;
            align-items: center;
            justify-content: space-between;
            gap: 12px;
            background: #f8fafc;
            border: 1px solid #cbd5e1;
            border-radius: 8px;
            padding: 12px 14px;
        }
        .df-summary-line {
            display: flex;
            align-items: center;
            gap: 8px;
            font-size: 14px;
            color: #0f172a;
        }
        .df-summary-details {
            font-size: 12.5px;
            color: #334155;
            margin-top: 4px;
            line-height: 1.5;
        }
        .df-summary-tip {
            font-size: 12px;
            color: #0369a1;
            margin-top: 5px;
        }
        .df-meta-sep {
            margin: 0 5px;
            color: #94a3b8;
        }
        .df-bank-notice {
            background: #f0f9ff;
            border: 1px solid #bae6fd;
            color: #0c4a6e;
            font-size: 12.5px;
            padding: 10px 12px;
            border-radius: 7px;
            margin-bottom: 12px;
            line-height: 1.45;
        }
        .df-intl-notice {
            background: #eff6ff;
            border: 1px solid #bfdbfe;
            color: #1e3a8a;
            font-size: 12.5px;
            padding: 10px 12px;
            border-radius: 7px;
            margin-bottom: 12px;
        }
        .df-grid-2 {
            display: grid;
            grid-template-columns: repeat(2, minmax(0, 1fr));
            gap: 12px;
        }
        @media (max-width: 640px) {
            .df-grid-2 {
                grid-template-columns: 1fr;
            }
            .df-mode-tabs {
                flex-direction: column;
            }
        }
        .df-field {
            margin-bottom: 10px;
        }
        .df-label {
            display: block;
            font-size: 12.5px;
            font-weight: 600;
            color: #1e293b;
            margin-bottom: 4px;
        }
        .df-req { color: #dc2626; }
        .df-optional { font-weight: 400; color: #64748b; font-size: 11.5px; }
        .df-input, .df-select {
            width: 100%;
            box-sizing: border-box;
            padding: 8px 10px;
            font-size: 13.5px;
            color: #0f172a;
            background: #ffffff;
            border: 1px solid #cbd5e1;
            border-radius: 6px;
            height: 38px;
        }
        .df-input:focus, .df-select:focus {
            outline: none;
            border-color: #2563eb;
            box-shadow: 0 0 0 2px rgba(37, 99, 235, 0.15);
        }
        .df-input.is-invalid {
            border-color: #dc2626;
            background: #fef2f2;
        }
        .df-help {
            display: block;
            font-size: 11.5px;
            color: #64748b;
            margin-top: 3px;
        }
        .df-field-error {
            font-size: 12px;
            color: #dc2626;
            font-weight: 500;
            margin-top: 3px;
            min-height: 0;
        }
        .df-form-actions {
            display: flex;
            flex-wrap: wrap;
            align-items: center;
            gap: 10px;
            margin-top: 8px;
        }
        .df-btn-primary {
            background: #0f4c81;
            color: #ffffff;
            border: none;
            border-radius: 7px;
            padding: 10px 16px;
            font-size: 13.5px;
            font-weight: 600;
            cursor: pointer;
        }
        .df-btn-primary:hover { background: #0c3d69; }
        .df-btn-primary:disabled { opacity: 0.65; cursor: wait; }
        .df-btn-secondary {
            background: #ffffff;
            color: #0f4c81;
            border: 1px solid #0f4c81;
            border-radius: 7px;
            padding: 7px 12px;
            font-size: 12.5px;
            font-weight: 600;
            cursor: pointer;
        }
        .df-btn-secondary:hover { background: #f0f9ff; }
        .df-btn-link {
            background: transparent;
            border: none;
            color: #475569;
            font-size: 13px;
            text-decoration: underline;
            cursor: pointer;
            padding: 6px 8px;
        }
        .df-alert {
            padding: 10px 12px;
            border-radius: 7px;
            font-size: 13px;
            margin-bottom: 12px;
        }
        .df-alert-error {
            background: #fef2f2;
            border: 1px solid #fecaca;
            color: #991b1b;
        }
        .df-alert-warning {
            background: #fffbeb;
            border: 1px solid #fde68a;
            color: #92400e;
        }
        .df-loading-box {
            display: flex;
            align-items: center;
            justify-content: center;
            gap: 10px;
            padding: 24px 16px;
            color: #334155;
            font-size: 13.5px;
        }
        .df-spinner {
            width: 20px;
            height: 20px;
            border: 2.5px solid #cbd5e1;
            border-top-color: #0f4c81;
            border-radius: 50%;
            animation: dfSpin 0.75s linear infinite;
        }
        @keyframes dfSpin { to { transform: rotate(360deg); } }
        .df-placeholder-box {
            padding: 18px 14px;
            background: #f8fafc;
            border: 1px dashed #cbd5e1;
            border-radius: 8px;
            color: #64748b;
            font-size: 13px;
            text-align: center;
        }
        .df-save-card-row {
            display: flex;
            align-items: flex-start;
            gap: 8px;
            margin: 12px 0;
            padding: 10px 12px;
            background: #f8fafc;
            border: 1px solid #e2e8f0;
            border-radius: 7px;
            font-size: 12.5px;
            color: #1e293b;
        }
        .df-save-card-row input[type="checkbox"] {
            margin-top: 2px;
        }
        .df-legacy-box {
            margin-top: 12px;
            padding: 12px;
            background: #fffbeb;
            border: 1px solid #fde68a;
            border-radius: 8px;
        }
        .df-legacy-help {
            font-size: 12.5px;
            color: #92400e;
            margin: 0 0 10px;
        }
        /* Oculta el botón nativo de OPPWA "Use another card" cuando se usa nuestra billetera superior */
        #df-widget-mount button[data-action="show-initial-forms"] {
            display: none !important;
        }
    </style>

    <script type="text/javascript">
        (function () {
            var cfgEl = document.getElementById('df-checkout-config');
            if (!cfgEl) {
                return;
            }
            var CFG = {};
            try {
                CFG = JSON.parse(cfgEl.textContent || '{}');
            } catch (e) {
                return;
            }

            var state = {
                mode: CFG.initialMode || 'account',
                editingAccount: !CFG.defaultPayerValid,
                confirmedAccountPayer: Object.assign({}, CFG.defaultPayer || {}),
                accountValid: !!CFG.defaultPayerValid,
                activeCheckoutId: '',
                loading: false,
                initializedOnce: false,
                currentWidgetMeta: null
            };

            function el(id) { return document.getElementById(id); }

            function showAlert(msg) {
                var box = el('df-global-alert');
                if (!box) return;
                if (!msg) {
                    box.style.display = 'none';
                    box.textContent = '';
                    return;
                }
                box.textContent = msg;
                box.style.display = 'block';
            }

            function clearFieldErrors() {
                document.querySelectorAll('#df-panel-form .df-field-error').forEach(function (node) {
                    node.textContent = '';
                });
                document.querySelectorAll('#df-panel-form .df-input').forEach(function (inp) {
                    inp.classList.remove('is-invalid');
                });
            }

            function displayFieldErrors(errors) {
                clearFieldErrors();
                if (!errors) return;
                var mapInputId = {
                    given_name: 'df-given-name',
                    surname: 'df-surname',
                    doc_id: 'df-doc-id',
                    phone: 'df-phone',
                    email: 'df-email',
                    billing_city: 'df-billing-city'
                };
                Object.keys(errors).forEach(function (key) {
                    var errNode = document.querySelector('#df-panel-form [data-error-for="' + key + '"]');
                    if (errNode) {
                        errNode.textContent = errors[key];
                    }
                    if (mapInputId[key] && el(mapInputId[key])) {
                        el(mapInputId[key]).classList.add('is-invalid');
                    }
                });
            }

            function unloadDatafastWidget() {
                state.activeCheckoutId = '';
                if (typeof window.wpwl !== 'undefined' && window.wpwl && typeof window.wpwl.unload === 'function') {
                    try {
                        window.wpwl.unload();
                    } catch (err) {}
                }
                document.querySelectorAll('script[src*="paymentWidgets.js"]').forEach(function (s) {
                    if (s.parentNode) s.parentNode.removeChild(s);
                });
                var mount = el('df-widget-mount');
                if (mount) {
                    mount.innerHTML = '';
                }
            }

            function syncCountryAndDocUi(countryChangedByUser) {
                var countrySel = el('df-billing-country');
                var docTypeSel = el('df-doc-type');
                var docLabel = el('df-doc-label');
                var docHelp = el('df-doc-help');
                var docInput = el('df-doc-id');
                var cityInput = el('df-billing-city');
                var streetInput = el('df-billing-street');
                if (!countrySel || !docTypeSel) return;

                var iso = countrySel.value || 'EC';
                if (iso !== 'EC') {
                    docTypeSel.value = 'PASSPORT';
                    if (countryChangedByUser) {
                        var defaultCity = (CFG.defaultPayer && CFG.defaultPayer.billing_city) ? CFG.defaultPayer.billing_city : '';
                        if (cityInput && (cityInput.value === defaultCity || cityInput.value === 'Quito')) {
                            cityInput.value = '';
                        }
                        if (streetInput && CFG.defaultPayer && streetInput.value === CFG.defaultPayer.billing_street) {
                            streetInput.value = '';
                        }
                    }
                } else if (countryChangedByUser && docInput && !/[A-Za-z]/.test(docInput.value)) {
                    docTypeSel.value = 'IDCARD';
                }

                var isPassport = (docTypeSel.value === 'PASSPORT' || iso !== 'EC');
                if (docLabel) {
                    docLabel.innerHTML = isPassport
                        ? 'N.º de Identificación o Pasaporte <span class="df-req">*</span>'
                        : 'N.º de Cédula o RUC del titular <span class="df-req">*</span>';
                }
                if (docInput) {
                    docInput.placeholder = isPassport ? 'Ej: 79123456 o AB1234567' : 'Ej: 1712345678';
                }
                if (docHelp) {
                    docHelp.textContent = isPassport
                        ? 'Acepta cédula extranjera (ej. Colombia, Perú) o pasaporte alfanumérico.'
                        : 'Cédula (10 dígitos) o RUC (13 dígitos) del titular de la tarjeta.';
                }
            }

            function populateForm(data) {
                clearFieldErrors();
                el('df-given-name').value = data.given_name || '';
                el('df-surname').value = data.surname || '';
                el('df-billing-country').value = data.billing_country || 'EC';
                el('df-doc-type').value = data.doc_type || ((data.billing_country && data.billing_country !== 'EC') ? 'PASSPORT' : 'IDCARD');
                el('df-doc-id').value = data.doc_id || '';
                el('df-phone').value = data.phone || '';
                el('df-email').value = data.email || '';
                el('df-billing-city').value = data.billing_city || '';
                el('df-billing-street').value = data.billing_street || '';
                syncCountryAndDocUi(false);
            }

            function updateSummaryLabels(payer) {
                if (el('df-sum-name')) el('df-sum-name').textContent = ((payer.given_name || '') + ' ' + (payer.surname || '')).trim();
                if (el('df-sum-country')) el('df-sum-country').textContent = payer.billing_country || 'EC';
                if (el('df-sum-doc')) el('df-sum-doc').textContent = payer.doc_id || '';
                if (el('df-sum-email')) el('df-sum-email').textContent = payer.email || '';
                if (el('df-sum-phone')) el('df-sum-phone').textContent = payer.phone || '';
            }

            function checkTermsAccepted() {
                var chk = document.getElementById('conditions_to_approve[terms-and-conditions]')
                    || document.querySelector('input[name="conditions_to_approve[terms-and-conditions]"]');
                var warn = el('df-terms-warning');
                if (chk && !chk.checked) {
                    if (warn) warn.style.display = 'block';
                    chk.scrollIntoView({ behavior: 'smooth', block: 'center' });
                    return false;
                }
                if (warn) warn.style.display = 'none';
                return true;
            }

            window.datafastSetInstallment = function (selObj) {
                if (!selObj || !selObj.value) return;
                var parts = selObj.value.split('|');
                ['Card', 'Registration'].forEach(function (suffix) {
                    var tEl = document.getElementById('termtype' + suffix);
                    var nEl = document.getElementById('numinstall' + suffix);
                    if (tEl) tEl.value = parts[0] || '00';
                    if (nEl) nEl.value = parts[1] || '0';
                });
            };

            function configureWpwlOptions(meta) {
                var isIntl = !!meta.isInternational;
                var initTerm = isIntl ? '00' : (CFG.defaultTermType || '00');
                var initInst = isIntl ? '0' : (CFG.defaultInstallments || '0');

                window.wpwlOptions = {
                    style: CFG.style || 'plain',
                    locale: 'es',
                    maskCvv: true,
                    brandDetection: true,
                    brandDetectionPriority: ['VISA', 'ALIA', 'MASTER', 'AMEX', 'DINERS', 'DISCOVER'],
                    labels: {
                        cvv: 'CVV',
                        cardHolder: 'Nombre impreso en la tarjeta'
                    },
                    registrations: {
                        requireCvv: !!CFG.requireCvv,
                        hideInitialPaymentForms: true
                    },
                    onReady: function () {
                        var $ = window.jQuery;
                        if (!$) return;

                        if (meta.allowSaveCard) {
                            var saveChecked = '';
                            var saveText = (meta.payerMode === 'third_party')
                                ? 'Guardar esta tarjeta de forma segura en mi billetera para futuras compras'
                                : 'Guardar mi tarjeta de forma segura para próximas compras (tokenizada por Datafast)';
                            var saveHtml = '<label class="df-save-card-row">'
                                + '<input type="checkbox" name="createRegistration" value="true" ' + saveChecked + ' />'
                                + '<span>' + saveText + '</span>'
                                + '</label>';
                            $('form.wpwl-form-card').find('.wpwl-button').before(saveHtml);
                        }

                        if (CFG.termTypes && CFG.termTypes.length > 0 && !isIntl) {
                            var optionsHtml = '';
                            CFG.termTypes.forEach(function (tt) {
                                optionsHtml += '<option value="' + tt.code.replace(/"/g, '&quot;') + '">' + tt.name + '</option>';
                            });
                            var selectHtml = '<div class="wpwl-group installments-group wpwl-clearfix">'
                                + '<div class="wpwl-label">Tipo de Crédito</div>'
                                + '<div class="wpwl-wrapper"><select id="cboInstallments" class="wpwl-control" onchange="window.datafastSetInstallment(this);">'
                                + optionsHtml
                                + '</select></div></div>';
                            $('form.wpwl-form-card').find('.wpwl-button').before(selectHtml);
                            $('form.wpwl-form-registrations').find('.wpwl-button').before(selectHtml);
                        }

                        var hiddenFields = function (suffix) {
                            return '<input type="hidden" id="termtype' + suffix + '" name="customParameters[SHOPPER_TIPOCREDITO]" value="' + initTerm + '">'
                                + '<input type="hidden" id="numinstall' + suffix + '" name="recurring.numberOfInstallments" value="' + initInst + '">';
                        };
                        $('form.wpwl-form-card').find('.wpwl-button').before(hiddenFields('Card'));
                        $('form.wpwl-form-registrations').find('.wpwl-button').before(hiddenFields('Registration'));

                        var badge = '<div style="margin:12px 0 10px;"><img src="https://www.datafast.com.ec/images/verified.png" alt="Datafast Verificado" style="display:block;margin:0 auto;max-width:280px;width:100%;"></div>';
                        $('form.wpwl-form-card').find('.wpwl-button').before(badge);

                        // Precargar nombre sugerido del titular pero mantenerlo editable y reactivar botón al escribir
                        var $holder = $('form.wpwl-form-card .wpwl-control-cardHolder');
                        if ($holder.length) {
                            if (meta.cardHolderSuggestion && !$holder.val()) {
                                $holder.val(meta.cardHolderSuggestion);
                            }
                            $holder.on('input keyup change', function () {
                                $(this).removeClass('wpwl-has-error');
                                $('.wpwl-hint-cardHolderError').remove();
                                $('.wpwl-button-pay').removeClass('wpwl-button-error').prop('disabled', false).removeAttr('disabled');
                            });
                        }

                        $('.wpwl-button-pay').on('click', function (ev) {
                            if (!checkTermsAccepted()) {
                                ev.preventDefault();
                                ev.stopImmediatePropagation();
                                return false;
                            }
                        });
                    },
                    onBeforeSubmitCard: function () {
                        if (!checkTermsAccepted()) {
                            return false;
                        }
                        var $ = window.jQuery;
                        if ($) {
                            var $holder = $('.wpwl-control-cardHolder');
                            var holderVal = ($holder.val() || '').trim();
                            if (holderVal.length < 2) {
                                $('.wpwl-hint-cardHolderError').remove();
                                $holder.addClass('wpwl-has-error').after('<div class="wpwl-hint wpwl-hint-cardHolderError">Ingrese el nombre impreso en la tarjeta</div>');
                                return false;
                            }
                        }
                        return true;
                    },
                    onBeforeSubmitDirectDebit: function () {
                        return checkTermsAccepted();
                    }
                };
            }

            function mountWidget(meta) {
                unloadDatafastWidget();
                state.currentWidgetMeta = meta;
                state.activeCheckoutId = meta.checkoutId;

                var intlBanner = el('df-intl-banner');
                var intlCode = el('df-intl-country-code');
                if (intlBanner) {
                    if (meta.isInternational) {
                        if (intlCode) intlCode.textContent = meta.countryIso || 'EXT';
                        intlBanner.style.display = 'block';
                    } else {
                        intlBanner.style.display = 'none';
                    }
                }

                if (el('df-widget-placeholder')) el('df-widget-placeholder').style.display = 'none';

                configureWpwlOptions(meta);

                var mount = el('df-widget-mount');
                var form = document.createElement('form');
                form.action = meta.actionUrl;
                form.className = 'paymentWidgets';
                form.id = 'datafastPaymentForm';
                form.setAttribute('data-brands', 'VISA MASTER AMEX DINERS DISCOVER ALIA');
                mount.appendChild(form);

                var script = document.createElement('script');
                script.src = meta.scriptUrl;
                script.async = true;
                document.body.appendChild(script);
            }

            function requestCheckoutSession(payload, onSuccess) {
                if (state.loading) return;
                state.loading = true;
                showAlert('');
                unloadDatafastWidget();

                if (el('df-widget-placeholder')) el('df-widget-placeholder').style.display = 'none';
                if (el('df-widget-loading')) el('df-widget-loading').style.display = 'flex';
                var applyBtn = el('df-btn-apply-payer');
                if (applyBtn) applyBtn.disabled = true;

                payload.csrf_token = CFG.csrfToken;

                fetch(CFG.ajaxCheckoutUrl, {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    credentials: 'same-origin',
                    body: JSON.stringify(payload)
                })
                .then(function (resp) { return resp.json(); })
                .then(function (data) {
                    state.loading = false;
                    if (el('df-widget-loading')) el('df-widget-loading').style.display = 'none';
                    if (applyBtn) applyBtn.disabled = false;

                    if (!data || !data.success) {
                        if (data && data.needs_profile_completion && el('df-legacy-completion')) {
                            el('df-legacy-completion').style.display = 'block';
                        }
                        if (data && data.errors) {
                            displayFieldErrors(data.errors);
                        }
                        showAlert((data && data.error) ? data.error : 'Por favor, revise los datos del titular.');
                        if (el('df-widget-placeholder')) el('df-widget-placeholder').style.display = 'block';
                        return;
                    }

                    if (el('df-legacy-completion')) el('df-legacy-completion').style.display = 'none';
                    mountWidget(data);
                    if (typeof onSuccess === 'function') onSuccess(data);
                })
                .catch(function () {
                    state.loading = false;
                    if (el('df-widget-loading')) el('df-widget-loading').style.display = 'none';
                    if (applyBtn) applyBtn.disabled = false;
                    showAlert('Error de conexión al preparar el formulario seguro. Por favor, intente nuevamente.');
                    if (el('df-widget-placeholder')) el('df-widget-placeholder').style.display = 'block';
                });
            }

            function getSelectedSavedCardId() {
                var checked = document.querySelector('input[name="df_saved_card_radio"]:checked');
                return checked ? parseInt(checked.value, 10) : 0;
            }

            function renderPanelsForMode() {
                showAlert('');
                document.querySelectorAll('.df-mode-tab').forEach(function (btn) {
                    btn.classList.toggle('is-active', btn.getAttribute('data-df-mode') === state.mode);
                });

                var pSaved = el('df-panel-saved');
                var pSum = el('df-panel-summary');
                var pForm = el('df-panel-form');
                var btnCancel = el('df-btn-cancel-edit');

                if (pSaved) pSaved.style.display = 'none';
                if (pSum) pSum.style.display = 'none';
                if (pForm) pForm.style.display = 'none';
                if (el('df-intl-banner')) el('df-intl-banner').style.display = 'none';

                if (state.mode === 'saved_card') {
                    if (pSaved) pSaved.style.display = 'block';
                    var cardId = getSelectedSavedCardId();
                    if (cardId > 0) {
                        requestCheckoutSession({ payer_mode: 'saved_card', saved_card_id: cardId });
                    }
                    return;
                }

                if (state.mode === 'account') {
                    if (!state.editingAccount && state.accountValid) {
                        updateSummaryLabels(state.confirmedAccountPayer);
                        if (pSum) pSum.style.display = 'block';
                        var reqPayload = Object.assign({ payer_mode: 'account' }, state.confirmedAccountPayer);
                        requestCheckoutSession(reqPayload);
                    } else {
                        populateForm(state.confirmedAccountPayer);
                        if (btnCancel) btnCancel.style.display = state.accountValid ? 'inline-block' : 'none';
                        if (pForm) pForm.style.display = 'block';
                        unloadDatafastWidget();
                        if (el('df-widget-placeholder')) el('df-widget-placeholder').style.display = 'block';
                        if (!state.accountValid && CFG.defaultPayerFirstError) {
                            showAlert('Para habilitar el formulario de tarjeta, complete los datos bancarios del titular: ' + CFG.defaultPayerFirstError);
                        }
                    }
                    return;
                }

                // Modo third_party: formulario limpio para familiar, empresa o tarjeta del exterior
                populateForm({
                    given_name: '',
                    surname: '',
                    billing_country: 'EC',
                    doc_type: 'IDCARD',
                    doc_id: '',
                    phone: '',
                    email: '',
                    billing_city: '',
                    billing_street: ''
                });
                if (btnCancel) btnCancel.style.display = 'none';
                if (pForm) pForm.style.display = 'block';
                unloadDatafastWidget();
                if (el('df-widget-placeholder')) el('df-widget-placeholder').style.display = 'block';
            }

            function collectFormPayload() {
                return {
                    payer_mode: state.mode === 'third_party' ? 'third_party' : 'account',
                    given_name: (el('df-given-name').value || '').trim(),
                    surname: (el('df-surname').value || '').trim(),
                    billing_country: el('df-billing-country').value || 'EC',
                    doc_type: el('df-doc-type').value || 'AUTO',
                    doc_id: (el('df-doc-id').value || '').trim(),
                    phone: (el('df-phone').value || '').trim(),
                    email: (el('df-email').value || '').trim(),
                    billing_city: (el('df-billing-city').value || '').trim(),
                    billing_street: (el('df-billing-street').value || '').trim()
                };
            }

            function handleDeleteSavedCard(cardId, rowEl) {
                if (!confirm('¿Desea eliminar esta tarjeta guardada de su cuenta?')) {
                    return;
                }
                var body = new URLSearchParams();
                body.set('format', 'json');
                body.set('card_id', String(cardId));
                body.set('csrf_token', CFG.csrfToken);

                fetch(CFG.ajaxDeleteCardUrl, {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
                    credentials: 'same-origin',
                    body: body.toString()
                })
                .then(function (r) { return r.json(); })
                .then(function (res) {
                    if (!res || !res.success) {
                        showAlert((res && res.message) ? res.message : 'No se pudo eliminar la tarjeta.');
                        return;
                    }
                    if (rowEl && rowEl.parentNode) {
                        rowEl.parentNode.removeChild(rowEl);
                    }
                    var remaining = document.querySelectorAll('input[name="df_saved_card_radio"]');
                    var countSpan = el('df-saved-count');
                    if (countSpan) countSpan.textContent = String(remaining.length);

                    if (remaining.length === 0) {
                        var savedTab = el('df-tab-saved');
                        if (savedTab && savedTab.parentNode) savedTab.parentNode.removeChild(savedTab);
                        state.mode = 'account';
                        renderPanelsForMode();
                    } else {
                        remaining[0].checked = true;
                        document.querySelectorAll('.df-saved-item').forEach(function (lbl) {
                            lbl.classList.remove('is-selected');
                        });
                        var firstRow = remaining[0].closest('.df-saved-item');
                        if (firstRow) firstRow.classList.add('is-selected');
                        renderPanelsForMode();
                    }
                })
                .catch(function () {
                    showAlert('Ocurrió un error al intentar eliminar la tarjeta.');
                });
            }

            function bindUiEvents() {
                document.querySelectorAll('.df-mode-tab').forEach(function (tab) {
                    tab.addEventListener('click', function () {
                        var nextMode = this.getAttribute('data-df-mode');
                        if (!nextMode) return;
                        state.mode = nextMode;
                        if (nextMode === 'account') {
                            state.editingAccount = !state.accountValid;
                        }
                        renderPanelsForMode();
                    });
                });

                document.querySelectorAll('input[name="df_saved_card_radio"]').forEach(function (radio) {
                    radio.addEventListener('change', function () {
                        document.querySelectorAll('.df-saved-item').forEach(function (item) {
                            item.classList.remove('is-selected');
                        });
                        var parentRow = this.closest('.df-saved-item');
                        if (parentRow) parentRow.classList.add('is-selected');
                        if (el('df-legacy-completion')) el('df-legacy-completion').style.display = 'none';
                        requestCheckoutSession({
                            payer_mode: 'saved_card',
                            saved_card_id: parseInt(this.value, 10)
                        });
                    });
                });

                document.querySelectorAll('[data-delete-card-id]').forEach(function (delBtn) {
                    delBtn.addEventListener('click', function (ev) {
                        ev.preventDefault();
                        ev.stopPropagation();
                        var id = parseInt(this.getAttribute('data-delete-card-id'), 10);
                        var row = this.closest('.df-saved-item');
                        handleDeleteSavedCard(id, row);
                    });
                });

                if (el('df-btn-retry-saved')) {
                    el('df-btn-retry-saved').addEventListener('click', function () {
                        var cardId = getSelectedSavedCardId();
                        if (!cardId) return;
                        requestCheckoutSession({
                            payer_mode: 'saved_card',
                            saved_card_id: cardId,
                            doc_id: (el('df-legacy-doc').value || '').trim(),
                            phone: (el('df-legacy-phone').value || '').trim()
                        });
                    });
                }

                if (el('df-btn-edit-payer')) {
                    el('df-btn-edit-payer').addEventListener('click', function () {
                        state.editingAccount = true;
                        renderPanelsForMode();
                    });
                }

                if (el('df-btn-cancel-edit')) {
                    el('df-btn-cancel-edit').addEventListener('click', function () {
                        state.editingAccount = false;
                        renderPanelsForMode();
                    });
                }

                if (el('df-billing-country')) {
                    el('df-billing-country').addEventListener('change', function () {
                        syncCountryAndDocUi(true);
                    });
                }
                if (el('df-doc-type')) {
                    el('df-doc-type').addEventListener('change', function () {
                        syncCountryAndDocUi(false);
                    });
                }

                if (el('df-btn-apply-payer')) {
                    el('df-btn-apply-payer').addEventListener('click', function () {
                        clearFieldErrors();
                        var formPayload = collectFormPayload();
                        requestCheckoutSession(formPayload, function () {
                            if (state.mode === 'account') {
                                state.confirmedAccountPayer = formPayload;
                                state.accountValid = true;
                                state.editingAccount = false;
                                updateSummaryLabels(formPayload);
                                if (el('df-panel-form')) el('df-panel-form').style.display = 'none';
                                if (el('df-panel-summary')) el('df-panel-summary').style.display = 'block';
                            }
                        });
                    });
                }

                // Ocultar botón estándar de confirmación de PrestaShop cuando Datafast está seleccionado
                var datafastRadio = document.querySelector("input[data-module-name='datafast']");
                var confirmationBtn = document.querySelector('#payment-confirmation button[type="submit"]');

                function activateIfSelected() {
                    if (datafastRadio && datafastRadio.checked) {
                        if (confirmationBtn) confirmationBtn.style.display = 'none';
                        if (!state.initializedOnce) {
                            state.initializedOnce = true;
                            renderPanelsForMode();
                        }
                    }
                }

                if (datafastRadio) {
                    datafastRadio.addEventListener('change', activateIfSelected);
                    activateIfSelected();
                } else {
                    // Si es la única opción de pago o tema OPC sin radio data-module-name
                    state.initializedOnce = true;
                    renderPanelsForMode();
                }

                document.querySelectorAll("input[name='payment-option']").forEach(function (radio) {
                    if (radio.dataset.moduleName !== 'datafast') {
                        radio.addEventListener('change', function () {
                            if (confirmationBtn) confirmationBtn.style.display = '';
                        });
                    }
                });

                var termsChk = document.getElementById('conditions_to_approve[terms-and-conditions]')
                    || document.querySelector('input[name="conditions_to_approve[terms-and-conditions]"]');
                if (termsChk) {
                    termsChk.addEventListener('change', function () {
                        if (this.checked && el('df-terms-warning')) {
                            el('df-terms-warning').style.display = 'none';
                        }
                    });
                }
            }

            if (document.readyState === 'loading') {
                document.addEventListener('DOMContentLoaded', bindUiEvents);
            } else {
                bindUiEvents();
            }
        })();
    </script>
    {/literal}
</section>
