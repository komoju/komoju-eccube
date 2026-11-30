<?php

namespace Tests\Komoju42\EventListener;

use Doctrine\ORM\EntityManagerInterface;
use Eccube\Entity\Cart;
use Eccube\Entity\Master\OrderStatus;
use Eccube\Entity\Order;
use Eccube\Service\CartService;
use PHPUnit\Framework\TestCase;
use Plugin\Komoju42\Entity\KomojuOrder;
use Plugin\Komoju42\EventListener\PendingCheckoutListener;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\ControllerEvent;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Csrf\CsrfToken;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Tests\Komoju42\Service\StubRepository;

class PendingCheckoutListenerTest extends TestCase
{
    /** @dataProvider guardedRoutes */
    public function testReservedCartCannotBeValidatedEditedOrOrderedAgain($route, $ajax, $to)
    {
        $request = new Request([], $ajax ? ['X-Requested-With' => 'XMLHttpRequest'] : []);
        $request->attributes->set('_route', $route);
        $event = new ControllerEvent(null, static function () { throw new \LogicException('Core must not mutate the reserved cart'); }, $request, 1);
        [$listener, $order, $cartService] = $this->listener(OrderStatus::PENDING);
        $cartService->expects($ajax ? $this->never() : $this->once())->method('setPrimary')->with('held-cart');
        $cartService->expects($this->never())->method('clear');
        $listener->onController($event);
        $response = ($event->getController())();
        $expected = '/Komoju42_session_checkout?session_id=session-held&to=' . $to . '&_token=token-session-held';
        if ($ajax) {
            $this->assertFalse($response->getData()['done']);
            $this->assertSame($expected, $response->getData()['redirect_url']);
        } else {
            $this->assertSame(303, $response->getStatusCode());
            $this->assertSame($expected, $response->getTargetUrl());
        }
        $this->assertSame(OrderStatus::PENDING, $order->getOrderStatus()->getId());
    }

    public function guardedRoutes(): array
    {
        return [
            ['cart', false, 'cart'], ['cart_handle_item', false, 'cart'], ['cart_buystep', false, 'cart'],
            ['shopping', false, 'shopping'], ['shopping_confirm', false, 'shopping'],
            ['shopping_checkout', false, 'shopping'], ['shopping_redirect_to', false, 'shopping'],
            ['shopping_shipping', false, 'shopping'], ['product_add_cart', true, 'cart'], ['mypage_order', false, 'shopping'],
        ];
    }

    /** @dataProvider unguardedRoutes */
    public function testBrowsingAndPaymentCallbacksRemainAvailable($route, $requestType)
    {
        $request = new Request();
        $request->attributes->set('_route', $route);
        $original = static function () { return 'original'; };
        $event = new ControllerEvent(null, $original, $request, $requestType);
        [$listener, , $cartService] = $this->listener(OrderStatus::PENDING);
        $cartService->expects($this->never())->method('getCarts');
        $listener->onController($event);
        $this->assertSame($original, $event->getController());
    }

    public function unguardedRoutes(): array
    {
        return [
            ['homepage', 1], ['product_detail', 1], ['contact', 1], ['shopping_complete', 1],
            ['shopping_error', 1], ['shopping_login', 1], ['Komoju42_session_status', 1], ['Komoju42_session_checkout', 1],
            ['Komoju42_session_return', 1], ['Komoju42_webhook', 1], ['admin_order', 1], ['cart', 2],
        ];
    }

    /** @dataProvider orderStates */
    public function testNormalAndRecoveredOrdersCanCheckoutWithoutClearing($status, $hasAttempt)
    {
        $request = new Request();
        $request->attributes->set('_route', 'shopping_checkout');
        $original = static function () { return 'original'; };
        $event = new ControllerEvent(null, $original, $request, 1);
        [$listener, , $cartService] = $this->listener($status, $hasAttempt);
        $cartService->expects($this->never())->method('clear');
        $listener->onController($event);
        $this->assertSame($original, $event->getController());
    }

    public function orderStates(): array
    {
        return [
            [OrderStatus::PROCESSING, true], [OrderStatus::CANCEL, true],
            [OrderStatus::NEW, false], [OrderStatus::PENDING, false],
        ];
    }

    /** @dataProvider acceptedStates */
    public function testCartOfOrderAcceptedElsewhereIsClearedInsteadOfLocked($status, $ajax)
    {
        $request = new Request([], $ajax ? ['X-Requested-With' => 'XMLHttpRequest'] : []);
        $request->attributes->set('_route', $ajax ? 'product_add_cart' : 'shopping_checkout');
        $original = static function () { return 'original'; };
        $event = new ControllerEvent(null, $original, $request, 1);
        [$listener, , $cartService] = $this->listener($status);
        $cartService->expects($this->once())->method('setPrimary')->with('held-cart');
        $cartService->expects($this->once())->method('clear');
        $listener->onController($event);
        $this->assertSame($original, $event->getController());
    }

    public function acceptedStates(): array
    {
        return [
            [OrderStatus::NEW, false], [OrderStatus::PAID, false],
            [OrderStatus::IN_PROGRESS, false], [OrderStatus::DELIVERED, true],
        ];
    }

    public function testAcceptedOrderCartStaysLockedWhenClearingFails()
    {
        $request = new Request();
        $request->attributes->set('_route', 'shopping_checkout');
        $original = static function () { return 'original'; };
        $event = new ControllerEvent(null, $original, $request, 1);
        [$listener, , $cartService] = $this->listener(OrderStatus::PAID);
        $cartService->method('clear')->willThrowException(new \RuntimeException('db down'));
        $listener->onController($event);
        $response = ($event->getController())();
        $this->assertSame(303, $response->getStatusCode());
        $this->assertSame('/Komoju42_session_checkout?session_id=session-held&to=shopping&_token=token-session-held', $response->getTargetUrl());
    }

    private function listener($status, $hasAttempt = true): array
    {
        $order = (new Order())->setOrderStatus((new OrderStatus())->setId($status));
        $attempt = (new KomojuOrder())->setOrder($order)->setKomojuSessionId('session-held');
        $ordinaryCart = (new Cart())->setPreOrderId('')->setCartKey('ordinary-cart');
        $heldCart = (new Cart())->setPreOrderId('pre-held')->setCartKey('held-cart');
        $cartService = $this->createMock(CartService::class);
        $cartService->method('getCarts')->willReturn([$ordinaryCart, $heldCart]);
        $orders = $this->createMock(StubRepository::class);
        $orders->method('findOneBy')->with(['pre_order_id' => 'pre-held'])->willReturn($order);
        $attempts = $this->createMock(StubRepository::class);
        $attempts->method('findOneBy')->willReturn($hasAttempt ? $attempt : null);
        $em = $this->createMock(EntityManagerInterface::class);
        $em->method('getRepository')->willReturnMap([[Order::class, $orders], [KomojuOrder::class, $attempts]]);
        $em->expects($this->never())->method('persist');
        $router = $this->createMock(UrlGeneratorInterface::class);
        $router->method('generate')->willReturnCallback(static function ($name, array $parameters = []) {
            return '/' . $name . '?' . http_build_query($parameters);
        });
        $csrf = $this->createMock(CsrfTokenManagerInterface::class);
        $csrf->method('getToken')->willReturnCallback(static function ($id) {
            return new CsrfToken($id, str_replace('komoju_checkout_', 'token-', $id));
        });
        return [new PendingCheckoutListener($em, $cartService, $router, $csrf), $order, $cartService];
    }
}
