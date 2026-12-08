<?php

/**
 * Missivus — send Matomo email through the Microsoft Graph API.
 *
 * @link    https://github.com/Solvetus/missivus-matomo
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

namespace Piwik\Plugins\Missivus\tests\Unit;

use PHPUnit\Framework\TestCase;
use Piwik\Plugins\Diagnostics\Diagnostic\DiagnosticResult;
use Piwik\Plugins\Missivus\Diagnostic\PhpSecurityReleaseCheck;

require_once __DIR__ . '/../Framework/PiwikStubs.php';
require_once __DIR__ . '/../Framework/Doubles.php';
require_once __DIR__ . '/../../Diagnostic/PhpSecurityReleaseCheck.php';

/**
 * @group Missivus
 */
class PhpSecurityReleaseCheckTest extends TestCase
{
    public function testAVersionBelowItsBranchsPatchedReleaseIsAWarning()
    {
        $versions = array('8.3.0', '8.3.36', '8.4.27', '8.5.12', '8.6.0RC1', '8.3.6-1ubuntu1.24.04.5', '8.2.36', '8.1.34');

        foreach ($versions as $version) {
            $result = $this->check($version);

            $this->assertSame(DiagnosticResult::STATUS_WARNING, $result->getStatus(), $version . ' warns, and never fails');
            $this->assertSame(
                'PHP ' . $version . ' may be missing the November 2026 security fixes. Distributions often backport'
                . ' fixes without changing the version number — confirm with your host.',
                $result->getItems()[0]->getComment()
            );
        }
    }

    public function testAPatchedVersionIsOk()
    {
        foreach (array('8.3.37', '8.3.38', '8.4.28', '8.4.28-1+deb13u1', '8.5.13', '8.6.0', '8.6.1', '8.7.0', '9.0.0') as $version) {
            $result = $this->check($version);

            $this->assertSame(DiagnosticResult::STATUS_OK, $result->getStatus(), $version);
            $this->assertSame($version, $result->getItems()[0]->getComment());
        }
    }

    public function testItChecksTheRunningPhpByDefault()
    {
        $results = (new PhpSecurityReleaseCheck())->execute();

        $this->assertCount(1, $results);
        $this->assertStringContainsString(PHP_VERSION, $results[0]->getItems()[0]->getComment());
    }

    /**
     * @param string $version
     * @return DiagnosticResult
     */
    private function check($version)
    {
        return (new PhpSecurityReleaseCheck($version))->execute()[0];
    }
}
