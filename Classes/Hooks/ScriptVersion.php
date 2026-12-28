<?php
namespace EWW\Dpf\Hooks;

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

use TYPO3\CMS\Core\Utility\ExtensionManagementUtility;

/**
 * Adds the dpf version to the script addresses on dpf backend pages.
 *
 * TYPO3 changes these addresses only with its own version, and browsers keep scripts for a year.
 * Without this, editors would still use the old script after a dpf release.
 */
class ScriptVersion
{
    /**
     * Hook "render-preProcess" of the TYPO3 page renderer
     *
     * @param array $params
     * @param \TYPO3\CMS\Core\Page\PageRenderer $pageRenderer
     */
    public function addToScriptUrls(array $params, $pageRenderer)
    {
        if (!isset($params['jsInline']['RequireJS-Module-TYPO3/CMS/Dpf/QucosaBe'])) {
            return;
        }

        $urlArgs = $pageRenderer->getRequireJsConfig('config')['urlArgs'];
        $pageRenderer->addRequireJsConfiguration(['urlArgs' => $urlArgs . '&dpf=' . $this->getVersion()]);
    }

    protected function getVersion(): string
    {
        return ExtensionManagementUtility::getExtensionVersion('dpf');
    }
}
