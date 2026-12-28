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
 * Editors can enter the web address of a file. This server and Fedora fetch it,
 * so it must not reach local files or internal services.
 */
class RemoteUrl
{
    const TIMEOUT = 5;
    const MAX_REDIRECTS = 4;

    public static function isAllowed(string $url): bool
    {
        return self::resolve($url) !== null;
    }

    /**
     * Asks for a remote file without downloading it.
     *
     * @return array|null HTTP status code and content type, null if the address is not allowed
     */
    public static function probe(string $url): ?array
    {
        for ($i = 0; $i <= self::MAX_REDIRECTS; $i++) {
            $target = self::resolve($url);
            if ($target === null) {
                return null;
            }

            $ch = curl_init($url);
            curl_setopt_array($ch, [
                CURLOPT_TIMEOUT => self::TIMEOUT,
                // Connect to the checked address, a second lookup could give another one
                CURLOPT_RESOLVE => [$target],
                // Redirects are followed here, because each target needs the check
                CURLOPT_FOLLOWLOCATION => false,
                // Stop at the first byte of the file. curl gives the target of a redirect only after its body.
                CURLOPT_WRITEFUNCTION => function ($ch, $data) {
                    if (intdiv(curl_getinfo($ch, CURLINFO_HTTP_CODE), 100) === 3) {
                        return strlen($data);
                    }
                    return 0;
                },
            ]);
            curl_exec($ch);
            $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $contentType = self::mediaType((string)curl_getinfo($ch, CURLINFO_CONTENT_TYPE));
            $redirect = (string)curl_getinfo($ch, CURLINFO_REDIRECT_URL);
            curl_close($ch);

            if ($redirect === '') {
                return ['status' => $status, 'contentType' => $contentType];
            }
            $url = $redirect;
        }

        // Too many redirects, the last target is not checked
        return null;
    }

    /**
     * The remote server chooses this text and it becomes part of a header for Fedora.
     */
    public static function mediaType(string $header): string
    {
        $type = trim(explode(';', $header)[0]);
        if (preg_match('/^[\w.+-]+\/[\w.+-]+$/D', $type)) {
            return $type;
        }
        return 'application/octet-stream';
    }

    /**
     * @return string|null "host:port:address" for curl, null if the address is not allowed
     */
    private static function resolve(string $url): ?string
    {
        // The address becomes part of a header for Fedora
        if (preg_match('/[\x00-\x20\x7F\\\\<>"]/', $url)) {
            return null;
        }

        $parts = parse_url($url);
        if (!is_array($parts) || empty($parts['host']) || isset($parts['user'])) {
            return null;
        }

        $defaultPorts = ['http' => 80, 'https' => 443];
        $port = $defaultPorts[strtolower($parts['scheme'] ?? '')] ?? null;
        // Internal services such as Fedora and Elasticsearch use other ports
        if ($port === null || ($parts['port'] ?? $port) !== $port) {
            return null;
        }

        $address = self::publicAddress($parts['host']);
        if ($address === null) {
            return null;
        }
        return $parts['host'] . ':' . $port . ':' . $address;
    }

    /**
     * ponytail: IPv4 only, add AAAA lookups if an IPv6-only host is ever used
     */
    private static function publicAddress(string $host): ?string
    {
        $addresses = gethostbynamel($host);
        if (empty($addresses)) {
            return null;
        }
        foreach ($addresses as $address) {
            $public = filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE);
            if ($public === false) {
                return null;
            }
        }
        return $addresses[0];
    }
}
