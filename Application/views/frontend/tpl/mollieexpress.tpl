[{if $oViewConf->mollieCanShowExpressButtons($_mollie_page, $_mollie_amount)}]
    [{oxscript include=$oViewConf->mollieGetModuleFileUrl('out/src/js/mollie-express.js')}]
    [{* oxstyle does not work here: the buttons are included with oxid_include_dynamic after the styles of the page head were rendered *}]
    <link rel="stylesheet" href="[{$oViewConf->mollieGetModuleFileUrl('out/src/css/mollie.css')}]">

    <div class="mollie-express mollie-express-[{$_mollie_page}]"
         data-mollie-express="[{$_mollie_page}]"
         [{if $_mollie_page == "minibasket"}]data-start-when-visible="1"[{/if}]
         data-shop-url="[{$oViewConf->mollieGetShopUrl()|escape}]"
         data-stoken="[{$oViewConf->getSessionChallengeToken()}]"
         data-error-message="[{"MOLLIE_ERROR_SOMETHING_WENT_WRONG"|oxmultilangassign|escape}]"
         data-selection-changed-message="[{"MOLLIE_EXPRESS_SELECTION_CHANGED"|oxmultilangassign|escape}]"
         style="display: none;">
        <div class="mollie-express-buttons" id="mollieExpress[{$_mollie_position}]"></div>
        <div class="mollie-express-error alert alert-danger" style="display: none;"></div>
        [{assign var="sMollieExpressTermsHint" value=$oViewConf->mollieGetExpressTermsHint()}]
        [{if $sMollieExpressTermsHint}]
            <div class="mollie-express-hint">[{$sMollieExpressTermsHint}]</div>
        [{/if}]
    </div>
    [{oxscript add="if (typeof mollieExpressInit === 'function') { mollieExpressInit(); }"}]
[{/if}]
