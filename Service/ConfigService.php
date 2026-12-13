<?php

namespace Plugin\Komoju42\Service;

use Doctrine\ORM\EntityManagerInterface;
use Eccube\Repository\PaymentRepository;
use Eccube\Entity\Payment;
use Eccube\Entity\MailTemplate;
use Eccube\Entity\PaymentOption;
use Eccube\Common\EccubeConfig;
use Plugin\Komoju42\Entity\KomojuPay;
use Plugin\Komoju42\Entity\KomojuConfig;
use Plugin\Komoju42\Entity\KomojuLog;
use Plugin\Komoju42\Service\Method\KomojuPayment;
use Plugin\Komoju42\Exception\PaymentAvailabilityException;
use Plugin\Komoju42\Service\KomojuClientFactory;

class ConfigService{
    protected $eccubeConfig;
    protected $entityManager;
    protected $client_factory;

    const MAIL_TEMPLATE_REFUND_REDIRECT = "KOMOJU Refund Notification";

    public function __construct(EntityManagerInterface $entityManager, EccubeConfig $eccubeConfig, ?KomojuClientFactory $clientFactory = null){
        $this->entityManager = $entityManager;
        $this->eccubeConfig = $eccubeConfig;
        $this->client_factory = $clientFactory ?: new KomojuClientFactory();
    }

    public function enablePlugin(){
        $this->insertMailTemplate();
        foreach($this->entityManager->getRepository(KomojuPay::class)->findBy([]) as $pay){
            $visible = $pay->getVisibilityBeforeDisable();
            if($visible === null){
                continue;
            }
            $Payment = $pay->getPayment();
            if($Payment && $Payment->getMethodClass() === KomojuPayment::class){
                $Payment->setVisible($visible);
                $this->entityManager->persist($Payment);
            }
            $pay->setVisibilityBeforeDisable(null);
            $this->entityManager->persist($pay);
        }
        $this->entityManager->flush();
    }

    public function disablePlugin(){
        // Snapshot only the payments we are about to hide, including false values.
        $paymentRepository = $this->entityManager->getRepository(Payment::class);
        $payments = $paymentRepository->findBy(['method_class' => KomojuPayment::class]);
        $visibility = [];
        foreach($payments as $Payment){
            $visibility[$Payment->getId()] = $Payment->isVisible();
        }
        foreach($this->entityManager->getRepository(KomojuPay::class)->findBy([]) as $pay){
            $id = $pay->getPaymentId();
            if(isset($visibility[$id]) && $pay->getVisibilityBeforeDisable() === null){
                $pay->setVisibilityBeforeDisable($visibility[$id]);
                $this->entityManager->persist($pay);
            }
        }
        foreach($payments as $Payment){
            $Payment->setVisible(false);
            $this->entityManager->persist($Payment);
        }
        $this->entityManager->flush();
    }

    public function saveConfig($config_data): bool{
        $config_repo = $this->entityManager->getRepository(KomojuConfig::class);
        $config = $config_repo->get();
        if(empty($config)){
            $config = new KomojuConfig;
        }
        $config->setPublishableKey($config_data['publishable_key']);
        $config->setSecretKey($config_data['secret_key']);
        $config->setMerchantUuid($config_data['merchant_uuid']);
        $config->setWebhookSecret($config_data['webhook_secret']);
        $config->setCaptureOn( isset($config_data['capture_on']) ? $config_data['capture_on'] : true);
        $config->setLogRetentionDays(isset($config_data['log_retention_days']) ? $config_data['log_retention_days'] : null);

        $newLoggingEnabled = isset($config_data['logging_enabled']) ? (bool) $config_data['logging_enabled'] : true;
        $oldLoggingEnabled = $config->isLoggingEnabled();
        if ($newLoggingEnabled !== $oldLoggingEnabled) {
            $log = new KomojuLog();
            $log->setApi('config');
            $log->setOrderId('');
            $log->setMsg($newLoggingEnabled ? 'logging enabled' : 'logging disabled');
            $log->setCreatedAt(new \DateTime());
            $this->entityManager->persist($log);
        }

        $config->setLoggingEnabled($newLoggingEnabled);

        $this->entityManager->persist($config);
        $this->entityManager->flush();

        return $this->syncPaymentMethods($config_data['secret_key']);
    }

    public function syncPaymentMethods($api_key){
        if(!is_string($api_key) || $api_key === ''){
            return false;
        }
        try {
            $methods = $this->fetchPaymentMethods($api_key);
        } catch (PaymentAvailabilityException $e) {
            return false;
        }
        // Empty availability is valid for recovery, never an instruction to delete everything.
        if (!$methods) {
            return false;
        }
        $names = [];
        foreach ($methods as $slug => $method) {
            $name = !empty($method['name_ja']) ? $method['name_ja'] : ($method['name_en'] ?? null);
            if (!is_string($name) || trim($name) === '') {
                return false;
            }
            $names[$slug] = $name;
        }

        $existing_by_name = [];
        $linked = [];
        foreach ($this->entityManager->getRepository(KomojuPay::class)->findBy([]) as $pay) {
            $id = $pay->getPaymentId();
            // Retiring one alias would remove the delivery options of the other.
            if (isset($existing_by_name[$pay->getName()]) || isset($linked[$id])) {
                return false;
            }
            if ($id !== null) {
                $linked[$id] = true;
            }
            $existing_by_name[$pay->getName()] = $pay;
        }

        $sort_no = 1;
        foreach($names as $slug => $disp_name){

            if(isset($existing_by_name[$slug])){
                $pay = $existing_by_name[$slug];
                $pay->setDispName($disp_name);
                $pay->setSortNo($sort_no);
                $this->entityManager->persist($pay);
            }else{
                // AbstractMasterEntity does not generate ids. Flush each new row
                // before allocating the next id.
                $maxId = $this->entityManager->createQueryBuilder()
                    ->select('MAX(p.id)')
                    ->from(KomojuPay::class, 'p')
                    ->getQuery()
                    ->getSingleScalarResult();
                $pay = new KomojuPay();
                $pay->setId(((int)$maxId) + 1);
                $pay->setName($slug);
                $pay->setDispName($disp_name);
                $pay->setSortNo($sort_no);
                $pay->setEnabled(false);
                $this->entityManager->persist($pay);
                $this->entityManager->flush();
            }
            $sort_no++;
        }

        foreach($existing_by_name as $name => $pay){
            if(!isset($names[$name])){
                $Payment = $pay->getPayment();
                if($Payment){
                    $pay->setPayment(null);
                    $this->entityManager->persist($pay);
                    $this->entityManager->flush();
                    $this->retirePayment($Payment);
                }
                $this->entityManager->remove($pay);
            }
        }

        $this->entityManager->flush();

        $this->createPaymentsForKomojuPays();

        return true;
    }
    public function hasPaymentMethods(){
        $komoju_pay_repo = $this->entityManager->getRepository(KomojuPay::class);
        $count = $komoju_pay_repo->findBy([]);
        return !empty($count);
    }

    public function getAvailablePaymentSetup(): array
    {
        return $this->getPaymentSetup($this->getAvailableMethodSlugs());
    }

    private function getAvailableMethodSlugs(): array
    {
        $config = $this->getConfigData();
        if (empty($config['secret_key'])) {
            throw new PaymentAvailabilityException('komoju_payment.admin.config.resume.credentials_required');
        }

        return array_keys($this->fetchPaymentMethods($config['secret_key']));
    }

    /** @return array<string, array> Validated methods keyed by their unique slug. */
    private function fetchPaymentMethods(string $apiKey): array
    {
        try {
            $client = $this->client_factory->create($apiKey);
            $response = $client->getPaymentMethods();
        } catch (\Exception $e) {
            throw new PaymentAvailabilityException('komoju_payment.admin.config.resume.check_failed', 0, $e);
        }
        if ($client->getStatusCode() !== 200 || !is_array($response)) {
            throw new PaymentAvailabilityException('komoju_payment.admin.config.resume.check_failed');
        }
        $methods = array_key_exists('data', $response) ? $response['data'] : $response;
        if (!is_array($methods)) {
            throw new PaymentAvailabilityException('komoju_payment.admin.config.resume.check_failed');
        }
        $bySlug = [];
        foreach ($methods as $index => $method) {
            $slug = $method['type_slug'] ?? null;
            if ($index !== count($bySlug) || !is_string($slug) || $slug === ''
                || trim($slug) !== $slug || isset($bySlug[$slug])) {
                throw new PaymentAvailabilityException('komoju_payment.admin.config.resume.check_failed');
            }
            $bySlug[$slug] = $method;
        }

        return $bySlug;
    }

    public function getPaymentSetup(?array $availableSlugs = null): array
    {
        if ($availableSlugs === []) {
            return ['methods' => [], 'ready' => false];
        }
        $availabilityFilter = '';
        $params = [KomojuPayment::class];
        if ($availableSlugs !== null) {
            $availabilityFilter = ' AND kp.name IN (' . implode(', ', array_fill(0, count($availableSlugs), '?')) . ')';
            $params = array_merge($params, $availableSlugs);
        }
        // A delivery may repeat, but checkout cannot choose between conflicting slugs.
        $rows = $this->entityManager->getConnection()->fetchAllAssociative(
            'SELECT p.id, p.payment_method AS name,
                    CASE WHEN p.visible = true THEN 1 ELSE 0 END AS visible,
                    CASE WHEN EXISTS (
                        SELECT 1 FROM dtb_payment_option po
                        INNER JOIN dtb_delivery d ON d.id = po.delivery_id
                        WHERE po.payment_id = p.id AND d.visible = true
                    ) THEN 1 ELSE 0 END AS has_delivery
             FROM dtb_payment p
             WHERE p.method_class = ?
               AND EXISTS (
                   SELECT 1 FROM plg_komoju_payments kp
                   WHERE kp.payment_id = p.id' . $availabilityFilter . '
                     AND NOT EXISTS (
                         SELECT 1 FROM plg_komoju_payments other
                         WHERE other.payment_id = p.id AND other.name <> kp.name
                     )
               )
             ORDER BY p.sort_no DESC, p.id ASC',
            $params
        );

        $methods = [];
        $ready = false;
        foreach ($rows as $row) {
            $visible = (bool) $row['visible'];
            $hasDelivery = (bool) $row['has_delivery'];
            $methods[] = [
                'id' => (int) $row['id'],
                'name' => (string) $row['name'],
                'visible' => $visible,
                'has_delivery' => $hasDelivery,
            ];
            $ready = $ready || ($visible && $hasDelivery);
        }

        return ['methods' => $methods, 'ready' => $ready];
    }

    public function resumePaymentMethods(array $paymentIds): array
    {
        if (!$paymentIds) {
            throw new \InvalidArgumentException('Select at least one KOMOJU payment method.');
        }
        $selectedIds = [];
        foreach ($paymentIds as $id) {
            if (!is_int($id) || $id <= 0) {
                throw new \InvalidArgumentException('Payment IDs must be positive integers.');
            }
            $selectedIds[$id] = true;
        }

        // Recheck the saved credentials on every submission, before any writes.
        $availableSlugs = $this->getAvailableMethodSlugs();
        $available = array_fill_keys($availableSlugs, true);
        $connection = $this->entityManager->getConnection();
        $connection->beginTransaction();
        try {
            // Fetch the payments with their mappings so validation and mutation
            // do not issue one query per selected method.
            $pays = $this->entityManager->createQueryBuilder()
                ->select('kp', 'p')
                ->from(KomojuPay::class, 'kp')
                ->innerJoin('kp.Payment', 'p')
                ->where('p.id IN (:payment_ids)')
                ->andWhere('p.method_class = :method_class')
                ->setParameter('payment_ids', array_keys($selectedIds))
                ->setParameter('method_class', KomojuPayment::class)
                ->getQuery()
                ->getResult();

            $foundIds = [];
            foreach ($pays as $pay) {
                $id = $pay->getPayment()->getId();
                $slug = $pay->getName();
                if (!isset($available[$slug]) || (isset($foundIds[$id]) && $foundIds[$id] !== $slug)) {
                    throw new \InvalidArgumentException('Unavailable or ambiguous KOMOJU payment method.');
                }
                $foundIds[$id] = $slug;
            }
            if (count($foundIds) !== count($selectedIds)) {
                throw new \InvalidArgumentException('The selection contains an unavailable KOMOJU payment method.');
            }

            foreach ($pays as $pay) {
                $pay->getPayment()->setVisible(true);
                // An explicit shop choice supersedes only this method's pending
                // lifecycle snapshot; otherwise a later enable could hide it.
                $pay->setVisibilityBeforeDisable(null);
            }
            $this->entityManager->flush();
            $setup = $this->getPaymentSetup($availableSlugs);
            $connection->commit();

            return $setup;
        } catch (\Throwable $e) {
            if ($connection->isTransactionActive()) {
                $connection->rollBack();
            }
            // Discard managed changes after a failed flush/commit rather than
            // allowing a later flush in this request to reapply them.
            $this->entityManager->clear();
            throw $e;
        }
    }

    public function getConfigData($Order = null){
        $komoju_config_repo = $this->entityManager->getRepository(KomojuConfig::class);
        $config = $komoju_config_repo->getConfigByOrder($Order);
        return $config;
    }
    public function createPaymentsForKomojuPays(){
        $komoju_pay_repo = $this->entityManager->getRepository(KomojuPay::class);
        $paymentRepository = $this->entityManager->getRepository(Payment::class);
        $all_komoju_pays = $komoju_pay_repo->findBy([]);

        foreach($all_komoju_pays as $komoju_pay){
            if($komoju_pay->getPayment()){
                continue;
            }

            $lastPayment = $paymentRepository->findOneBy([], ['sort_no' => 'DESC']);
            $sortNo = $lastPayment ? $lastPayment->getSortNo() + 1 : 1;

            $Payment = new Payment();
            $Payment->setCharge(0);
            $Payment->setSortNo($sortNo);
            $Payment->setVisible(false);
            $Payment->setMethod($komoju_pay->getDispName());
            $Payment->setMethodClass(KomojuPayment::class);
            $this->entityManager->persist($Payment);
            $this->entityManager->flush();

            $komoju_pay->setPayment($Payment);
            $this->entityManager->persist($komoju_pay);
            $this->entityManager->flush();
        }
        $this->entityManager->flush();

        $this->cleanupOrphanedPayments();
    }

    protected function removePaymentOptions(Payment $Payment){
        $options = $this->entityManager->getRepository(PaymentOption::class)->findBy(['payment_id' => $Payment->getId()]);
        foreach($options as $option){
            $this->entityManager->remove($option);
        }
        $this->entityManager->flush();
    }

    protected function retirePayment(Payment $Payment){
        $this->removePaymentOptions($Payment);
        $referenced = (int)$this->entityManager->getConnection()->fetchOne(
            'SELECT COUNT(*) FROM dtb_order WHERE payment_id = ?',
            [$Payment->getId()]
        ) > 0;
        if($referenced){
            $Payment->setVisible(false);
            $this->entityManager->persist($Payment);
        }else{
            $this->entityManager->remove($Payment);
        }
    }

    private function getLinkedPaymentIds(){
        $linked = [];
        foreach($this->entityManager->getRepository(KomojuPay::class)->findBy([]) as $kp){
            if($kp->getPayment()){
                $linked[$kp->getPayment()->getId()] = true;
            }
        }
        return $linked;
    }

    protected function cleanupOrphanedPayments(){
        $paymentRepository = $this->entityManager->getRepository(Payment::class);
        $linkedPaymentIds = $this->getLinkedPaymentIds();

        // Build reverse lookup: Payment ID → KomojuPay.name (stable slug)
        $slugByPaymentId = [];
        foreach($this->entityManager->getRepository(KomojuPay::class)->findBy([]) as $kp){
            if($kp->getPayment()){
                $slugByPaymentId[$kp->getPayment()->getId()] = $kp->getName();
            }
        }

        // Categorize all KOMOJU payments as active or orphaned (scalars only)
        $activeIdBySlug = [];
        $orphans = [];
        foreach($paymentRepository->findBy(['method_class' => KomojuPayment::class]) as $Payment){
            $slug = isset($slugByPaymentId[$Payment->getId()]) ? $slugByPaymentId[$Payment->getId()] : $Payment->getMethod();
            if(isset($linkedPaymentIds[$Payment->getId()])){
                $activeIdBySlug[$slug] = $Payment->getId();
            }else{
                $orphans[] = ['id' => $Payment->getId(), 'slug' => $slug];
            }
        }

        // Phase 1: Migrate orphans that have an active equivalent (pure DQL, no entity state).
        //
        // NOTE: do NOT wrap each orphan in beginTransaction()/commit()/rollBack().
        // EC-CUBE's PluginService already opens an outer transaction around the
        // enable/disable/save flows that call this method, so a nested
        // beginTransaction() in DBAL just increments a refcount without issuing
        // a real SAVEPOINT. On PostgreSQL, if any inner query fails the outer
        // transaction is left in an aborted state and a subsequent rollBack()
        // here only decrements the counter — every later query in the request,
        // including EC-CUBE's own PluginRepository::findAllEnabled() inside
        // regenerateProxy(), then fails with SQLSTATE 25P02. We let exceptions
        // bubble up so the outer transaction can be rolled back cleanly by the
        // caller.
        foreach($orphans as $orphan){
            $activeId = isset($activeIdBySlug[$orphan['slug']]) ? $activeIdBySlug[$orphan['slug']] : null;
            if(!$activeId){
                continue;
            }
            $this->entityManager->getConnection()->executeStatement(
                'UPDATE dtb_order SET payment_id = ? WHERE payment_id = ?',
                [$activeId, $orphan['id']]
            );
            $Payment = $paymentRepository->find($orphan['id']);
            if($Payment){
                $this->retirePayment($Payment);
            }
        }
        $this->entityManager->flush();

        // Phase 2: Handle remaining orphans (no active equivalent) using DQL
        // Re-query linked IDs from DB to get fresh state after Phase 1 DQL deletes
        $linkedIds = $this->entityManager->createQueryBuilder()
            ->select('IDENTITY(kp.Payment)')
            ->from(KomojuPay::class, 'kp')
            ->where('kp.Payment IS NOT NULL')
            ->getQuery()
            ->getSingleColumnResult();
        $linkedIdSet = array_flip($linkedIds);

        $remainingPayments = $this->entityManager->createQueryBuilder()
            ->select('p.id')
            ->from(Payment::class, 'p')
            ->where('p.method_class = :mc')
            ->setParameter('mc', KomojuPayment::class)
            ->getQuery()
            ->getArrayResult();

        foreach($remainingPayments as $row){
            $pid = $row['id'];
            if(isset($linkedIdSet[$pid])){
                continue;
            }
            $Payment = $paymentRepository->find($pid);
            if($Payment){
                $this->retirePayment($Payment);
            }
        }
        $this->entityManager->flush();
    }
    private function insertMailTemplate(){
        $template_list = [
            [
                'name'      =>  self::MAIL_TEMPLATE_REFUND_REDIRECT,
                'file_name' =>  'Komoju42/Resource/template/mail/refund_redirect.twig',
                'mail_subject'  => trans('komoju_payment.mail.refund_subject'),
            ],
        ];

    foreach($template_list as $template){
        $template1 = $this->entityManager->getRepository(MailTemplate::class)->findOneBy(["name" => $template["name"]]);
        if ($template1){
            continue;
        }
        $item = new MailTemplate();
        $item->setName($template["name"]);
        $item->setFileName($template["file_name"]);
        $item->setMailSubject($template["mail_subject"]);
        $this->entityManager->persist($item);
        $this->entityManager->flush();
    }
    }
}