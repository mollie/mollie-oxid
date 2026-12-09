<?php

namespace Mollie\Payment\Application\Model\Request;

use Mollie\Api\Exceptions\ApiException;
use Mollie\Payment\Application\Helper\Express;
use Mollie\Payment\Application\Helper\Payment as PaymentHelper;
use Mollie\Payment\Application\Model\ExpressSession as ExpressSessionModel;
use Mollie\Payment\Application\Model\RequestLog;
use OxidEsales\Eshop\Application\Model\Article;
use OxidEsales\Eshop\Application\Model\Basket;
use OxidEsales\Eshop\Application\Model\DeliverySet;
use OxidEsales\Eshop\Core\Registry;

/**
 * Builds and sends the request for a Mollie checkout session (Sessions API) for the express component
 */
class ExpressSession extends Base
{
    /**
     * Returns the URL of the express controller for the given function
     *
     * @param  string $sFnc
     * @param  ExpressSessionModel $oExpressSession
     * @return string
     */
    protected function getExpressUrl($sFnc, ExpressSessionModel $oExpressSession)
    {
        return Registry::getConfig()->getSslShopUrl().'index.php?cl=mollieExpress&fnc='.$sFnc.'&ref='.$oExpressSession->getReference();
    }

    /**
     * Returns the description of the session, which is also used for the payment
     *
     * @return string
     */
    protected function getDescription()
    {
        return sprintf(
            Registry::getLang()->translateString('MOLLIE_EXPRESS_PAYMENT_DESCRIPTION'),
            Registry::getConfig()->getActiveShop()->oxshops__oxname->value
        );
    }

    /**
     * Returns the vat rate in the format Mollie expects
     *
     * @param  double $dVatRate
     * @return string
     */
    protected function formatVatRate($dVatRate)
    {
        return $this->formatPrice(round($dVatRate, 2));
    }

    /**
     * Returns a line array
     *
     * @param  string $sDescription
     * @param  string $sSku
     * @param  string $sType
     * @param  int    $iQuantity
     * @param  double $dUnitPrice
     * @param  double $dTotalPrice
     * @param  double $dVatRate
     * @param  string $sCurrency
     * @return array
     */
    protected function getLine($sDescription, $sSku, $sType, $iQuantity, $dUnitPrice, $dTotalPrice, $dVatRate, $sCurrency)
    {
        $aLine = [
            'description' => $sDescription,
            'sku' => substr((string)$sSku, 0, 64),
            'type' => $sType,
            'quantity' => $iQuantity,
            'unitPrice' => $this->getAmountArray($dUnitPrice, $sCurrency),
            'totalAmount' => $this->getAmountArray($dTotalPrice, $sCurrency),
            'vatRate' => $this->formatVatRate($dVatRate),
            'vatAmount' => $this->getAmountArray($this->getVatValueManual($dTotalPrice, round($dVatRate, 2)), $sCurrency),
        ];

        // Mollie expects totalAmount = unitPrice * quantity - discountAmount
        $dDiscount = bcsub(bcmul($this->formatPrice($dUnitPrice), $iQuantity, 2), $this->formatPrice($dTotalPrice), 2);
        if ($dDiscount > 0) {
            $aLine['discountAmount'] = $this->getAmountArray($dDiscount, $sCurrency);
        }
        return $aLine;
    }

    /**
     * Returns the link of the article without session parameters
     * The shop adds the session id to links as long as the customer has no session cookie, i.e. on the first page view
     *
     * @param  Article $oArticle
     * @return string
     */
    protected function getProductUrl(Article $oArticle)
    {
        $sUrl = Registry::getUtilsUrl()->cleanUrl($oArticle->getLink(), ['force_sid', 'sid']);
        return rtrim(str_replace('&amp;', '&', $sUrl), '&?');
    }

    /**
     * Returns the line with the delivery costs of the basket
     * Only used without the beta feature for shipping options, otherwise Mollie adds the delivery set chosen in the wallet.
     * The delivery set id is given as sku, so that the order is created with the same delivery set.
     *
     * @param  Basket $oBasket
     * @param  string $sCurrency
     * @return array|false
     */
    protected function getShippingLine(Basket $oBasket, $sCurrency)
    {
        $oDeliveryCost = $oBasket->getCosts('oxdelivery');
        if (!$oDeliveryCost || $oDeliveryCost->getBruttoPrice() == 0) {
            return false;
        }

        $sShippingSetId = $oBasket->getShippingId();
        $oDeliverySet = oxNew(DeliverySet::class);
        $oDeliverySet->load($sShippingSetId);

        return $this->getLine(
            $oDeliverySet->oxdeliveryset__oxtitle->rawValue,
            $sShippingSetId,
            'shipping_fee',
            1,
            $oDeliveryCost->getBruttoPrice(),
            $oDeliveryCost->getBruttoPrice(),
            $oDeliveryCost->getVat(),
            $sCurrency
        );
    }

    /**
     * Returns the lines of the basket articles
     *
     * @param  Basket $oBasket
     * @param  string $sCurrency
     * @return array
     */
    protected function getArticleLines(Basket $oBasket, $sCurrency)
    {
        $aLines = [];
        foreach ($oBasket->getContents() as $oBasketItem) {
            $oArticle = $oBasketItem->getArticle();
            $oPrice = $oBasketItem->getPrice();

            $dAmount = $oBasketItem->getAmount();
            $iQuantity = (int)$dAmount;
            $dUnitPrice = $oBasketItem->getUnitPrice()->getBruttoPrice();
            $sDescription = $oBasketItem->getTitle();
            if ($iQuantity != $dAmount || $iQuantity < 1 || bcmul($this->formatPrice($dUnitPrice), $iQuantity, 2) < $this->formatPrice($oPrice->getBruttoPrice())) {
                // Mollie only accepts whole numbers as quantity
                $sDescription = $dAmount.' x '.$sDescription;
                $iQuantity = 1;
                $dUnitPrice = $oPrice->getBruttoPrice();
            }

            $aLine = $this->getLine(
                $sDescription,
                $oArticle->oxarticles__oxartnum->value,
                $oArticle->isDownloadable() ? 'digital' : 'physical',
                $iQuantity,
                $dUnitPrice,
                $oPrice->getBruttoPrice(),
                $oPrice->getVat(),
                $sCurrency
            );
            $aLine['productUrl'] = $this->getProductUrl($oArticle);
            $aLines[] = $aLine;
        }
        return $aLines;
    }

    /**
     * Returns the lines for basket discounts, vouchers, wrapping and gift card
     *
     * @param  Basket $oBasket
     * @param  string $sCurrency
     * @return array
     */
    protected function getAdditionalLines(Basket $oBasket, $sCurrency)
    {
        $aLines = [];
        $dMainVatRate = (float)$oBasket->getAdditionalServicesVatPercent();

        $oDiscount = $oBasket->getTotalDiscount();
        if ($oDiscount && $oDiscount->getBruttoPrice() != 0) {
            $dDiscount = $oDiscount->getBruttoPrice() * -1;
            $aLines[] = $this->getLine(Registry::getLang()->translateString('MOLLIE_DISCOUNT'), 'discount', 'discount', 1, $dDiscount, $dDiscount, $dMainVatRate, $sCurrency);
        }

        $oVoucherDiscount = $oBasket->getVoucherDiscount();
        if ($oVoucherDiscount && $oVoucherDiscount->getBruttoPrice() != 0) {
            $dVoucherDiscount = $oVoucherDiscount->getBruttoPrice() * -1;
            $aLines[] = $this->getLine(Registry::getLang()->translateString('MOLLIE_VOUCHER'), 'voucher', 'discount', 1, $dVoucherDiscount, $dVoucherDiscount, $dMainVatRate, $sCurrency);
        }

        $oWrappingCost = $oBasket->getCosts('oxwrapping');
        if ($oWrappingCost && $oWrappingCost->getBruttoPrice() != 0) {
            $aLines[] = $this->getLine(Registry::getLang()->translateString('MOLLIE_WRAPPING'), 'wrapping', 'surcharge', 1, $oWrappingCost->getBruttoPrice(), $oWrappingCost->getBruttoPrice(), $oWrappingCost->getVat(), $sCurrency);
        }

        $oGiftCardCost = $oBasket->getCosts('oxgiftcard');
        if ($oGiftCardCost && $oGiftCardCost->getBruttoPrice() != 0) {
            $aLines[] = $this->getLine(Registry::getLang()->translateString('MOLLIE_GIFTCARD'), 'giftcard', 'surcharge', 1, $oGiftCardCost->getBruttoPrice(), $oGiftCardCost->getBruttoPrice(), $oGiftCardCost->getVat(), $sCurrency);
        }

        return $aLines;
    }

    /**
     * Returns the lines of the session
     * Delivery costs are not part of the lines, Mollie adds them from the selected shipping option
     *
     * @param  Basket $oBasket
     * @param  double $dAmount
     * @return array
     */
    public function getBasketLines(Basket $oBasket, $dAmount)
    {
        $sCurrency = $oBasket->getBasketCurrency()->name;

        $aLines = array_merge($this->getArticleLines($oBasket, $sCurrency), $this->getAdditionalLines($oBasket, $sCurrency));
        if (Express::getInstance()->isWithoutBetaFeatures() === true) {
            $aShippingLine = $this->getShippingLine($oBasket, $sCurrency);
            if ($aShippingLine !== false) {
                $aLines[] = $aShippingLine;
            }
        }

        $dLineSum = 0;
        foreach ($aLines as $aLine) {
            $dLineSum = bcadd($dLineSum, $aLine['totalAmount']['value'], 2);
        }

        // Differences can occur through rounding or in netto mode, the sum of the lines has to match the amount
        $dMismatch = bcsub($this->formatPrice($dAmount), $dLineSum, 2);
        if ($dMismatch != 0) {
            $aLines[] = $this->getLine(
                Registry::getLang()->translateString('MOLLIE_ROUNDINGCORRECTION'),
                'adjustment',
                $dMismatch < 0 ? 'discount' : 'surcharge',
                1,
                $dMismatch,
                $dMismatch,
                (float)$oBasket->getAdditionalServicesVatPercent(),
                $sCurrency
            );
        }
        return $aLines;
    }

    /**
     * Returns the parameters for the session request
     *
     * @param  Basket $oBasket
     * @param  ExpressSessionModel $oExpressSession
     * @param  double $dAmount
     * @return array
     */
    public function getSessionParameters(Basket $oBasket, ExpressSessionModel $oExpressSession, $dAmount)
    {
        $aParams = [
            'amount' => $this->getAmountArray($dAmount, $oBasket->getBasketCurrency()->name),
            'description' => $this->getDescription(),
            'lines' => $this->getBasketLines($oBasket, $dAmount),
            'redirectUrl' => $this->getExpressUrl('handleReturn', $oExpressSession),
            'payment' => [
                'webhookUrl' => $this->getWebhookUrl(),
            ],
            'metadata' => [
                'express_ref' => $oExpressSession->getReference(),
                'store_id' => $oExpressSession->mollieexpresssession__oxshopid->value,
            ],
        ];

        if (Express::getInstance()->isWithoutBetaFeatures() === false) {
            $aParams['requiredCustomerDetails'] = ['email', 'billing-address', 'shipping-address'];
            $aParams['shipping'] = [
                'callbackUrl' => $this->getExpressUrl('shippingCallback', $oExpressSession),
            ];
        }
        return $aParams;
    }

    /**
     * Creates the session at Mollie
     *
     * @param  Basket $oBasket
     * @param  ExpressSessionModel $oExpressSession
     * @param  double $dAmount
     * @return \Mollie\Api\Resources\Session
     * @throws ApiException
     */
    public function createSession(Basket $oBasket, ExpressSessionModel $oExpressSession, $dAmount)
    {
        $aParams = $this->getSessionParameters($oBasket, $oExpressSession, $dAmount);
        $sShopId = $oExpressSession->mollieexpresssession__oxshopid->value;

        $oRequestLog = oxNew(RequestLog::class);
        try {
            $oResponse = PaymentHelper::getInstance()->loadMollieApi()->sessions->create($aParams);
            $oRequestLog->logRequest($aParams, $oResponse, '', $sShopId);
        } catch (ApiException $exc) {
            $oRequestLog->logExceptionResponse($aParams, $exc->getCode(), $exc->getMessage(), 'session', '', $sShopId);
            throw $exc;
        }
        return $oResponse;
    }
}
