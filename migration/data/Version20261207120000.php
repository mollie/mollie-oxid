<?php

namespace Mollie\Payment\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Mollie\Payment\Application\Model\BaseMigration;
use Mollie\Payment\Application\Model\ExpressSession;

class Version20261207120000 extends BaseMigration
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

        $this->createTableIfNotExists($schema, ExpressSession::$sTableName, ExpressSession::getTableCreateQuery());
    }
}
