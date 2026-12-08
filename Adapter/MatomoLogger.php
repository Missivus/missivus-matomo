<?php

/**
 * Missivus — send Matomo email through the Microsoft Graph API.
 *
 * @link    https://github.com/Solvetus/missivus-matomo
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

namespace Piwik\Plugins\Missivus\Adapter;

use Piwik\Config;
use Piwik\Log\LoggerInterface as MatomoLoggerInterface;
use Solvetus\Missivus\Contract\LoggerInterface;

/**
 * Bridges the portable logger contract onto Matomo's PSR-3 logger.
 *
 * Messages arrive already redacted, and are passed as a single pre-interpolated string so no
 * caller-supplied brace in a Graph error body can be mistaken for a PSR-3 placeholder.
 *
 * No line goes to Matomo's "screen" writer, which is the default one. It turns a log line into a
 * notification in the session of whoever made the request, and that can be an anonymous visitor who
 * asked for a password reset. These lines name the tenant and the sender mailbox.
 */
class MatomoLogger implements LoggerInterface
{
    /** @var MatomoLoggerInterface */
    private $logger;

    /**
     * @param MatomoLoggerInterface $logger
     */
    public function __construct(MatomoLoggerInterface $logger)
    {
        $this->logger = $logger;
    }

    /**
     * {@inheritdoc}
     */
    public function error($message)
    {
        $this->logger->error('{message}', $this->context($message));

        // With "screen" as the only writer Matomo keeps no log at all, and a failure nobody can look
        // up is a failure swallowed. Errors only: the forced-From warning can accompany every email.
        if (array_diff($this->getConfiguredWriters(), array('screen')) === array()) {
            $this->writeToPhpErrorLog($message);
        }
    }

    /**
     * {@inheritdoc}
     */
    public function warning($message)
    {
        $this->logger->warning('{message}', $this->context($message));
    }

    /**
     * {@inheritdoc}
     */
    public function info($message)
    {
        $this->logger->info('{message}', $this->context($message));
    }

    /**
     * @return string[] The [log] log_writers setting.
     */
    protected function getConfiguredWriters()
    {
        $log = Config::getInstance()->log;

        return isset($log['log_writers']) ? array_map('trim', (array) $log['log_writers']) : array();
    }

    /**
     * @param string $message
     * @return void
     */
    protected function writeToPhpErrorLog($message)
    {
        error_log($message);
    }

    /**
     * @param string $message
     * @return array
     */
    private function context($message)
    {
        return array('message' => $message, 'ignoreInScreenWriter' => true);
    }
}
