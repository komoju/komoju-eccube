<?php

namespace Tests\Komoju42;

use PHPUnit\Framework\TestCase;
use Plugin\Komoju42\KomojuClient;

/** Real HTTP through komoju_lib against tests/Fixtures/fake_komoju_api.php on a local php -S. */
class KomojuClientTest extends TestCase
{
    private static $server;
    private static $baseUrl;

    public static function setUpBeforeClass(): void
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        $address = stream_socket_get_name($socket, false);
        fclose($socket);
        self::$baseUrl = "http://$address";
        $null = ['file', '/dev/null', 'w'];
        self::$server = proc_open([PHP_BINARY, '-S', $address, __DIR__ . '/Fixtures/fake_komoju_api.php'], [1 => $null, 2 => $null], $pipes);
        [$host, $port] = explode(':', $address);
        for ($i = 0; $i < 100 && !@fsockopen($host, (int) $port); $i++) { usleep(50000); }
    }

    public static function tearDownAfterClass(): void
    {
        proc_terminate(self::$server);
        proc_close(self::$server);
    }

    protected function setUp(): void { putenv('KOMOJU_API_URL=' . self::$baseUrl); }
    protected function tearDown(): void { putenv('KOMOJU_API_URL'); }

    /** @dataProvider calls */
    public function testSendsEachCallToItsEndpointWithTheSecretKey(callable $call, string $method, string $path, $body = null)
    {
        $client = new KomojuClient('sk_test_123');

        $this->assertSame(
            ['method' => $method, 'path' => $path, 'auth' => 'sk_test_123:', 'via' => 'ec_cube', 'body' => $body],
            $call($client)
        );
        $this->assertSame(200, $client->getStatusCode());
    }

    public function calls(): array
    {
        return [
            'get payment' => [fn ($c) => $c->getPayment('p1'), 'GET', '/api/v1/payments/p1'],
            'create payment' => [fn ($c) => $c->createPayment(['amount' => 100]), 'POST', '/api/v1/payments', ['amount' => 100]],
            'refund' => [fn ($c) => $c->refundPayment('p1', ['amount' => 50]), 'POST', '/api/v1/payments/p1/refund', ['amount' => 50]],
            'capture' => [fn ($c) => $c->capturePayment('p1'), 'POST', '/api/v1/payments/p1/capture'],
            'cancel payment' => [fn ($c) => $c->cancelPayment('p1'), 'POST', '/api/v1/payments/p1/cancel'],
            'create session' => [fn ($c) => $c->createSession(['amount' => 100]), 'POST', '/api/v1/sessions', ['amount' => 100]],
            'get session' => [fn ($c) => $c->getSession('s1'), 'GET', '/api/v1/sessions/s1'],
            'cancel session' => [fn ($c) => $c->cancelSession('s1'), 'POST', '/api/v1/sessions/s1/cancel'],
            'payment methods' => [fn ($c) => $c->getPaymentMethods(), 'GET', '/api/v1/payment_methods'],
        ];
    }

    public function testExposesKomojuErrorCodeAndDetail()
    {
        $client = new KomojuClient('sk');
        $client->getPayment('declined');

        $this->assertSame([422, 'invalid_payment_type', 'Cannot capture id'], [$client->getStatusCode(), $client->getLastErrorCode(), $client->getLastErrorDetail()]);
    }

    public function testNonJsonErrorResponseIsAnUnknownError()
    {
        $client = new KomojuClient('sk');

        $this->assertNull($client->getPayment('broken'));
        $this->assertSame([502, 'unknown_error'], [$client->getStatusCode(), $client->getLastErrorCode()]);
    }

    public function testUnreachableApiIsReportedAsStatusMinusOne()
    {
        putenv('KOMOJU_API_URL=http://127.0.0.1:1');
        $client = new KomojuClient('sk');

        $this->assertNull($client->getSession('s1'));
        $this->assertSame(-1, $client->getStatusCode());
        $this->assertNotEmpty($client->getLastErrorCode());
    }
}
