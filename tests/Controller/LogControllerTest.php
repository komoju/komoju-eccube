<?php

namespace Tests\Komoju42\Controller;

use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;
use Plugin\Komoju42\Controller\Admin\LogController;
use Plugin\Komoju42\Entity\KomojuConfig;
use Plugin\Komoju42\Repository\KomojuConfigRepository;
use Plugin\Komoju42\Repository\KomojuLogRepository;
use Tests\Komoju42\Support\QueryRecorder;

class LogControllerTest extends TestCase
{
    /** @dataProvider csvCells */
    public function testCsvExportNeutralizesSpreadsheetFormulas($value, $expected)
    {
        $this->assertSame($expected, $this->csvRow([$value]));
    }

    public function csvCells(): array
    {
        return [
            'formula' => ['=HYPERLINK("http://x","y")', "\"'=HYPERLINK(\"\"http://x\"\",\"\"y\"\")\"\n"],
            'plus' => ['+1+1', "'+1+1\n"],
            'minus' => ['-1+1', "'-1+1\n"],
            'at' => ['@SUM(A1)', "'@SUM(A1)\n"],
            'leading tab' => ["\t=1", "\"'\t=1\"\n"],
            'after spaces' => ['  =1', "\"'  =1\"\n"],
            'after full-width space' => ["\u{3000}=1", "'\u{3000}=1\n"],
            'invalid UTF-8' => ["\xff=1", "'\xff=1\n"],
            'plain text' => ['payment captured', "\"payment captured\"\n"],
            'formula char later' => ['amount=100', "amount=100\n"],
            'integer order id' => [-5, "-5\n"],
        ];
    }

    public function testCsvExportDoesNotTreatBackslashAsEscape()
    {
        $this->assertSame("\"a\\\"\"b\"\n", $this->csvRow(['a\\"b']));
    }

    public function testKeywordSearchMatchesPercentUnderscoreAndBangLiterally()
    {
        $this->assertSame('%50!%!_off!!%', $this->searchParameters(['keyword' => '50%_off!'])['keyword']);
    }

    public function testDateToCoversTheWholeSelectedDay()
    {
        $dateTo = new \DateTime('2026-11-30');

        $this->assertEquals(new \DateTime('2026-12-01'), $this->searchParameters(['date_to' => $dateTo])['date_to']);
        $this->assertEquals(new \DateTime('2026-11-30'), $dateTo, 'the submitted search value is not modified');
    }

    /** @dataProvider retentions */
    public function testPurgeDeletesOnlyLogsPastTheRetentionPeriod(?int $days, bool $purges)
    {
        $query = new QueryRecorder();
        $configs = $this->createMock(KomojuConfigRepository::class);
        $configs->method('get')->willReturn($days === null ? null : (new KomojuConfig())->setLogRetentionDays($days));
        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager->method('createQueryBuilder')->willReturn($query);

        $this->invoke('purgeExpiredLogs', ['komoju_config_repo' => $configs, 'entityManager' => $entityManager]);

        $this->assertSame($purges, $query->executed);
        if ($purges) {
            $this->assertEqualsWithDelta(strtotime("-$days days"), $query->parameters['cutoff']->getTimestamp(), 5);
        }
    }

    public function retentions(): array
    {
        return ['not configured' => [null, false], 'kept forever' => [0, false], '30 days' => [30, true]];
    }

    private function searchParameters(array $searchData): array
    {
        $query = new QueryRecorder();
        $logs = $this->getMockBuilder(KomojuLogRepository::class)->disableOriginalConstructor()->addMethods(['createQueryBuilder'])->getMock();
        $logs->method('createQueryBuilder')->willReturn($query);
        $this->invoke('buildSearchQuery', ['komoju_log_repo' => $logs], [$searchData]);
        return $query->parameters;
    }

    private function invoke(string $method, array $properties, array $args = [])
    {
        $controller = (new \ReflectionClass(LogController::class))->newInstanceWithoutConstructor();
        foreach ($properties as $name => $value) {
            $property = new \ReflectionProperty(LogController::class, $name);
            if (PHP_VERSION_ID < 80100) {
                $property->setAccessible(true);
            }
            $property->setValue($controller, $value);
        }
        $reflection = new \ReflectionMethod(LogController::class, $method);
        if (PHP_VERSION_ID < 80100) {
            $reflection->setAccessible(true);
        }
        return $reflection->invokeArgs($controller, $args);
    }

    private function csvRow(array $values): string
    {
        $controller = (new \ReflectionClass(LogController::class))->newInstanceWithoutConstructor();
        $method = new \ReflectionMethod(LogController::class, 'writeCsvRow');
        if (PHP_VERSION_ID < 80100) {
            $method->setAccessible(true);
        }
        $handle = fopen('php://memory', 'w+');
        $method->invoke($controller, $handle, $values);
        rewind($handle);
        $csv = stream_get_contents($handle);
        fclose($handle);
        return $csv;
    }
}
