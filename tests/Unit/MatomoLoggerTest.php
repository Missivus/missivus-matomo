<?php

/**
 * Missivus — send Matomo email through the Microsoft Graph API.
 *
 * @link    https://github.com/Solvetus/missivus-matomo
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

namespace Piwik\Plugins\Missivus\tests\Unit;

use PHPUnit\Framework\TestCase;
use Piwik\Log\LoggerInterface;
use Piwik\Plugins\Missivus\Adapter\MatomoLogger;

require_once __DIR__ . '/../Framework/PiwikStubs.php';
require_once __DIR__ . '/../Framework/Doubles.php';
require_once __DIR__ . '/../../Adapter/MatomoLogger.php';

/**
 * Matomo's logger, recording. The signatures satisfy psr/log 1 (Matomo 5) and psr/log 3 (Matomo 6).
 */
class RecordingMatomoLogger implements LoggerInterface
{
    /** @var array Each: [level, message, context] */
    public $records = array();

    public function emergency($message, array $context = array()): void
    {
        $this->log('emergency', $message, $context);
    }

    public function alert($message, array $context = array()): void
    {
        $this->log('alert', $message, $context);
    }

    public function critical($message, array $context = array()): void
    {
        $this->log('critical', $message, $context);
    }

    public function error($message, array $context = array()): void
    {
        $this->log('error', $message, $context);
    }

    public function warning($message, array $context = array()): void
    {
        $this->log('warning', $message, $context);
    }

    public function notice($message, array $context = array()): void
    {
        $this->log('notice', $message, $context);
    }

    public function info($message, array $context = array()): void
    {
        $this->log('info', $message, $context);
    }

    public function debug($message, array $context = array()): void
    {
        $this->log('debug', $message, $context);
    }

    public function log($level, $message, array $context = array()): void
    {
        $this->records[] = array($level, $message, $context);
    }
}

/**
 * A MatomoLogger with the configuration and the PHP error log replaced by plain arrays.
 */
class ObservableMatomoLogger extends MatomoLogger
{
    /** @var string[] */
    public $writers = array('screen');

    /** @var string[] */
    public $phpErrorLog = array();

    protected function getConfiguredWriters()
    {
        return $this->writers;
    }

    protected function writeToPhpErrorLog($message)
    {
        $this->phpErrorLog[] = $message;
    }
}

/**
 * A log line carries what a visitor must not see, and Matomo's default writer shows log lines to
 * visitors. These tests hold the line between the two.
 *
 * @group Missivus
 */
class MatomoLoggerTest extends TestCase
{
    public function testNoLineEverReachesTheScreenWriter()
    {
        $matomo = new RecordingMatomoLogger();
        $logger = new ObservableMatomoLogger($matomo);

        $logger->error('an error');
        $logger->warning('a warning');
        $logger->info('some info');

        $this->assertCount(3, $matomo->records);

        foreach ($matomo->records as $record) {
            $this->assertTrue($record[2]['ignoreInScreenWriter'], $record[0] . ' must be kept off the page');
        }

        $this->assertSame('{message}', $matomo->records[0][1]);
        $this->assertSame('an error', $matomo->records[0][2]['message']);
    }

    public function testWithOnlyTheScreenWriterAnErrorGoesToThePhpErrorLog()
    {
        $logger = new ObservableMatomoLogger(new RecordingMatomoLogger());

        $logger->error('an error');
        $logger->warning('a warning');
        $logger->info('some info');

        $this->assertSame(array('an error'), $logger->phpErrorLog, 'Errors only, or every email would add a line');
    }

    public function testWithNoWriterAtAllAnErrorGoesToThePhpErrorLog()
    {
        $logger = new ObservableMatomoLogger(new RecordingMatomoLogger());
        $logger->writers = array();

        $logger->error('an error');

        $this->assertCount(1, $logger->phpErrorLog);
    }

    public function testWithAWriterThatKeepsTheLineThePhpErrorLogIsLeftAlone()
    {
        foreach (array('file', 'database', 'errorlog', 'syslog') as $writer) {
            $logger = new ObservableMatomoLogger(new RecordingMatomoLogger());
            $logger->writers = array('screen', $writer);

            $logger->error('an error');

            $this->assertCount(0, $logger->phpErrorLog, $writer);
        }
    }
}
