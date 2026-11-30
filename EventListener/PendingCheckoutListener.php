<?php

namespace Plugin\Komoju42\EventListener;

use Doctrine\ORM\EntityManagerInterface;
use Eccube\Entity\Master\OrderStatus;
use Eccube\Entity\Order;
use Eccube\Service\CartService;
use Plugin\Komoju42\Entity\KomojuOrder;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpKernel\Event\ControllerEvent;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;

/** Keep core cart validation from consuming stock reserved by this very cart. */
class PendingCheckoutListener implements EventSubscriberInterface
{
    /** Statuses whose order was accepted, so its cart holds already-purchased items. */
    private const ACCEPTED_STATUSES = [OrderStatus::NEW, OrderStatus::PAID, OrderStatus::IN_PROGRESS, OrderStatus::DELIVERED];

    private $entityManager;
    private $cartService;
    private $router;
    private $csrfTokenManager;

    public function __construct(EntityManagerInterface $entityManager, CartService $cartService, UrlGeneratorInterface $router, CsrfTokenManagerInterface $csrfTokenManager)
    {
        $this->entityManager = $entityManager;
        $this->cartService = $cartService;
        $this->router = $router;
        $this->csrfTokenManager = $csrfTokenManager;
    }

    public static function getSubscribedEvents(): array
    {
        return ['kernel.controller' => ['onController', 10]];
    }

    public function onController(ControllerEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }
        $request = $event->getRequest();
        $route = (string) $request->attributes->get('_route');
        if (!($route === 'cart' || strpos($route, 'cart_') === 0
            || $route === 'shopping' || strpos($route, 'shopping_') === 0
            || in_array($route, ['product_add_cart', 'mypage_order'], true))
            || in_array($route, ['shopping_complete', 'shopping_error', 'shopping_login'], true)) {
            return;
        }

        // Core add/reorder and cart validation can touch every cart, not only the
        // primary one. Do not allow an unrelated cart edit to destroy a held cart.
        foreach ($this->cartService->getCarts() as $cart) {
            if (!$cart->getPreOrderId()) {
                continue;
            }
            $order = $this->entityManager->getRepository(Order::class)->findOneBy([
                'pre_order_id' => $cart->getPreOrderId(),
            ]);
            if (!$order || in_array($order->getOrderStatus()->getId(), [OrderStatus::PROCESSING, OrderStatus::CANCEL, OrderStatus::RETURNED], true)) {
                continue;
            }
            $attempt = $this->entityManager->getRepository(KomojuOrder::class)->findOneBy(['Order' => $order], ['id' => 'DESC']);
            if (!$attempt || !$attempt->getKomojuSessionId()) {
                continue;
            }
            // The order was accepted elsewhere (e.g. paid in another browser), so
            // this cart's items are already purchased. Clear it as core checkout
            // completion would; never release it with the items still in it.
            if (in_array($order->getOrderStatus()->getId(), self::ACCEPTED_STATUSES, true)
                && $this->clearAcceptedCart($cart)) {
                continue;
            }

            if (!$request->isXmlHttpRequest()) {
                $this->cartService->setPrimary($cart->getCartKey());
            }
            // Coming back to the cart or checkout means leaving the open payment; the
            // checkout endpoint closes it if unpaid and checks the browser binding
            // before fetching payment details or reopening checkout.
            $sessionId = $attempt->getKomojuSessionId();
            $url = $this->router->generate('Komoju42_session_checkout', [
                'session_id' => $sessionId,
                'to' => ($route === 'cart' || strpos($route, 'cart_') === 0 || $route === 'product_add_cart') ? 'cart' : 'shopping',
                '_token' => $this->csrfTokenManager->getToken('komoju_checkout_' . $sessionId)->getValue(),
            ]);
            $response = $request->isXmlHttpRequest()
                ? new JsonResponse(['done' => false, 'messages' => [trans('komoju_payment.shopping.checkout_locked')], 'redirect_url' => $url])
                : new RedirectResponse($url, 303);
            $response->headers->set('Cache-Control', 'no-store, private');
            $event->setController(static function () use ($response) { return $response; });
            return;
        }
    }

    private function clearAcceptedCart($cart): bool
    {
        try {
            // CartService::clear() removes the primary cart.
            $this->cartService->setPrimary($cart->getCartKey());
            $this->cartService->clear();
            return true;
        } catch (\Throwable $e) {
            // Keep the cart held rather than let checkout reuse purchased items.
            log_error($e);
            return false;
        }
    }
}
