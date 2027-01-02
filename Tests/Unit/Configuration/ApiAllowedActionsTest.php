<?php
namespace EWW\Dpf\Tests\Unit\Configuration;

use PHPUnit\Framework\TestCase;
use TYPO3\CMS\Core\TypoScript\Parser\TypoScriptParser;
use TYPO3\CMS\Core\Utility\GeneralUtility;

/**
 * METS contains the name and email address of the submitter. Only the addresses
 * in the constant "allowedIps" may request it.
 */
class ApiAllowedActionsTest extends TestCase
{
    public static function setUpBeforeClass(): void
    {
        // The TypoScript parser needs this TYPO3 constant
        if (!defined('LF')) {
            define('LF', "\n");
        }
    }

    /** @dataProvider clients */
    public function testMetsNeedsAnAllowedAddress(string $clientIp, string $allowedIps, bool $metsAllowed): void
    {
        $actions = $this->allowedActions($clientIp, $allowedIps);

        $this->assertSame($metsAllowed, in_array('mets', $actions, true));
        foreach (['preview', 'dataCite', 'attachment', 'zip'] as $action) {
            $this->assertContains($action, $actions);
        }
    }

    public function clients(): array
    {
        return [
            'address in a listed range' => ['192.0.2.7', '127.0.0.1,192.0.2.0/24', true],
            'IPv6 loopback' => ['::1', '127.0.0.1,::1', true],
            'other address' => ['198.51.100.1', '127.0.0.1,192.0.2.0/24', false],
            'empty list' => ['198.51.100.1', '', false],
        ];
    }

    private function allowedActions(string $clientIp, string $allowedIps): array
    {
        $setup = str_replace(
            '{$plugin.tx_dpf.settings.api.allowedIps}',
            $allowedIps,
            file_get_contents(__DIR__ . '/../../../Configuration/TypoScript/Api/setup.txt')
        );
        // Evaluates [ip("...")] the same way as the TYPO3 condition function
        $matcher = new class($clientIp) {
            private $clientIp;

            public function __construct(string $clientIp)
            {
                $this->clientIp = $clientIp;
            }

            public function match(string $condition): bool
            {
                if (!preg_match('/^\[ip\("([^"]*)"\)\]$/', $condition, $parts)) {
                    throw new \RuntimeException('Unexpected condition ' . $condition);
                }
                return (bool)GeneralUtility::cmpIP($this->clientIp, $parts[1]);
            }
        };
        $parser = new TypoScriptParser();
        // The setup copies the plugin from here
        $parser->setup = ['tt_content.' => ['list.' => ['20.' => ['dpf_getfile' => 'USER', 'dpf_getfile.' => []]]]];
        $parser->parse($setup, $matcher);

        return $parser->setup['plugin.']['tx_dpf_getfile.']['settings.']['allowedActions.'];
    }
}
