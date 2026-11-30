<?php

namespace Plugin\Komoju42\Command;

use Plugin\Komoju42\Service\PendingReservationService;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Releases the reservations of 決済処理中 orders whose KOMOJU session can no longer
 * take money, for customers who leave without returning. Run it from cron once a
 * minute; see README. Exits 1 when any session lookup or release failed.
 */
class ReconcilePaymentsCommand extends Command
{
    protected static $defaultName = 'komoju:payments:reconcile';

    private $reservations;

    public function __construct(PendingReservationService $pendingReservationService)
    {
        parent::__construct();
        $this->reservations = $pendingReservationService;
    }

    protected function configure()
    {
        $this
            ->setName(self::$defaultName)
            ->setDescription('Release stock held by KOMOJU checkouts that can no longer be paid')
            ->addOption('min-age', null, InputOption::VALUE_REQUIRED, 'Skip attempts younger than this many minutes', 10)
            ->addOption('batch', null, InputOption::VALUE_REQUIRED, 'Attempts loaded per query', 50)
            ->addOption('limit', null, InputOption::VALUE_REQUIRED, 'Attempts checked per run', 500);
    }

    protected function execute(InputInterface $input, OutputInterface $output)
    {
        $minAge = max(0, (int) $input->getOption('min-age'));
        $batch = max(1, (int) $input->getOption('batch'));
        $limit = max(1, (int) $input->getOption('limit'));

        $result = $this->reservations->reconcileOpen(new \DateTime("-{$minAge} minutes"), $batch, $limit);
        $output->writeln(sprintf('checked=%d released=%d failed=%d', $result['checked'], $result['released'], $result['failed']));

        return $result['failed'] > 0 ? 1 : 0;
    }
}
