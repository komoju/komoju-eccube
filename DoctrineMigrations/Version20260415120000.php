<?php declare(strict_types=1);

namespace Plugin\Komoju42\DoctrineMigrations;

use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;
use Eccube\Exception\PluginException;

final class Version20260415120000 extends AbstractMigration
{
    public function isTransactional(): bool
    {
        // MySQL implicitly commits RENAME and DROP TABLE.
        return !($this->connection->getDatabasePlatform() instanceof AbstractMySQLPlatform);
    }

    public function up(Schema $schema): void
    {
        if (!$schema->hasTable('plg_komoju_multi_pays')) {
            return;
        }

        // A retry may find a partially copied table. Only identical rows can be skipped.
        $columns = 'id, name, sort_no, disp_name, enabled, payment_id';
        $rows = "SELECT $columns FROM plg_komoju_multi_pays";
        if ($schema->hasTable('plg_komoju_payments')) {
            $rows .= " UNION SELECT $columns FROM plg_komoju_payments";
        }
        $ids = $names = $payments = [];
        foreach ($this->connection->fetchAllAssociative(
            "SELECT m.id, m.name, m.payment_id, p.method_class FROM ($rows) m LEFT JOIN dtb_payment p ON p.id = m.payment_id"
        ) as $row) {
            $paymentId = $row['payment_id'];
            if (isset($ids[$row['id']]) || isset($names[$row['name']]) || ($paymentId !== null && isset($payments[$paymentId]))) {
                throw new PluginException('KOMOJU: conflicting payment mappings. Resolve the conflict before upgrading.');
            }
            $ids[$row['id']] = $names[$row['name']] = true;
            if ($paymentId !== null) {
                if (!in_array($row['method_class'], ['Plugin\Komoju42\Service\Method\KomojuMultiPay', 'Plugin\Komoju42\Service\Method\KomojuPayment'], true)) {
                    throw new PluginException('KOMOJU: invalid payment reference: ' . $paymentId);
                }
                $payments[$paymentId] = true;
            }
        }

        // EC-CUBE may have run SchemaTool with cached 1.2 metadata. Rename in place
        // rather than assuming a new table exists. The snapshot column is added later.
        if (!$schema->hasTable('plg_komoju_payments')) {
            $this->addSql('ALTER TABLE plg_komoju_multi_pays RENAME TO plg_komoju_payments');
            return;
        }
        $this->addSql(
            "INSERT INTO plg_komoju_payments ($columns) SELECT $columns FROM plg_komoju_multi_pays src "
            . 'WHERE NOT EXISTS (SELECT 1 FROM plg_komoju_payments dst WHERE dst.id = src.id)'
        );
        $this->addSql('DROP TABLE plg_komoju_multi_pays');
    }
}
