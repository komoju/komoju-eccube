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
        $service = $this->service(['min-age' => 10, 'batch' => 50, 'limit' => 500, 'max-runtime' => 12], $failed);
        $output = $this->createMock(OutputInterface::class);
        $output->expects($this->once())->method('writeln')->with($this->logicalAnd(
            $this->stringStartsWith("checked=3 released=2 failed=$failed"),
            $this->stringContains('cursor=35 upper_id=40 has_more=yes stop_reason=runtime')
        ));

        $this->assertSame($exitCode, (new ReconcilePaymentsCommand($service))
            ->run($this->input(['min-age' => '10', 'batch' => '50', 'limit' => '500', 'max-runtime' => '12']), $output));
    }

    public function failures(): array
    {
        return ['all released' => [0, 0], 'a release failed' => [1, 1]];
    }

    public function testClampsInvalidOptionsInsteadOfQueryingNothingOrTheFuture()
    {
        $service = $this->service(['min-age' => 0, 'batch' => 1, 'limit' => 1, 'max-runtime' => 1], 0);

        (new ReconcilePaymentsCommand($service))
            ->run($this->input(['min-age' => '-5', 'batch' => '0', 'limit' => 'abc', 'max-runtime' => '0']), $this->createMock(OutputInterface::class));
    }

    public function testLockedRunIsReportedAsASuccessfulSkip()
    {
        $service = $this->createMock(PendingReservationService::class);
        $service->method('reconcileOpen')->willReturn(null);
        $output = $this->createMock(OutputInterface::class);
        $output->expects($this->once())->method('writeln')->with($this->stringContains('stop_reason=locked'));
        $input = $this->input(['min-age' => '10', 'batch' => '50', 'limit' => '500', 'max-runtime' => '50']);
        $this->assertSame(0, (new ReconcilePaymentsCommand($service))->run($input, $output));
    }

    private function service(array $expected, int $failed): PendingReservationService
    {
        $service = $this->createMock(PendingReservationService::class);
        $service->expects($this->once())->method('reconcileOpen')->with(
            $this->callback(fn (\DateTimeInterface $before) => abs($before->getTimestamp() - strtotime("-{$expected['min-age']} minutes")) <= 5),
            $expected['batch'],
            $expected['limit'],
            $expected['max-runtime']
        )->willReturn(['checked' => 3, 'released' => 2, 'failed' => $failed, 'held' => 1 - $failed,
            'expired_pending' => 0, 'skipped' => 0, 'cursor' => 35, 'upper_id' => 40, 'stop_reason' => 'runtime']);
        return $service;
    }

    private function input(array $options): InputInterface
    {
        $input = $this->createMock(InputInterface::class);
        $input->method('getOption')->willReturnCallback(fn (string $name) => $options[$name]);
        return $input;
    }
}
