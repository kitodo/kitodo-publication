<?php
namespace EWW\Dpf\Helper;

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
 * Lets nginx send a Fedora file, so that the PHP worker is free after the access check.
 */
class AccelRedirect
{
    /**
     * Build the internal nginx path (X-Accel-Redirect) for a Fedora URI.
     *
     * @param string $contentUri Full URI of the file in Fedora
     * @param string $prefix     Internal nginx location, empty if the web server offers no handover
     * @param string $fedoraHost Fedora host as configured, with optional port
     * @return string Internal path, or an empty string if PHP must send the file itself
     */
    public static function path(string $contentUri, string $prefix, string $fedoraHost): string
    {
        $prefix = rtrim($prefix, '/');
        $fedoraHost = rtrim($fedoraHost, '/');
        if ($prefix === '' || $fedoraHost === '') {
            return '';
        }

        $base = 'http://' . $fedoraHost . '/';
        if (strpos($contentUri, $base) !== 0) {
            return '';
        }

        $path = substr($contentUri, strlen($base));
        // nginx decodes the path, so check the decoded form too
        if (preg_match('/[\x00-\x1F\x7F]|\.\./', $path . rawurldecode($path))) {
            return '';
        }

        return $prefix . '/' . $path;
    }
}
