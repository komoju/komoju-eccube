<?php

namespace Plugin\Komoju42\Controller\Admin;

use Eccube\Controller\AbstractController;
use Symfony\Component\Routing\Annotation\Route;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\JsonResponse;
use Doctrine\ORM\EntityManagerInterface;
use Plugin\Komoju42\Service\ConfigService;
use Plugin\Komoju42\Service\RepairService;
use Plugin\Komoju42\Entity\KomojuPay;
use Plugin\Komoju42\Exception\PaymentAvailabilityException;
use Plugin\Komoju42\Form\Type\KomojuConfigType;

class ConfigController extends AbstractController
{
    protected $entityManager;
    protected $config_service;
    protected $repair_service;

    public function __construct(
        EntityManagerInterface $entityManager,
        ConfigService $configService,
        RepairService $repairService
    ){
        $this->entityManager = $entityManager;
        $this->config_service = $configService;
        $this->repair_service = $repairService;
    }
    /**
     * @Route("/%eccube_admin_route%/Komoju42/config", name="Komoju42_admin_config")
     */
    public function index(Request $request){
        if ($this->config_service->isPaymentUpgradePending()) {
            return $this->redirectToRoute('admin_store_plugin');
        }
        $config_data = $this->config_service->getConfigData();
        $form = $this->createForm(KomojuConfigType::class, $config_data);
        $form->handleRequest($request);
        if($form->isSubmitted() && $form->isValid()){
            if (!$this->config_service->saveConfig($form->getData())) {
                $this->addWarning(trans('komoju_payment.admin.config.sync_failed'), 'admin');
            }
            return $this->redirectToRoute('Komoju42_admin_config');
        }

        $komoju_pay_repo = $this->entityManager->getRepository(KomojuPay::class);

        $resumeError = null;
        try {
            $paymentSetup = $this->config_service->getAvailablePaymentSetup();
        } catch (PaymentAvailabilityException $e) {
            $paymentSetup = $this->config_service->getPaymentSetup();
            $paymentSetup['methods'] = [];
            $resumeError = $e->getMessage();
        }

        return $this->render('@Komoju42/admin/komoju_config.twig', [
            'form' => $form->createView(),
            'is_connected' => $this->config_service->hasPaymentMethods(),
            'komoju_pays' => $komoju_pay_repo->findBy([], ['sort_no' => 'ASC']),
            'has_repair_data' => $this->repair_service->hasBackupData(),
            'payment_setup' => $paymentSetup,
            'resume_error' => $resumeError,
        ]);
    }
    /**
     * @Route("/%eccube_admin_route%/Komoju42/config/sync", name="Komoju42_admin_sync_methods", methods={"POST"})
     */
    public function syncPaymentMethods(Request $request){
        $token = $request->headers->get('X-CSRF-Token');
        if (!$this->isCsrfTokenValid('Komoju_config', $token)) {
            return new JsonResponse(['success' => false, 'message' => 'Invalid CSRF token.'], 403);
        }
        if ($this->config_service->isPaymentUpgradePending()) {
            return new JsonResponse(['success' => false, 'message' => trans('komoju_payment.admin.config.upgrade_pending')], 503);
        }

        $data = json_decode($request->getContent(), true);
        $secret_key = isset($data['secret_key']) ? $data['secret_key'] : null;

        if(empty($secret_key)){
            try {
                $config_data = $this->config_service->getConfigData();
                $secret_key = !empty($config_data) ? $config_data['secret_key'] : null;
            } catch (\Exception $e) {
                // Config not yet saved
            }
        }

        if(empty($secret_key)){
            return new JsonResponse(['success' => false, 'message' => trans('komoju_payment.admin.config.error.secret_key.empty')], 400);
        }

        try {
            $result = $this->config_service->syncPaymentMethods($secret_key);
        } catch (\Exception $e) {
            return new JsonResponse(['success' => false, 'message' => $e->getMessage()], 500);
        }
        if($result){
            return new JsonResponse(['success' => true, 'message' => 'Payment methods synced successfully.']);
        }
        return new JsonResponse(['success' => false, 'message' => trans('komoju_payment.admin.config.sync_failed')], 400);
    }

    /**
     * @Route("/%eccube_admin_route%/Komoju42/config/resume", name="Komoju42_admin_resume_methods", methods={"POST"})
     */
    public function resumePaymentMethods(Request $request)
    {
        $token = $request->headers->get('X-CSRF-Token');
        if (!$this->isCsrfTokenValid('Komoju_config', $token)) {
            return new JsonResponse(['success' => false, 'message' => 'Invalid CSRF token.'], 403);
        }
        if ($this->config_service->isPaymentUpgradePending()) {
            return new JsonResponse(['success' => false, 'message' => trans('komoju_payment.admin.config.upgrade_pending')], 503);
        }

        $data = json_decode($request->getContent());
        if (json_last_error() !== JSON_ERROR_NONE || !($data instanceof \stdClass)
            || !isset($data->payment_ids) || !is_array($data->payment_ids) || !$data->payment_ids) {
            return new JsonResponse(['success' => false, 'message' => trans('komoju_payment.admin.config.resume.invalid_selection')], 400);
        }

        $selectedIds = [];
        foreach ($data->payment_ids as $id) {
            if (!is_int($id) || $id <= 0) {
                return new JsonResponse(['success' => false, 'message' => trans('komoju_payment.admin.config.resume.invalid_selection')], 400);
            }
            $selectedIds[$id] = $id;
        }

        try {
            $setup = $this->config_service->resumePaymentMethods(array_values($selectedIds));
        } catch (\InvalidArgumentException $e) {
            return new JsonResponse(['success' => false, 'message' => trans('komoju_payment.admin.config.resume.invalid_selection')], 400);
        } catch (PaymentAvailabilityException $e) {
            return new JsonResponse(['success' => false, 'message' => trans($e->getMessage())], 503);
        } catch (\Throwable $e) {
            log_error('KOMOJU: resuming payment methods failed: ' . $e->getMessage());
            return new JsonResponse(['success' => false, 'message' => trans('komoju_payment.admin.config.resume.failed')], 500);
        }

        $missingDelivery = [];
        foreach ($setup['methods'] as $method) {
            if (isset($selectedIds[$method['id']]) && !$method['has_delivery']) {
                $missingDelivery[] = $method['name'];
            }
        }

        // The page reloads after success, so report through EC-CUBE's admin alerts:
        // the resume section is usually gone once checkout has a usable method.
        $message = trans('komoju_payment.admin.config.resume.success', ['%count%' => count($selectedIds)]);
        $this->addSuccess($message, 'admin');
        if ($missingDelivery) {
            $this->addWarning(trans('komoju_payment.admin.config.resume.missing_delivery') . ' ' . implode(', ', $missingDelivery), 'admin');
        }

        return new JsonResponse(['success' => true, 'message' => $message]);
    }

    /**
     * Repair endpoint: re-link historical orders to the freshly-installed
     * KOMOJU payment methods after an uninstall/reinstall cycle.
     *
     * Triggered explicitly by a button on the config page (with a confirmation
     * dialog), NOT automatically on enable. Runs in its own request-scoped
     * transaction so a failure here cannot poison EC-CUBE's plugin-enable
     * transaction.
     *
     * @Route("/%eccube_admin_route%/Komoju42/config/repair", name="Komoju42_admin_repair", methods={"POST"})
     */
    public function repair(Request $request){
        $token = $request->headers->get('X-CSRF-Token');
        if (!$this->isCsrfTokenValid('Komoju_config', $token)) {
            return new JsonResponse(['success' => false, 'complete' => false, 'message' => 'Invalid CSRF token.'], 403);
        }
        if ($this->config_service->isPaymentUpgradePending()) {
            return new JsonResponse(['success' => false, 'complete' => false, 'message' => trans('komoju_payment.admin.config.upgrade_pending')], 503);
        }

        try {
            $summary = $this->repair_service->repair();
        } catch (\Exception $e) {
            log_error('KOMOJU: repair failed: ' . $e->getMessage());
            return new JsonResponse(['success' => false, 'complete' => false, 'message' => $e->getMessage()], 500);
        }

        $complete = empty($summary['pending_methods']);
        return new JsonResponse([
            'success' => true,
            'complete' => $complete,
            'summary' => $summary,
            'message' => trans('komoju_payment.admin.config.repair.' . ($complete ? 'success' : 'incomplete'), [
                '%orders_relinked%' => $summary['orders_relinked'],
                '%orders_restored%' => $summary['orders_restored'],
                '%orphans_deleted%' => $summary['orphans_deleted'],
                '%pending_methods%' => implode(', ', $summary['pending_methods']),
            ]),
        ]);
    }
}
