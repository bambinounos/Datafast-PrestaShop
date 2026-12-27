{extends file='page.tpl'}

{block name='page_content'}
<section class="page-content card card-block" style="max-width:740px;margin:16px auto;padding:26px;">
    {if !empty($is_paid_pending_sync)}
        <h3 class="h3" style="color:#0369a1;margin-bottom:14px;">Pago autorizado &mdash; Confirmación manual requerida</h3>
        <article class="alert alert-warning" role="alert" style="line-height:1.55;">
            {$error_msg|escape:'html':'UTF-8'}
        </article>
    {else}
        <h3 class="h3" style="color:#991b1b;margin-bottom:14px;">No pudimos completar su pago</h3>
        <article class="alert alert-danger" role="alert" style="line-height:1.5;">
            <strong>Detalle de la pasarela / banco:</strong> {$error_msg|escape:'html':'UTF-8'}
            {if !empty($error_bank_detail)}
                <div style="font-size:12.5px;margin-top:4px;opacity:0.9;">
                    Respuesta técnica: {$error_bank_detail|escape:'html':'UTF-8'}
                </div>
            {/if}
            {if !empty($error_code)}
                <div style="font-size:12px;margin-top:4px;opacity:0.85;">
                    Código de referencia: <code>{$error_code|escape:'html':'UTF-8'}</code>
                </div>
            {/if}
        </article>
    {/if}

    {if !empty($advice_list)}
        <div style="background:#f8fafc;border:1px solid #cbd5e1;border-radius:8px;padding:16px 18px;margin:16px 0;">
            <p style="margin:0 0 8px;font-weight:700;color:#0f172a;">
                Recomendaciones para continuar sin inconvenientes:
            </p>
            <ul style="margin:0;padding-left:20px;color:#334155;line-height:1.55;">
                {foreach from=$advice_list item=tip}
                    <li style="margin-bottom:6px;">{$tip|escape:'html':'UTF-8'}</li>
                {/foreach}
            </ul>
        </div>
    {/if}

    {if empty($is_paid_pending_sync)}
        <p style="color:#475569;font-size:13.5px;margin-bottom:18px;">
            Sus productos y su dirección de entrega se mantienen guardados. Puede volver a intentar con la misma tarjeta corrigiendo los datos del titular o elegir otra tarjeta.
        </p>
    {/if}

    <div style="display:flex;flex-wrap:wrap;gap:12px;align-items:center;">
        <a href="{$redirect|escape:'html':'UTF-8'}" class="btn btn-primary btn-lg">
            {if !empty($is_paid_pending_sync)}Contactar a la tienda{else}Volver a intentar el pago{/if}
        </a>
        <a href="{$cart_url|escape:'html':'UTF-8'}" class="btn btn-secondary">
            Revisar mi carrito
        </a>
    </div>
</section>
{/block}
