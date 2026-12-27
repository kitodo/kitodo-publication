<?php
namespace EWW\Dpf\Plugins;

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
use EWW\Dpf\Services\LandingPageDocument;

/**
 * For plugins based on the viewer (dlf): the viewer fetches any address in tx_dlf[id].
 * This replacement shows only our own documents and needs no request to our own server.
 */
trait LoadsOwnDocument
{
    protected function loadDocument()
    {
        if (empty($this->piVars['id']) || empty($this->conf['pages'])) {
            return;
        }

        $settings = $GLOBALS['TSFE']->tmpl->setup['plugin.']['tx_dpf.']['settings.'] ?? [];
        $document = LandingPageDocument::get($this->piVars['id'], $settings);
        if ($document === null) {
            return;
        }
        $this->doc = $document;
        $this->doc->cPid = $this->conf['pages'];
    }
}
