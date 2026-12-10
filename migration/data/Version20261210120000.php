<?php

namespace Mollie\Payment\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Mollie\Payment\Application\Model\BaseMigration;

class Version20261210120000 extends BaseMigration
{
    /**
     * @param Schema $schema
     */
    public function down(Schema $schema): void
    {
    }

    /**
     * @param Schema $schema
     */
    public function up(Schema $schema): void
    {
        $this->connection->getDatabasePlatform()->registerDoctrineTypeMapping('enum', 'string');

        $this->activateApplePayExpressButton();
    }

    // Migrations can also be executed without shop context (vendor/bin/oe-eshop-db_migrate), so the OXID framework
    // (oxNew, DatabaseProvider, ...) can't be used here, only the Doctrine connection of the migration

    /**
     * The Apple Pay button of the previous versions (settings blMollieApplePayButtonOnBasket/OnDetails) is replaced by
     * the express buttons, which are activated per payment method. Shops that showed the Apple Pay button keep it.
     * The old settings are left in oxconfig, Oxid does not remove settings that are not in metadata.php anymore.
     * They are only deleted when the old module was deactivated before the update.
     *
     * @return void
     */
    protected function activateApplePayExpressButton()
    {
        if ($this->wasApplePayButtonActive() === false) {
            return;
        }

        $sConfig = $this->connection->fetchOne("SELECT CONFIG FROM molliepaymentconfig WHERE OXID = 'mollieapplepay'");
        if ($sConfig === false) {
            $this->addSql("INSERT INTO molliepaymentconfig (OXID, API, CONFIG) VALUES ('mollieapplepay', 'payment', ?)", [json_encode(['express_button' => '1'])]);
            return;
        }

        $aConfig = json_decode($sConfig, true);
        if (isset($aConfig['express_button'])) { // already set in the admin
            return;
        }
        $aConfig['express_button'] = '1';
        $this->addSql("UPDATE molliepaymentconfig SET CONFIG = ? WHERE OXID = 'mollieapplepay'", [json_encode($aConfig)]);
    }

    /**
     * Returns if the old Apple Pay button was active on the basket or details page in one of the shops
     * Oxid 6.0/6.1 stores the values encoded, an encoded "1" is not empty either.
     * Without the old settings (deleted by the deactivation of the old module) the button is assumed to be active,
     * which is the default of the old settings, if the module was installed before (Apple Pay payment method exists).
     *
     * @return bool
     */
    protected function wasApplePayButtonActive()
    {
        $aValues = $this->connection->fetchFirstColumn(
            "SELECT OXVARVALUE FROM oxconfig WHERE OXMODULE = 'module:molliepayment' AND OXVARNAME IN ('blMollieApplePayButtonOnBasket', 'blMollieApplePayButtonOnDetails')"
        );
        if (empty($aValues)) {
            return $this->connection->fetchOne("SELECT 1 FROM oxpayments WHERE OXID = 'mollieapplepay'") !== false;
        }

        foreach ($aValues as $sValue) {
            if (!empty($sValue)) {
                return true;
            }
        }
        return false;
    }
}
