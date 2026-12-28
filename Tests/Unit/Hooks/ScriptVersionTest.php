<?php
namespace EWW\Dpf\Tests\Unit\Hooks;

/*
 * This file is part of the TYPO3 CMS project.
 *
 * It is free software; you can redistribute it and/or modify it under
 * the terms of the GNU General Public License, either version 2
 * of the License, or any later version.
 *
 * For the full copyright and license information, please read the
 * LICENSE.txt file that was distributed with this source code.
 *
 * The TYPO3 project - inspiring people to share!
 */

use EWW\Dpf\Hooks\ScriptVersion;
use PHPUnit\Framework\TestCase;

class ScriptVersionTest extends TestCase
{
    /**
     * Runs the hook with a stand-in for the TYPO3 page renderer.
     *
     * @param string $module RequireJS module that the page loads
     * @return array Configuration that the hook added
     */
    private function runHook(string $module): array
    {
        $pageRenderer = new class {
            public $added = [];

            public function getRequireJsConfig(string $scope = null): array
            {
                if ($scope !== 'config') {
                    return [];
                }
                return ['urlArgs' => 'bust=core'];
            }

            public function addRequireJsConfiguration(array $configuration)
            {
                $this->added = $configuration;
            }
        };
        $hook = new class extends ScriptVersion {
            protected function getVersion(): string
            {
                return '3.2.28';
            }
        };
        $params = ['jsInline' => ['RequireJS-Module-' . $module => ['code' => '']]];
        $hook->addToScriptUrls($params, $pageRenderer);

        return $pageRenderer->added;
    }

    public function testAddsTheVersionAndKeepsTheTypo3Argument(): void
    {
        $this->assertSame(['urlArgs' => 'bust=core&dpf=3.2.28'], $this->runHook('TYPO3/CMS/Dpf/QucosaBe'));
    }

    public function testLeavesOtherBackendPagesAlone(): void
    {
        $this->assertSame([], $this->runHook('TYPO3/CMS/Backend/ContextMenu'));
    }
}
