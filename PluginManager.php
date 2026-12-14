<?php

namespace Plugin\Komoju42;

use Doctrine\DBAL\Connection;
use Eccube\Plugin\AbstractPluginManager;
use Psr\Container\ContainerInterface;
use Plugin\Komoju42\Entity\KomojuConfig;
use Plugin\Komoju42\Service\ConfigService;
use Plugin\Komoju42\Service\RepairService;
use Eccube\Common\EccubeConfig;

class PluginManager extends AbstractPluginManager{

    /**
     * Tables this plugin must be able to read/write during enable().
     * Used by the pre-flight check to fail fast with a clear error rather than
     * letting a missing table corrupt EC-CUBE's outer transaction mid-way through.
     */
    const REQUIRED_TABLES = [
        'dtb_payment',
        'dtb_payment_option',
        'dtb_order',
        'dtb_mail_template',
        'plg_komoju_payments',
        'plg_komoju_config',
    ];

    /**
     * プラグインアップデート時の処理
     *
     * @param array              $meta
     * @param ContainerInterface $container
     */
    public function update(array $meta, ContainerInterface $container)
    {
        try{
            $entityManager = $container->get('doctrine')->getManager();
            if(\method_exists($this, 'migration')){
                $this->migration($entityManager->getConnection(), $meta['code']);
            }
        }catch(\Exception $e){
            log_error('KOMOJU plugin update failed: ' . $e->getMessage());
            throw $e;
        }
    }

    public function enable(array $meta, ContainerInterface $container){
        // Pre-flight: fail fast if the environment isn't in the expected shape.
        // This runs before any mutations so a failure here cannot poison
        // EC-CUBE's outer transaction (PluginService::enable wraps this method
        // in beginTransaction()/commit()).
        $this->validateEnvironment($container);

        $this->createConfig($container);
        $this->getConfigService($container)->enablePlugin();

        // NOTE: backup/restore of historical KOMOJU data after an
        // uninstall/reinstall is now an opt-in action triggered from the plugin
        // settings page (see RepairService::repair()). It is intentionally NOT
        // run here:
        //   1. It mutates dtb_order and deletes from dtb_payment, which is too
        //      heavy for the silent plugin-enable path.
        //   2. Any failure inside enable() runs inside EC-CUBE's outer
        //      transaction; on PostgreSQL, a failed query aborts the whole
        //      transaction and breaks the request even with a try/catch.
        //   3. Most enables don't need it. Merchants who do need it will be
        //      pointed at the "支払方法を修復" button on the settings page.
    }

    public function disable(array $meta, ContainerInterface $container){
        $this->getConfigService($container)->disablePlugin();
    }

    public function uninstall(array $meta, ContainerInterface $container){
        $repair = new RepairService(
            $container->get('doctrine.orm.entity_manager'),
            $container->get(EccubeConfig::class)
        );
        $repair->backupBeforeUninstall();
    }

    /**
     * Verify that every table this plugin needs to operate on exists.
     *
     * On PostgreSQL, querying a missing relation aborts the surrounding
     * transaction (SQLSTATE 25P02). Because PluginService::enable() wraps this
     * method in its own transaction, even a caught exception poisons the
     * connection for every later query in the request — including EC-CUBE's
     * own findAllEnabled() in regenerateProxy(). To avoid that, we use
     * Doctrine SchemaManager metadata (information_schema / sqlite_master),
     * which never executes a statement against the missing table.
     *
     * If anything is missing we throw with a Japanese-friendly message; the
     * caller (PluginService) will roll back cleanly and the merchant sees a
     * comprehensible error in the admin UI.
     */
    private function validateEnvironment(ContainerInterface $container){
        $conn = $container->get('doctrine.orm.entity_manager')->getConnection();
        $missing = [];
        foreach(self::REQUIRED_TABLES as $table){
            if(!$this->tableExists($conn, $table)){
                $missing[] = $table;
            }
        }
        if(!empty($missing)){
            throw new \RuntimeException(
                'KOMOJU: required tables are missing — ' . implode(', ', $missing)
                . '. Run schema update before enabling the plugin.'
            );
        }
    }

    private function createConfig(ContainerInterface $container){
        $entityManager = $container->get('doctrine.orm.entity_manager');
        $config = $entityManager->find(KomojuConfig::class, 1);
        if($config){
            return;
        }
        $config = new KomojuConfig();
        $config->setPublishableKey('');
        $config->setSecretKey('');
        $config->setMerchantUuid('');
        $config->setWebhookSecret(bin2hex(random_bytes(32)));
        $config->setOrderNumberFormat(KomojuConfig::DEFAULT_ORDER_NUMBER_FORMAT);

        $entityManager->persist($config);
        $entityManager->flush();
    }

    private function getConfigService(ContainerInterface $container): ConfigService{
        $entityManager = $container->get('doctrine.orm.entity_manager');
        $eccubeConfig = $container->get(EccubeConfig::class);
        return new ConfigService($entityManager, $eccubeConfig);
    }

    /**
     * Check whether a table exists, without executing any statement that would
     * error on the live connection.
     *
     * IMPORTANT: a `SELECT 1 FROM <table>` style probe must NOT be used here.
     * On PostgreSQL, a query against a missing relation aborts the surrounding
     * transaction (SQLSTATE 25P02), and because EC-CUBE's PluginService::enable()
     * runs PluginManager::enable() inside its own outer transaction, our PHP-level
     * try/catch cannot recover that transaction. Every later query — including
     * EC-CUBE's own PluginRepository::findAllEnabled() during regenerateProxy() —
     * would then fail with `current transaction is aborted, commands ignored
     * until end of transaction block` and the user sees "システムエラーが発生しました。".
     *
     * Doctrine's SchemaManager::tablesExist() reads metadata (information_schema /
     * sqlite_master) without ever executing a statement against the missing table,
     * so it is safe inside an outer transaction on PostgreSQL, MySQL and SQLite.
     */
    private function tableExists(Connection $conn, string $tableName): bool{
        try {
            $sm = method_exists($conn, 'createSchemaManager')
                ? $conn->createSchemaManager()
                : $conn->getSchemaManager();
            return $sm->tablesExist([$tableName]);
        } catch (\Exception $e) {
            return false;
        }
    }
}
