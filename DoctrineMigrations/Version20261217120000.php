<?php declare(strict_types=1);

namespace Plugin\Komoju42\DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261217120000 extends AbstractMigration
{
    private const COLUMNS = ['reconcile_cursor', 'reconcile_upper_id'];

    public function up(Schema $schema): void
    {
        if (!$schema->hasTable('plg_komoju_config')) {
            return;
        }
        $table = $schema->getTable('plg_komoju_config');
        foreach (self::COLUMNS as $column) {
            if (!$table->hasColumn($column)) {
                $table->addColumn($column, 'integer', ['unsigned' => true, 'default' => 0]);
            }
        }
    }

    public function down(Schema $schema): void
    {
        if (!$schema->hasTable('plg_komoju_config')) {
            return;
        }
        $table = $schema->getTable('plg_komoju_config');
        foreach (self::COLUMNS as $column) {
            if ($table->hasColumn($column)) {
                $table->dropColumn($column);
            }
        }
    }
}
