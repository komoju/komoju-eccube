<?php declare(strict_types=1);

namespace Plugin\Komoju42\DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;
use Eccube\Exception\PluginException;
use Plugin\Komoju42\PluginManager;

final class Version20261213120000 extends AbstractMigration
{
    public function up(Schema $schema): void
    {
        // A cold archive upload can load the old manager before extracting the new files.
        // It registers every default immediately after migration(). Stop it and leave this
        // migration pending for a new request. The old translation catalogue is still active.
        if (method_exists(PluginManager::class, 'registerMethods')) {
            throw new PluginException('KOMOJU: 旧バージョンが読み込まれています。支払方法を保護するため更新を中断しました。プラグイン一覧から同じファイルでもう一度更新してください。');
        }

        // Older MySQL installations recorded the migration but stripped the backslashes
        // in its SQL literals. Bind both names, including for shops with no legacy table.
        $this->addSql('UPDATE dtb_payment SET method_class = ? WHERE method_class = ?', [
            'Plugin\Komoju42\Service\Method\KomojuPayment',
            'Plugin\Komoju42\Service\Method\KomojuMultiPay',
        ]);
    }
}
