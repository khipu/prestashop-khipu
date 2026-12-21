{*
* 2007-2020 PrestaShop
*
* NOTICE OF LICENSE
*
* This source file is subject to the Academic Free License (AFL 3.0)
* that is bundled with this package in the file LICENSE.txt.
* It is also available through the world-wide-web at this URL:
* http://opensource.org/licenses/afl-3.0.php
* If you did not receive a copy of the license and are unable to
* obtain it through the world-wide-web, please send an email
* to license@prestashop.com so we can send you a copy immediately.
*
* DISCLAIMER
*
* Do not edit or add to this file if you wish to upgrade PrestaShop to newer
* versions in the future. If you wish to customize PrestaShop for your
* needs please refer to http://www.prestashop.com for more information.
*
*  @author PrestaShop SA <contact@prestashop.com>
*  @copyright  2007-2020 PrestaShop SA
*  @license    http://opensource.org/licenses/afl-3.0.php  Academic Free License (AFL 3.0)
*  International Registered Trademark & Property of PrestaShop SA
*}

{* Ícono del medio de pago: más grande, y siempre en la misma línea del título (si no cabe, se parte el título). *}
{literal}
<style>
label:has(> img[src*="/khipupayment/views/img/"]) {
    display: flex !important;
    align-items: center;
    text-align: left;
    flex: 1 1 auto;
    min-width: 0;
}
.payment-option:has(> .custom-radio):has(> label > img[src*="/khipupayment/views/img/"]) {
    display: flex;
    align-items: center;
}
.payment-option:has(> label > img[src*="/khipupayment/views/img/"]) > .custom-radio {
    flex: 0 0 auto;
}
label:has(> img[src*="/khipupayment/views/img/"]) > span {
    min-width: 0;
}
label > img[src*="/khipupayment/views/img/"] {
    order: 2;
    flex: 0 0 auto;
    height: 36px !important;
    width: auto !important;
    max-width: none !important;
    margin: 0 0 0 8px;
}
@media (max-width: 575px) {
    label > img[src*="/khipupayment/views/img/"] {
        height: 28px !important;
    }
}
</style>
{/literal}
<div class="alert">
    <p>{$khipu_description|escape:'html':'UTF-8'}</p>
</div>
