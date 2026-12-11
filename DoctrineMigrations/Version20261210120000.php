<?php declare(strict_types=1);

namespace Plugin\Komoju42\DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261210120000 extends AbstractMigration
{
    public function up(Schema $schema) : void
    {
        if (!$schema->hasTable('plg_komoju_payments')) {
            return;
        }
        $table = $schema->getTable('plg_komoju_payments');

        if (!$table->hasColumn('visibility_before_disable')) {
            $table->addColumn('visibility_before_disable', 'boolean', ['notnull' => false, 'default' => null]);
        }
    }

    public function down(Schema $schema) : void
    {
        if (!$schema->hasTable('plg_komoju_payments')) {
            return;
        }
        $table = $schema->getTable('plg_komoju_payments');

        if ($table->hasColumn('visibility_before_disable')) {
            $table->dropColumn('visibility_before_disable');
        }
    }
}
