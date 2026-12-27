{*
* Comprobante de pago aprobado por link (modo solo-registro / respaldo).
* Hereda de page.tpl para máxima compatibilidad con temas PS 1.7 / 8 / 9.
*}
{extends file='page.tpl'}

{block name='page_content'}
<section class="page-content card card-block" style="max-width:680px;margin:18px auto;padding:24px;">
    <article class="alert alert-success" role="alert">
        <h3 style="margin-top:0;">¡Pago aprobado!</h3>
        <p style="margin-bottom:0;">Su pago se procesó correctamente. Muchas gracias por su compra.</p>
    </article>

    <ul class="list-unstyled" style="line-height:1.8;font-size:14.5px;margin-top:16px;">
        <li><strong>Monto pagado:</strong> ${$amount|escape:'html':'UTF-8'} USD</li>
        {if !empty($brand)}<li><strong>Tarjeta:</strong> {$brand|escape:'html':'UTF-8'}</li>{/if}
        {if !empty($card_holder)}<li><strong>Titular:</strong> {$card_holder|escape:'html':'UTF-8'}</li>{/if}
        {if !empty($auth_code)}<li><strong>Código de autorización:</strong> {$auth_code|escape:'html':'UTF-8'}</li>{/if}
        {if !empty($reference)}<li><strong>Referencia:</strong> {$reference|escape:'html':'UTF-8'}</li>{/if}
    </ul>
</section>
{/block}
