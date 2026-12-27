<?php
namespace EWW\Dpf\Security;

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
 * Signed, expiring access to one unpublished document: "{expiry}-{hmac}".
 *
 * Only the backoffice may generate tokens. Public pages pass on the token they
 * were called with: they show METS from any address, so the document number in
 * it proves nothing.
 */
class PreviewToken
{
    /** 24 hours: a list in the backoffice can stay open for a working day. */
    const TTL = 86400;

    public static function generate(string $qid, int $now = null): string
    {
        $expiry = ($now ?? time()) + self::TTL;
        return $expiry . '-' . self::sign($qid, (string)$expiry);
    }

    /**
     * @param mixed $token Unchecked value from the request
     */
    public static function validate($token, string $qid): bool
    {
        if (!is_string($token) || !preg_match('/^(\d{1,12})-([0-9a-f]{64})$/D', $token, $parts)) {
            return false;
        }
        $signature = self::sign($qid, $parts[1]);
        return $signature !== '' && hash_equals($signature, $parts[2]) && time() <= (int)$parts[1];
    }

    /**
     * Read the token from the address of a preview document.
     *
     * @param mixed $url Unchecked value from the request
     */
    public static function fromUrl($url): string
    {
        $token = self::parameters($url)['deliverInactive'] ?? '';
        if (!is_string($token)) {
            return '';
        }
        return $token;
    }

    /**
     * Check if the address is a preview from the backoffice. Only for display, it proves no access.
     *
     * @param mixed $url Unchecked value from the request
     */
    public static function isPreviewUrl($url): bool
    {
        return (self::parameters($url)['action'] ?? '') === 'preview';
    }

    /** @return array The tx_dpf parameters of the address */
    private static function parameters($url): array
    {
        if (!is_string($url)) {
            return [];
        }
        parse_str((string)parse_url($url, PHP_URL_QUERY), $query);
        return (array)($query['tx_dpf'] ?? []);
    }

    /** The TYPO3 encryption key never leaves the server, unlike deliverInactiveSecretKey. */
    private static function sign(string $qid, string $expiry): string
    {
        $key = (string)($GLOBALS['TYPO3_CONF_VARS']['SYS']['encryptionKey'] ?? '');
        if ($key === '') {
            return '';
        }
        return hash_hmac('sha256', 'dpf-preview|' . $qid . '|' . $expiry, $key);
    }
}
