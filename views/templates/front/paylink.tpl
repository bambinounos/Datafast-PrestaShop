{*
* Página pública de pago por link Datafast (sin login).
* Soporta tarjetas de Ecuador e internacionales (Colombia, EE. UU., etc.).
* Hereda de page.tpl para compatibilidad universal con cualquier tema PrestaShop 1.7 / 8 / 9.
* Estados: message | form | widget
*}
{extends file='page.tpl'}

{block name='page_content'}
<section id="content" class="page-content card card-block" style="max-width:720px;margin:20px auto;padding:24px;">

                    <h3 class="h3" style="margin-bottom:16px;">Pago seguro en línea &mdash; Datafast</h3>

                    {if $paylink_state == 'message'}

                        <article class="alert alert-info mt-2" role="alert">
                            {$paylink_message|escape:'html':'UTF-8'}
                        </article>

                    {elseif $paylink_state == 'widget'}

                        <div class="card card-block mb-3" style="padding:15px;background:#f8fafc;border:1px solid #dbe3ec;border-radius:8px;">
                            <p class="h4" style="margin:0;">Total a pagar: <strong>${$paylink_amount|escape:'html':'UTF-8'} USD</strong></p>
                            {if $paylink_reference}<p class="text-muted" style="margin:4px 0 0;">{$paylink_reference|escape:'html':'UTF-8'}</p>{/if}
                            {if $paylink_description}<p style="margin:6px 0 0;">{$paylink_description|escape:'html':'UTF-8'}</p>{/if}
                        </div>

                        {if $is_international}
                            <div class="alert alert-info" role="alert" style="margin:12px 0;font-size:13.5px;">
                                &#127760; <strong>Tarjeta internacional ({$payer_country_iso|escape:'html':'UTF-8'}):</strong>
                                por normativa de Datafast, las tarjetas emitidas fuera de Ecuador se procesan en <strong>Crédito Corriente (pago único)</strong>.
                            </div>
                        {/if}

                        <div id="paylink-terms-warning" class="alert alert-warning" role="alert" style="display:none;margin:12px 0;">
                            Por favor, acepte los términos y condiciones de la compra antes de pulsar Pagar.
                        </div>

                        <div class="form-group" style="margin:15px 0;">
                            <label style="cursor:pointer;font-weight:500;">
                                <input type="checkbox" id="conditions_to_approve[terms-and-conditions]" value="1">
                                Acepto los términos y condiciones de la compra.
                            </label>
                        </div>

                        <section>
                            <script type="text/javascript">
                                function setInstallment(selObj) {
                                    var isRegistration = (selObj.parentElement.parentElement.parentElement.parentElement.className + "").includes('wpwl-form-registrations');
                                    var form = isRegistration ? 'Registration' : 'Card';
                                    var objNumInstall = document.getElementById("numinstall" + form);
                                    var objCreditType = document.getElementById("termtype" + form);
                                    var res = selObj.value.split("|");
                                    if (objCreditType) objCreditType.value = res[0];
                                    if (objNumInstall) objNumInstall.value = res[1];
                                }

                                function paylinkTermsAccepted() {
                                    var chk = document.getElementById('conditions_to_approve[terms-and-conditions]');
                                    var warn = document.getElementById('paylink-terms-warning');
                                    if (chk && !chk.checked) {
                                        if (warn) warn.style.display = 'block';
                                        chk.scrollIntoView({ behavior: 'smooth', block: 'center' });
                                        return false;
                                    }
                                    if (warn) warn.style.display = 'none';
                                    return true;
                                }

                                var wpwlOptions = {
                                    onReady: function () {
                                        {if $termtypes}
                                        var tipocredito = '<div class="wpwl-group installments-group wpwl-clearfix">' +
                                            '<div class="wpwl-label">Tipo de Crédito</div>' +
                                            '<select id="cboInstallments" class="wpwl-control" onChange="javascript:setInstallment(this);">' +
                                            {section name=co loop=$termtypes}
                                                '<option value="{$termtypes[co].code|escape:'javascript'}">{$termtypes[co].name|escape:'javascript'}</option>' +
                                            {/section}
                                            '</select></div>';
                                        $('form.wpwl-form-card').find('.wpwl-button').before(tipocredito);
                                        {/if}

                                        var termtype = function (form) {
                                            return '<input type="hidden" id="termtype' + form + '" name="customParameters[SHOPPER_TIPOCREDITO]" value="{$defaultTermType|escape:'javascript'}">';
                                        };
                                        $('form.wpwl-form-card').find('.wpwl-button').before(termtype('Card'));

                                        var datafastBadge = '<div style="margin:12px 0;"><img src="https://www.datafast.com.ec/images/verified.png" alt="Datafast" style="display:block;margin:0 auto;max-width:280px;width:100%;"></div>';
                                        $('form.wpwl-form-card').find('.wpwl-button').before(datafastBadge);

                                        var installs = function (form) {
                                            return '<input type="hidden" id="numinstall' + form + '" name="recurring.numberOfInstallments" value="{$defaultInstallments|escape:'javascript'}">';
                                        };
                                        $('form.wpwl-form-card').find('.wpwl-button').before(installs('Card'));

                                        var $holder = $('.wpwl-control-cardHolder');
                                        var holderSuggestion = "{$card_holder_suggestion|escape:'javascript'}";
                                        if ($holder.length) {
                                            if (holderSuggestion && !$holder.val()) {
                                                $holder.val(holderSuggestion);
                                            }
                                            $holder.on('input keyup change', function () {
                                                $(this).removeClass('wpwl-has-error');
                                                $('.wpwl-hint-cardHolderError').remove();
                                                $('.wpwl-button-pay').removeClass('wpwl-button-error').prop('disabled', false).removeAttr('disabled');
                                            });
                                        }

                                        $(".wpwl-button-pay").on("click", function (ev) {
                                            if (!paylinkTermsAccepted()) {
                                                ev.preventDefault();
                                                ev.stopImmediatePropagation();
                                                return false;
                                            }
                                        });
                                    },
                                    style: "{$style|escape:'javascript'}",
                                    onBeforeSubmitCard: function () {
                                        if (!paylinkTermsAccepted()) {
                                            return false;
                                        }
                                        var holder = ($('.wpwl-control-cardHolder').val() || '').trim();
                                        if (holder.length < 2) {
                                            $('.wpwl-hint-cardHolderError').remove();
                                            $('.wpwl-control-cardHolder').addClass('wpwl-has-error').after('<div class="wpwl-hint wpwl-hint-cardHolderError">Ingrese el nombre impreso en la tarjeta</div>');
                                            return false;
                                        }
                                        return true;
                                    },
                                    locale: "es",
                                    maskCvv: true,
                                    brandDetection: true,
                                    brandDetectionPriority: ["VISA", "ALIA", "MASTER", "AMEX", "DINERS", "DISCOVER"],
                                    labels: {
                                        cvv: "CVV",
                                        cardHolder: "Nombre (tal como figura en la tarjeta)"
                                    },
                                    registrations: {
                                        requireCvv: {$requirecvv},
                                        hideInitialPaymentForms: true
                                    }
                                };
                            </script>
                            <script defer src="{$checkScript|escape:'html':'UTF-8'}"></script>
                            <form action="{$action|escape:'html':'UTF-8'}" class="paymentWidgets" id="datafastPaymentForm" data-brands="VISA MASTER AMEX DINERS DISCOVER ALIA">
                            </form>
                        </section>

                    {else}

                        <div class="card card-block mb-3" style="padding:15px;background:#f8fafc;border:1px solid #dbe3ec;border-radius:8px;">
                            <p class="h4" style="margin:0;">Total a pagar: <strong>${$paylink_amount|escape:'html':'UTF-8'} USD</strong></p>
                            {if $paylink_reference}<p class="text-muted" style="margin:4px 0 0;">{$paylink_reference|escape:'html':'UTF-8'}</p>{/if}
                            {if $paylink_description}<p style="margin:6px 0 0;">{$paylink_description|escape:'html':'UTF-8'}</p>{/if}
                        </div>

                        {if $paylink_error}
                            <article class="alert alert-danger" role="alert">{$paylink_error|escape:'html':'UTF-8'}</article>
                        {/if}

                        <div class="alert alert-info" role="alert" style="margin-bottom:20px; line-height:1.5;">
                            <strong>Información importante:</strong> Para evitar que el banco rechace el cobro o falle la verificación 3D Secure, ingrese los datos del <strong>titular de la tarjeta</strong> tal como están <strong>registrados en su entidad bancaria</strong>.
                        </div>

                        <form method="post" action="{$paylink_form_action|escape:'html':'UTF-8'}">
                            <input type="hidden" name="submitDatafastPayer" value="1">

                            <div class="form-group">
                                <label class="form-control-label"><strong>Nombre y Apellido (tal cual figura en la tarjeta)</strong> <span class="text-danger">*</span></label>
                                <input type="text" name="payer_name" class="form-control" required
                                       placeholder="Ej: JUAN PEREZ"
                                       value="{$payer_name|escape:'html':'UTF-8'}">
                                <small class="form-text text-muted">Ingrese el nombre completo del titular de la tarjeta de crédito o débito.</small>
                            </div>

                            <div class="row">
                                <div class="col-md-6 form-group">
                                    <label class="form-control-label"><strong>País donde se emitió la tarjeta</strong> <span class="text-danger">*</span></label>
                                    <select name="payer_country" id="paylink_payer_country" class="form-control">
                                        {foreach from=$issuing_countries item=c}
                                            <option value="{$c.iso|escape:'html':'UTF-8'}" {if $payer_country == $c.iso}selected{/if}>
                                                {$c.name|escape:'html':'UTF-8'} ({$c.iso|escape:'html':'UTF-8'})
                                            </option>
                                        {/foreach}
                                    </select>
                                </div>
                                <div class="col-md-6 form-group">
                                    <label class="form-control-label"><strong>Tipo de identificación</strong> <span class="text-danger">*</span></label>
                                    <select name="payer_doc_type" id="paylink_payer_doc_type" class="form-control">
                                        <option value="IDCARD" {if $payer_doc_type == 'IDCARD'}selected{/if}>Cédula / RUC (Ecuador)</option>
                                        <option value="PASSPORT" {if $payer_doc_type == 'PASSPORT'}selected{/if}>Pasaporte / Documento extranjero</option>
                                    </select>
                                </div>
                            </div>

                            <div class="row">
                                <div class="col-md-6 form-group">
                                    <label class="form-control-label"><strong id="paylink_dni_label">Número de identificación (en el banco)</strong> <span class="text-danger">*</span></label>
                                    <input type="text" name="payer_dni" id="paylink_payer_dni" class="form-control" required
                                           placeholder="Ej: 1712345678"
                                           value="{$payer_dni|escape:'html':'UTF-8'}">
                                    <small class="form-text text-muted" id="paylink_dni_help">Cédula, RUC o pasaporte del titular (no usar Consumidor Final).</small>
                                </div>
                                <div class="col-md-6 form-group">
                                    <label class="form-control-label"><strong>Ciudad asociada a la tarjeta</strong> <span class="text-danger">*</span></label>
                                    <input type="text" name="payer_city" id="paylink_payer_city" class="form-control"
                                           placeholder="Ej: Quito, Guayaquil, Bogotá..."
                                           value="{$payer_city|escape:'html':'UTF-8'}">
                                    <small class="form-text text-muted">Ciudad del domicilio registrado en su banco.</small>
                                </div>
                            </div>

                            <div class="form-group">
                                <label class="form-control-label"><strong>Correo electrónico (registrado en el banco)</strong> <span class="text-danger">*</span></label>
                                <input type="email" name="payer_email" class="form-control" required
                                       placeholder="correo@ejemplo.com"
                                       value="{$payer_email|escape:'html':'UTF-8'}">
                                <small class="form-text text-muted">Correo electrónico donde su banco envía estados de cuenta o códigos de seguridad.</small>
                            </div>

                            <div class="form-group">
                                <label class="form-control-label"><strong>Teléfono celular (registrado en el banco)</strong> <span class="text-danger">*</span></label>
                                <input type="tel" name="payer_phone" class="form-control" required
                                       placeholder="Ej: 0991234567 o +573001234567"
                                       value="{$payer_phone|escape:'html':'UTF-8'}">
                                <small class="form-text text-muted">Número móvil donde su banco le envía el SMS o código de autorización (OTP) de 3D Secure.</small>
                            </div>

                            <button type="submit" class="btn btn-primary btn-lg" style="margin-top:10px; width:100%;">Continuar al pago seguro</button>
                        </form>

                        {literal}
                        <script type="text/javascript">
                            (function () {
                                var cSel = document.getElementById('paylink_payer_country');
                                var dSel = document.getElementById('paylink_payer_doc_type');
                                var dInp = document.getElementById('paylink_payer_dni');
                                var dHelp = document.getElementById('paylink_dni_help');
                                var cityInp = document.getElementById('paylink_payer_city');
                                if (!cSel || !dSel) return;

                                function syncPaylinkCountry(changedByUser) {
                                    var iso = cSel.value || 'EC';
                                    if (iso !== 'EC') {
                                        dSel.value = 'PASSPORT';
                                        if (cityInp) cityInp.required = true;
                                    } else {
                                        if (changedByUser && dInp && !/[A-Za-z]/.test(dInp.value)) {
                                            dSel.value = 'IDCARD';
                                        }
                                        if (cityInp) cityInp.required = false;
                                    }
                                    var isPass = (dSel.value === 'PASSPORT' || iso !== 'EC');
                                    if (dInp) {
                                        dInp.placeholder = isPass ? 'Ej: 79123456 o AB1234567' : 'Ej: 1712345678';
                                    }
                                    if (dHelp) {
                                        dHelp.textContent = isPass
                                            ? 'Acepta cédula extranjera (ej. Colombia, Perú) o pasaporte.'
                                            : 'Cédula (10 dígitos) o RUC (13 dígitos) del titular de la tarjeta.';
                                    }
                                }

                                cSel.addEventListener('change', function () { syncPaylinkCountry(true); });
                                dSel.addEventListener('change', function () { syncPaylinkCountry(false); });
                                syncPaylinkCountry(false);
                            })();
                        </script>
                        {/literal}

                    {/if}
</section>
{/block}
