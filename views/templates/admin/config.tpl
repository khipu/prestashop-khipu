{*
* NOTICE OF LICENSE
*
* This source file is subject to the Open Software License (OSL 3.0)
* that is bundled with this package in the file LICENSE.txt.
* It is also available through the world-wide-web at this URL:
* http://opensource.org/licenses/osl-3.0.php
* If you did not receive a copy of the license and are unable to
* obtain it through the world-wide-web, please send an email
* to license@prestashop.com so we can send you a copy immediately.
*
*  @author    khipu<support@khipu.com>
*  @copyright 2007-2020 khipu SpA
*  @license   http://opensource.org/licenses/osl-3.0.php  Open Software License (OSL 3.0)
*  International Registered Trademark & Property of PrestaShop SA
*}

<div class="container">
    <div class="row">
        <img src="{$img_header|escape:'htmlall':'UTF-8'}"/>

        <h2>{l s='Solución de pagos khipu' mod='khipupayment'}</h2>
    </div>

    <div class="panel panel-info">
        <div class="panel-heading" style="margin: -20px -20px 0px -20px;">
            <i class="fa fa-info-circle"></i> Información del Módulo
        </div>
        <div class="panel-body">
            <div class="row">
                <label class="col-3 col-form-label"><strong>Module version</strong>: {$version|escape:'htmlall':'UTF-8'}
                </label>
            </div>
            <div class="row">
                <label class="col-3 col-form-label"><strong>API
                        version</strong>: {$api_version|escape:'htmlall':'UTF-8'}</label>
            </div>
        </div>
    </div>
    <div class="panel panel-info ">
        <div class="panel-heading" style="margin: -20px -20px 0px -20px;">
            <i class="fa fa-cogs fa-2x" aria-hidden="true"> </i> {l s='Configuración Básica' mod='khipupayment'}
        </div>
        <div class="panel-body">
            {* Solo después de guardar con otra API Key u otro ID de cobrador. Las credenciales se guardan igual. *}
            {if $credentials_check == 'ok'}
                <div class="alert alert-success">{l s='Khipu aceptó la API Key y el ID de cobrador. La llave secreta no se puede verificar aquí: se comprueba con la primera notificación de pago.' mod='khipupayment'}</div>
            {elseif $credentials_check == 'rejected'}
                <div class="alert alert-danger">{l s='Khipu rechazó la API Key o el ID de cobrador. Se guardaron igual, pero con ellos no se pueden crear cobros: revísalos en tu cuenta Khipu, en Opciones de la cuenta → Para integrar Khipu a tu sitio web.' mod='khipupayment'}</div>
            {elseif $credentials_check == 'unreachable'}
                <div class="alert alert-warning">{l s='Las credenciales se guardaron, pero no se pudieron verificar porque Khipu no respondió. Si en unos minutos no aparecen los medios de pago de tu cuenta, revísalas.' mod='khipupayment'}</div>
            {/if}
            <style>
                /* Interruptor de dos extremos: a la izquierda Embebido (marcado), a la derecha Redireccion. */
                .khipu-config input.khipu-toggle { -webkit-appearance: none; appearance: none; position: relative; box-sizing: border-box; width: 176px; height: 34px; margin: 0; padding: 0; border: 0; border-radius: 17px; background: #e2e2e2; box-shadow: none; vertical-align: middle; cursor: pointer; font: 600 12px/34px sans-serif; }
                .khipu-config input.khipu-toggle::before { content: "Redirección"; position: absolute; top: 3px; left: 3px; width: 84px; height: 28px; margin: 0; border-radius: 14px; background: #8347AD; color: #fff; text-align: center; font: 600 12px/28px sans-serif; transform: translateX(86px); transition: transform .2s; }
                .khipu-config input.khipu-toggle::after { content: "Embebido"; position: absolute; top: 0; left: 0; width: 88px; height: 34px; color: #666; text-align: center; font: 600 12px/34px sans-serif; }
                .khipu-config input.khipu-toggle:checked::before { content: "Embebido"; transform: translateX(0); }
                .khipu-config input.khipu-toggle:checked::after { content: "Redirección"; left: auto; right: 0; }
                .khipu-config input.khipu-toggle:disabled { opacity: .55; cursor: not-allowed; }
                .khipu-config input.khipu-toggle:focus { outline: 2px solid #3CB4E5; outline-offset: 2px; box-shadow: none; }
                /* Activo y Modo toman solo el ancho de su contenido: el resto queda para Nombre y Descripción. */
                .khipu-config table.khipu-methods th:nth-child(2), .khipu-config table.khipu-methods td:nth-child(2),
                .khipu-config table.khipu-methods th:nth-child(5), .khipu-config table.khipu-methods td:nth-child(5) { width: 1%; white-space: nowrap; }
                .khipu-config table.khipu-methods th:nth-child(1), .khipu-config table.khipu-methods td:nth-child(1) { width: 120px; }
                .khipu-config table.khipu-methods input.form-control { padding-left: 8px; padding-right: 8px; }
                .khipu-config .khipu-help { display: inline-block; box-sizing: border-box; width: 16px; height: 16px; margin-left: 4px; border-radius: 50%; background: #6c868e; color: #fff; text-align: center; font: 700 11px/16px sans-serif; vertical-align: middle; cursor: help; }
            </style>
            <form action="{$post_url|escape:'htmlall':'UTF-8'}" method="post" class="form-horizontal khipu-config">
                <fieldset class="form-group">
                    <div class="form-group row">
                        <label for="apiKey" class="col-sm-3 col-form-label">{l s='API Key' mod='khipupayment'}
                            {capture assign='khipu_tip'}{l s='La API Key con que el módulo llama a la API de Khipu (crear cobros, consultar tus medios de pago). Se obtiene en https://khipu.com/merchant/profile' mod='khipupayment'}{/capture}
                            <span class="khipu-help label-tooltip" data-toggle="tooltip" title="{$khipu_tip|escape:'html':'UTF-8'}">?</span>
                        </label>
                        <div class="col-sm-9">
                            <input type="password" name="apiKey" class="form-control" id="apiKey"
                                   autocomplete="new-password" spellcheck="false"
                                   value="{$data_apikey_display|escape:'htmlall':'UTF-8'}"/>
                            <small class="form-text text-muted help-block">{l s='Para llamar a la API de Khipu. No es la Llave secreta.' mod='khipupayment'}</small>
                        </div>
                    </div>
                    <div class="form-group row">
                        <label for="merchantID" class="col-sm-3 col-form-label">{l s='ID Cobrador' mod='khipupayment'}
                            {capture assign='khipu_tip'}{l s='Ingrese su ID de cobrador. Se obtiene en https://khipu.com/merchant/profile' mod='khipupayment'}{/capture}
                            <span class="khipu-help label-tooltip" data-toggle="tooltip" title="{$khipu_tip|escape:'html':'UTF-8'}">?</span>
                        </label>
                        <div class="col-sm-9">
                            <input type="text" id="merchantID" class="form-control" name="merchantID"
                                   value="{$data_merchantid|escape:'htmlall':'UTF-8'}"/>
                        </div>
                    </div>
                    <div class="form-group row">
                        <label for="secretCode"
                               class="col-sm-3 col-form-label">{l s='Llave secreta' mod='khipupayment'}
                            {capture assign='khipu_tip'}{l s='La Llave de tu cuenta de cobrador: con ella Khipu firma las notificaciones de pago que envía a tu tienda. Se obtiene en https://khipu.com/merchant/profile' mod='khipupayment'}{/capture}
                            <span class="khipu-help label-tooltip" data-toggle="tooltip" title="{$khipu_tip|escape:'html':'UTF-8'}">?</span>
                        </label>
                        <div class="col-sm-9">
                            <input type="password" name="secretCode" class="form-control" id="secretCode"
                                   autocomplete="new-password" spellcheck="false"
                                   value="{$data_secretcode_display|escape:'htmlall':'UTF-8'}"/>
                            <small class="form-text text-muted help-block">{l s='Firma las notificaciones de pago. No es la API Key.' mod='khipupayment'}</small>
                        </div>
                    </div>

                    <div class="form-group row">
                        <label for="minutesTimeout"
                               class="col-sm-3 col-form-label">{l s='Minutos para realizar el pago (pasado este tiempo la orden se cancela y se recupera el stock)' mod='khipupayment'}
                            {capture assign='khipu_tip'}{l s='Si el comprador no paga en este plazo, la orden se cancela y se recupera el stock.' mod='khipupayment'}{/capture}
                            <span class="khipu-help label-tooltip" data-toggle="tooltip" title="{$khipu_tip|escape:'html':'UTF-8'}">?</span>
                        </label>
                        <div class="col-sm-9">
                            <input type="number" id="minutesTimeout" class="form-control" name="minutesTimeout"
                                   value="{$data_minutesTimeout|escape:'htmlall':'UTF-8'}"/>
                        </div>
                    </div>

                    <div class="form-group row">
                        <label class="col-sm-3 col-form-label">{l s='Medios de pago' mod='khipupayment'}
                            {capture assign='khipu_tip'}{l s='Cada medio activo aparece como una opción en el checkout, con su nombre y su descripción.' mod='khipupayment'}{/capture}
                            <span class="khipu-help label-tooltip" data-toggle="tooltip" title="{$khipu_tip|escape:'html':'UTF-8'}">?</span>
                        </label>
                        <div class="col-sm-9">
                            {if $account_methods|@count > 0}
                                {if $methods_has_new}
                                    <div class="alert alert-info">{l s='Khipu habilitó medios de pago nuevos en tu cuenta. No se muestran en el checkout hasta que los actives aquí y guardes.' mod='khipupayment'}</div>
                                {/if}
                                <input type="hidden" name="methods_present" value="1"/>
                                <table class="table khipu-methods">
                                    <thead>
                                        <tr>
                                            <th>{l s='Medio' mod='khipupayment'}</th>
                                            <th>{l s='Activo' mod='khipupayment'}</th>
                                            <th>{l s='Nombre en el checkout' mod='khipupayment'}</th>
                                            <th>{l s='Descripción' mod='khipupayment'}</th>
                                            <th>{l s='Modo' mod='khipupayment'}</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                    {foreach from=$account_methods item=method}
                                        {assign var='khipu_field' value="methods[`$method.id`]"}
                                        <tr data-khipu-row="{$method.id|escape:'html':'UTF-8'}">
                                            <td>
                                                <input type="hidden" name="shownMethods[]" value="{$method.id|escape:'html':'UTF-8'}"/>
                                                {$method.label|escape:'html':'UTF-8'}
                                                {if $method.is_new}
                                                    <br/><span class="label label-warning">{l s='Nuevo, sin habilitar' mod='khipupayment'}</span>
                                                {/if}
                                                {if !$method.in_checkout}
                                                    <br/><span class="help-block">{l s='Este módulo todavía no ofrece este medio en el checkout.' mod='khipupayment'}</span>
                                                {/if}
                                            </td>
                                            <td>
                                                {* El hidden "0" va antes de la casilla: desmarcada, no viaja y queda el "0". *}
                                                <input type="hidden" name="{$khipu_field|escape:'html':'UTF-8'}[active]" value="0"/>
                                                <input type="checkbox" class="khipu-active" name="{$khipu_field|escape:'html':'UTF-8'}[active]" value="1"
                                                       aria-label="{l s='Activo' mod='khipupayment'}"
                                                       {if $method.active}checked="checked"{/if}/>
                                            </td>
                                            <td>
                                                <input type="text" class="form-control khipu-row-field" maxlength="{$title_max|intval}"
                                                       name="{$khipu_field|escape:'html':'UTF-8'}[title]"
                                                       value="{$method.title|escape:'html':'UTF-8'}"
                                                       {if !$method.active}disabled="disabled"{/if}/>
                                            </td>
                                            <td>
                                                <input type="text" class="form-control khipu-row-field" maxlength="{$description_max|intval}"
                                                       name="{$khipu_field|escape:'html':'UTF-8'}[description]"
                                                       value="{$method.description|escape:'html':'UTF-8'}"
                                                       {if !$method.active}disabled="disabled"{/if}/>
                                            </td>
                                            <td>
                                                {if $method.supports_embedded}
                                                    {* Mismo truco: "redirect" si la casilla (Embebido) va desmarcada. *}
                                                    <input type="hidden" class="khipu-row-field" name="{$khipu_field|escape:'html':'UTF-8'}[mode]" value="redirect"
                                                           {if !$method.active}disabled="disabled"{/if}/>
                                                    {capture assign='khipu_aria'}{l s='Modo de pago: a la izquierda Embebido, a la derecha Redirección' mod='khipupayment'}{/capture}
                                                    <input type="checkbox" class="khipu-toggle khipu-row-field" value="embedded"
                                                           name="{$khipu_field|escape:'html':'UTF-8'}[mode]"
                                                           aria-label="{$khipu_aria|escape:'html':'UTF-8'}"
                                                           {if $method.embedded}checked="checked"{/if}
                                                           {if !$method.active}disabled="disabled"{/if}/>
                                                {else}
                                                    {l s='Siempre redirige' mod='khipupayment'}
                                                {/if}
                                            </td>
                                        </tr>
                                    {/foreach}
                                    </tbody>
                                </table>
                                <p class="help-block">{l s='Embebido abre Khipu dentro de tu tienda, sin salir del checkout. En redirección el comprador paga en el sitio de Khipu. Embebido no funciona para «Transferencia normal»: ese medio de pago siempre va por redirección.' mod='khipupayment'}</p>
                                <p class="help-block">{l s='Una fila apagada conserva su nombre, su descripción y su modo.' mod='khipupayment'}</p>
                                <script>
                                    {* Una fila apagada no manda sus campos: el servidor conserva lo guardado. *}
                                    document.querySelectorAll('.khipu-methods .khipu-active').forEach(function (box) {
                                        box.addEventListener('change', function () {
                                            box.closest('tr').querySelectorAll('.khipu-row-field').forEach(function (field) {
                                                field.disabled = !box.checked;
                                            });
                                        });
                                    });
                                </script>
                            {elseif !$data_apikey_set || !$data_merchantid}
                                <p class="help-block">{l s='Ingresa tus credenciales y aprieta «Guardar» para traer los medios de pago de tu cuenta Khipu.' mod='khipupayment'}</p>
                            {elseif $account_methods_error}
                                <p class="help-block">{l s='No se pudieron consultar los medios de pago de tu cuenta. Se conserva la configuración guardada.' mod='khipupayment'}</p>
                            {else}
                                <p class="help-block">{l s='Tu cuenta no tiene medios de pago habilitados en Khipu.' mod='khipupayment'}</p>
                            {/if}
                        </div>
                    </div>

                    <input type="submit" name="khipu_updateSettings" class="btn btn-primary"
                           value="{l s='Guardar' mod='khipupayment'}"/>
                </fieldset>
            </form>
        </div>
    </div>

    <div class="panel panel-info">
        <div class="panel-heading" style="margin: -20px -20px 0px -20px;">
            <i class="fa fa-undo" aria-hidden="true"></i> {l s='Billetera de reversas' mod='khipupayment'}
        </div>
        <div class="panel-body">
            {if !$wallet.configured}
                <div class="alert alert-info">
                    {l s='Complete los datos para poder visualizar la billetera.' mod='khipupayment'}
                </div>
            {elseif !$wallet.enabled}
                <div class="alert alert-info">
                    {l s='La billetera de reversas no está habilitada en tu cuenta Khipu. Solicítala a soporte@khipu.com.' mod='khipupayment'}
                </div>
            {elseif !$wallet.reachable}
                <div class="alert alert-warning">
                    {l s='No se pudo consultar el saldo de la billetera de reversas.' mod='khipupayment'}
                </div>
            {else}
                <p>
                    <strong>{l s='Saldo' mod='khipupayment'}:</strong>
                    {if $wallet_balance_display}{$wallet_balance_display|escape:'html':'UTF-8'}{else}—{/if}
                    {if $wallet.add_funds_url}
                        &nbsp;&mdash;&nbsp;<a href="{$wallet.add_funds_url|escape:'html':'UTF-8'}" target="_blank" rel="noopener">
                            {l s='Recargar' mod='khipupayment'}
                        </a>
                    {/if}
                </p>
            {/if}

            {if $wallet.configured && $wallet.enabled}
                <form action="{$post_url|escape:'htmlall':'UTF-8'}" method="post" class="form-horizontal">
                    <div class="form-group row">
                        <label for="refundOrderState" class="col-sm-3 col-form-label">
                            {l s='Estado del pedido tras reversar' mod='khipupayment'}
                        </label>
                        <div class="col-sm-9">
                            <select name="refundOrderState" id="refundOrderState" class="form-control">
                                <option value="refund" {if $data_refundOrderState == 'refund'}selected="selected"{/if}>
                                    {l s='Registrar vale y marcar Reembolsado al agotar el saldo' mod='khipupayment'}
                                </option>
                                <option value="" {if $data_refundOrderState != 'refund'}selected="selected"{/if}>
                                    {l s='— No cambiar —' mod='khipupayment'}
                                </option>
                            </select>
                            <p class="help-block">
                                {l s='Toda reversa se concreta en el ciclo diario de Khipu. Si eliges registrar el vale, la contabilidad reflejará la reversa al solicitarla, no al concretarse.' mod='khipupayment'}
                                {l s='Además, al agotarse el saldo reversable el pedido pasa a «Reembolsado», y ese estado envía un correo al cliente si lo tienes configurado así en Estados de pedido.' mod='khipupayment'}
                            </p>
                        </div>
                    </div>
                    <input type="submit" name="khipu_updateSettings" class="btn btn-primary"
                           value="{l s='Guardar' mod='khipupayment'}" />
                </form>
            {/if}
        </div>
    </div>
</div>