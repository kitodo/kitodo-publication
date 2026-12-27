<?php
namespace EWW\Dpf\Plugins\Metadata;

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
/**
 * Replaces the plugin of the viewer, see ext_localconf.php. The class name must stay
 * "Metadata": the viewer derives the names of its settings, texts and template from it.
 */
class Metadata extends \Kitodo\Dlf\Plugin\Metadata
{
    use \EWW\Dpf\Plugins\LoadsOwnDocument;
}
