<?php

/**
 * Missivus — send Matomo email through the Microsoft Graph API.
 *
 * @link    https://github.com/Missivus/missivus-matomo
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

namespace Piwik\Plugins\Missivus\Diagnostic;

use Piwik\Plugins\Diagnostics\Diagnostic\Diagnostic;
use Piwik\Plugins\Diagnostics\Diagnostic\DiagnosticResult;

/**
 * A line in Matomo's System Check, which only superusers can open: does this PHP have the security
 * fixes released on 19 November 2026?
 *
 * A warning, never an error. Debian, Ubuntu and others backport fixes without changing the version
 * number, so an old number is a reason to ask, not proof of a problem. It is also why plugin.json
 * requires a PHP branch and not a patch release.
 */
class PhpSecurityReleaseCheck implements Diagnostic
{
    /** The first release of each PHP branch with the November 2026 fixes, oldest branch first. */
    const PATCHED_RELEASES = array('8.3' => '8.3.37', '8.4' => '8.4.28', '8.5' => '8.5.13', '8.6' => '8.6.0');

    /** @var string */
    private $phpVersion;

    /**
     * @param string $phpVersion
     */
    public function __construct($phpVersion = PHP_VERSION)
    {
        $this->phpVersion = (string) $phpVersion;
    }

    /**
     * @return DiagnosticResult[]
     */
    public function execute()
    {
        $label = 'Missivus: PHP security release';

        if ($this->isPatched()) {
            return array(DiagnosticResult::singleResult($label, DiagnosticResult::STATUS_OK, $this->phpVersion));
        }

        return array(DiagnosticResult::singleResult(
            $label,
            DiagnosticResult::STATUS_WARNING,
            'PHP ' . $this->phpVersion . ' may be missing the November 2026 security fixes. Distributions often backport'
            . ' fixes without changing the version number — confirm with your host.'
        ));
    }

    /**
     * @return bool
     */
    private function isPatched()
    {
        $branch = implode('.', array_slice(explode('.', $this->phpVersion), 0, 2));

        if (isset(self::PATCHED_RELEASES[$branch])) {
            return version_compare($this->phpVersion, self::PATCHED_RELEASES[$branch], '>=');
        }

        // Any later branch started out with the fixes; any earlier one never got them all.
        return version_compare($this->phpVersion, '8.6', '>');
    }
}
