<?php

namespace Tests\Komoju42\Command;

use PHPUnit\Framework\TestCase;
use Plugin\Komoju42\Command\ReconcilePaymentsCommand;
use Plugin\Komoju42\Service\PendingReservationService;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

class ReconcilePaymentsCommandTest extends TestCase
{
    /** @dataProvider failures */
    public function testReportsCountsAndFailsTheCronRunOnlyWhenAReleaseFailed(int $failed, int $exitCode)
    {
        $service = $this->service(['min-age' => 10, 'batch' => 50, 'limit' => 500], $failed);
        $output = $this->createMock(OutputInterface::class);
        $output->expects($this->once())->method('writeln')->with("checked=3 released=2 failed=$failed");

        $this->assertSame($exitCode, (new ReconcilePaymentsCommand($service))
            ->run($this->input(['min-age' => '10', 'batch' => '50', 'limit' => '500']), $output));
    }

    public function failures(): array
    {
        return ['all released' => [0, 0], 'a release failed' => [1, 1]];
    }

    public function testClampsInvalidOptionsInsteadOfQueryingNothingOrTheFuture()
    {
        $service = $this->service(['min-age' => 0, 'batch' => 1, 'limit' => 1], 0);

        (new ReconcilePaymentsCommand($service))
            ->run($this->input(['min-age' => '-5', 'batch' => '0', 'limit' => 'abc']), $this->createMock(OutputInterface::class));
    }

    private function service(array $expected, int $failed): PendingReservationService
    {
        $service = $this->createMock(PendingReservationService::class);
        $service->expects($this->once())->method('reconcileOpen')->with(
            $this->callback(fn (\DateTimeInterface $before) => abs($before->getTimestamp() - strtotime("-{$expected['min-age']} minutes")) <= 5),
            $expected['batch'],
            $expected['limit']
        )->willReturn(['checked' => 3, 'released' => 2, 'failed' => $failed]);
        return $service;
    }

    private function input(array $options): InputInterface
    {
        $input = $this->createMock(InputInterface::class);
        $input->method('getOption')->willReturnCallback(fn (string $name) => $options[$name]);
        return $input;
    }
}
