<?php
namespace EWW\Dpf\Services;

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
use EWW\Dpf\Helper\XPath;
use RuntimeException;

/**
 * Moves a published document to another client.
 *
 * Changes the provider in MODS, the collection in RELS-EXT and the owner of the Fedora object.
 */
class ClientMove
{
    const MIME_TYPES = ['MODS' => 'application/mods+xml', 'RELS-EXT' => 'text/xml'];

    const PROVIDER = '//mods:name[@type="corporate"][mods:role/mods:roleTerm="prv"]';

    private $objects;
    private $login;

    public function __construct(string $fedoraHost, string $user, string $password)
    {
        $this->objects = 'http://' . $fedoraHost . '/fedora/objects/';
        $this->login = $user . ':' . $password;
    }

    /** @throws RuntimeException */
    public function owner(string $pid): string
    {
        $owner = $this->load($this->request('GET', $pid, ['format' => 'xml']))
            ->getElementsByTagName('objOwnerId')->item(0);
        if ($owner === null) {
            throw new RuntimeException('Fedora gives no owner for ' . $pid);
        }
        return $owner->nodeValue;
    }

    /**
     * @param array $from "owner" and "collection" of the current client
     * @param array $to "owner" and "collection" of the new client
     * @param array $fields Provider fields of the new client: mapping, mods_extension, default_value
     * @return array[] Changes as [field, old value, new value]
     * @throws RuntimeException if the document does not fit or a write fails. It is unchanged then.
     */
    public function move(string $pid, array $from, array $to, array $fields, bool $dryRun): array
    {
        $changes = [];
        $old = [];
        foreach (array_keys(self::MIME_TYPES) as $dsid) {
            $old[$dsid] = $this->request('GET', $pid . '/datastreams/' . $dsid . '/content');
        }
        $new = [
            'MODS' => $this->withProvider($old['MODS'], $fields, $changes),
            'RELS-EXT' => $this->withCollection($old['RELS-EXT'], $from['collection'], $to['collection']),
        ];
        $changes[] = ['collection', $from['collection'], $to['collection']];
        $changes[] = ['owner', $from['owner'], $to['owner']];

        if ($dryRun) {
            return $changes;
        }

        $message = 'Move from client ' . $from['owner'] . ' to ' . $to['owner'];
        $touched = [];
        try {
            foreach ($new as $dsid => $xml) {
                $touched[] = $dsid;
                $this->write($pid, $dsid, $xml, $message);
            }
            // Last, because other services read the client from the owner
            $this->request('PUT', $pid, ['ownerId' => $to['owner'], 'logMessage' => $message]);
        } catch (RuntimeException $e) {
            foreach ($touched as $dsid) {
                try {
                    $this->write($pid, $dsid, $old[$dsid], 'Undo: ' . $message);
                } catch (RuntimeException $undo) {
                    throw new RuntimeException(
                        $e->getMessage() . '. RESTORE ' . $dsid . ' BY HAND: ' . $undo->getMessage(), 0, $e
                    );
                }
            }
            // A timeout can hide a successful write
            if ($this->owner($pid) !== $from['owner']) {
                $this->request('PUT', $pid, ['ownerId' => $from['owner'], 'logMessage' => 'Undo: ' . $message]);
            }
            throw $e;
        }
        return $changes;
    }

    private function write(string $pid, string $dsid, string $xml, string $message)
    {
        $query = ['mimeType' => self::MIME_TYPES[$dsid], 'logMessage' => $message];
        $this->request('PUT', $pid . '/datastreams/' . $dsid, $query, $xml);
    }

    private function withCollection(string $xml, string $from, string $to): string
    {
        $dom = $this->load($xml);
        $rdf = 'http://www.w3.org/1999/02/22-rdf-syntax-ns#';
        foreach ($dom->getElementsByTagNameNS('info:fedora/fedora-system:def/relations-external#', 'isMemberOfCollection') as $node) {
            if ($node->getAttributeNS($rdf, 'resource') === 'info:fedora/' . $from) {
                $node->setAttributeNS($rdf, 'rdf:resource', 'info:fedora/' . $to);
                return $dom->saveXML();
            }
        }
        throw new RuntimeException('The document is not in the collection ' . $from);
    }

    private function withProvider(string $xml, array $fields, array &$changes): string
    {
        $dom = $this->load($xml);
        $xpath = XPath::create($dom);
        $names = $xpath->query(self::PROVIDER);
        if ($names->length !== 1) {
            throw new RuntimeException('Expected one provider in MODS, found ' . $names->length);
        }
        $name = $names->item(0);
        $corporation = null;
        foreach ($xpath->query('//mods:extension/slub:info/slub:corporation') as $node) {
            if ($node instanceof \DOMElement && $name instanceof \DOMElement && $node->getAttribute('ref') !== '' && $node->getAttribute('ref') === $name->getAttribute('ID')) {
                $corporation = $node;
            }
        }
        if (!$name instanceof \DOMElement || $corporation === null) {
            throw new RuntimeException('The provider in MODS has no slub:corporation');
        }

        $values = ['/mods:namePart' => '', '/mods:nameIdentifier[@type="gnd"]' => ''];
        foreach ($corporation->attributes as $attribute) {
            if ($attribute->nodeName !== 'ref') {
                $values['@' . $attribute->nodeName] = '';
            }
        }
        foreach ($fields as $field) {
            if (strpos($field['mapping'], 'mods:roleTerm') === false) {
                $values[$field['mapping']] = trim($field['default_value']);
            }
        }
        if ($values['/mods:namePart'] === '') {
            throw new RuntimeException('The new client has no provider name in its form');
        }

        foreach ($values as $mapping => $value) {
            if ($mapping[0] === '@') {
                $before = $corporation->getAttribute(substr($mapping, 1));
                $corporation->setAttribute(substr($mapping, 1), $value);
                if ($value === '') {
                    $corporation->removeAttribute(substr($mapping, 1));
                }
            } else {
                $before = $this->setElement($xpath, $name, $mapping, $value);
            }
            if ($before !== $value) {
                $changes[] = [$mapping, $before, $value];
            }
        }
        return $dom->saveXML();
    }

    /** @return string The old value */
    private function setElement(\DOMXPath $xpath, \DOMElement $name, string $mapping, string $value): string
    {
        if (!preg_match('#^/mods:(\w+)(?:\[@type="(\w+)"\])?$#', $mapping, $match)) {
            throw new RuntimeException('Unknown mapping of a provider field: ' . $mapping);
        }
        $nodes = $xpath->query('.' . $mapping, $name);
        if ($nodes->length > 1) {
            throw new RuntimeException('The provider in MODS has more than one ' . $mapping);
        }
        $node = $nodes->item(0);
        if ($node === null) {
            if ($value === '') {
                return '';
            }
            $prefix = '';
            if ((string)$name->prefix !== '') {
                $prefix = $name->prefix . ':';
            }
            $node = $name->appendChild($name->ownerDocument->createElementNS($name->namespaceURI, $prefix . $match[1]));
            if (isset($match[2])) {
                $node->setAttribute('type', $match[2]);
            }
        }
        $before = $node->textContent;
        $node->textContent = $value;
        if ($value === '') {
            $name->removeChild($node);
        }
        return $before;
    }

    private function load(string $xml): \DOMDocument
    {
        $dom = new \DOMDocument('1.0', 'UTF-8');
        if ($xml === '' || !XPath::loadXml($dom, $xml)) {
            throw new RuntimeException('Fedora gives no valid XML');
        }
        return $dom;
    }

    /** @throws RuntimeException */
    protected function request(string $method, string $path, array $query = [], string $body = ''): string
    {
        $url = $this->objects . $path;
        if ($query) {
            $url .= '?' . http_build_query($query);
        }
        $options = [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_USERPWD => $this->login,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT => 90,
        ];
        if ($body !== '') {
            $options[CURLOPT_POSTFIELDS] = $body;
            $options[CURLOPT_HTTPHEADER] = ['Content-Type: ' . $query['mimeType']];
        }
        $curl = curl_init($url);
        curl_setopt_array($curl, $options);
        $answer = curl_exec($curl);
        $status = curl_getinfo($curl, CURLINFO_HTTP_CODE);
        $error = curl_error($curl);
        curl_close($curl);
        if ($answer === false || $status < 200 || $status > 299) {
            throw new RuntimeException('Fedora: ' . $method . ' ' . $path . ' gives HTTP ' . $status . ' ' . $error);
        }
        return $answer;
    }
}
