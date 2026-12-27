<?php
namespace EWW\Dpf\Tests\Unit\Configuration;

use PHPUnit\Framework\TestCase;

/**
 * TYPO3 evaluates TypoScript conditions on every request, also while it holds the page lock.
 */
class ApiAccessConditionTest extends TestCase
{
    /**
     * @param string $file
     * @return string
     */
    private function typoScript($file)
    {
        return file_get_contents(__DIR__ . '/../../../Configuration/TypoScript/' . $file);
    }

    public function testNoConditionNeedsAReverseDnsLookup()
    {
        $this->assertSame(
            0,
            preg_match('/^\s*\[.*hostname\s*=/mi', $this->typoScript('setup.txt')),
            'A hostname condition makes TYPO3 resolve the name of every visitor'
        );
    }

    public function testInternalActionsAreLimitedToConfiguredAddresses()
    {
        $this->assertSame(1, preg_match(
            '/^\[IP=devIP\]\[IP=\{\$plugin\.tx_dpf\.settings\.api\.allowedIps\}\]\s+'
            . 'plugin\.tx_dpf\.settings\.allowedActions \{\s+1 = mets\s+2 = preview\s+\}\s+\[end\]/m',
            $this->typoScript('setup.txt')
        ));
    }

    public function testOnlyTheLocalHostIsAllowedByDefault()
    {
        $this->assertSame(1, preg_match('/^\s*allowedIps = (.*)$/m', $this->typoScript('constants.txt'), $match));
        $this->assertSame('127.0.0.1,::1', trim($match[1]));
    }
}
