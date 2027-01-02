<?php
namespace EWW\Dpf\Tests\Unit\Services\Transfer;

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

use EWW\Dpf\Services\Transfer\DocumentTransferManager;
use PHPUnit\Framework\TestCase;

/**
 * Testable subclass — overrides fetchFindObjectsXml so no HTTP call is made.
 */
class TestableDocumentTransferManager extends DocumentTransferManager
{
    private $findObjectsResponse = false;

    /** @var string[] */
    public $findObjectsUrls = [];

    public function setRepositories($documentRepository, $objectManager): void
    {
        $this->documentRepository = $documentRepository;
        $this->objectManager = $objectManager;
    }

    public function setFindObjectsResponse($response): void
    {
        $this->findObjectsResponse = $response;
    }

    protected function fetchFindObjectsXml(string $url)
    {
        $this->findObjectsUrls[] = $url;
        return $this->findObjectsResponse;
    }

    public function callResolveFedoraPid(string $urn): ?string
    {
        return $this->resolveFedoraPid($urn);
    }
}

class DocumentTransferManagerTest extends TestCase
{
    private TestableDocumentTransferManager $manager;

    protected function setUp(): void
    {
        $this->manager = new TestableDocumentTransferManager();

        // Minimal stub — getFedoraHost() just needs to return a non-empty string
        $clientConfig = new class {
            public function getFedoraHost(): string { return 'localhost:8080'; }
        };

        $ref = new \ReflectionProperty(DocumentTransferManager::class, 'clientConfigurationManager');
        $ref->setAccessible(true);
        $ref->setValue($this->manager, $clientConfig);
    }

    // ── Fixture builders ──────────────────────────────────────────────────

    private function findObjectsXml(array $objects): string
    {
        $fields = '';
        foreach ($objects as ['pid' => $pid, 'identifier' => $identifier]) {
            $fields .= sprintf(
                '<objectFields><pid>%s</pid><identifier>%s</identifier></objectFields>',
                htmlspecialchars($pid),
                htmlspecialchars($identifier)
            );
        }
        return sprintf(
            '<?xml version="1.0" encoding="UTF-8"?>'
            . '<result xmlns="http://www.fedora.info/definitions/1/0/types/">'
            . '<resultList>%s</resultList>'
            . '</result>',
            $fields
        );
    }

    // ── Tests ─────────────────────────────────────────────────────────────

    public function testSingleResultExactMatch(): void
    {
        $urn = 'urn:nbn:de:bsz:14-qucosa2-1000895';
        $this->manager->setFindObjectsResponse($this->findObjectsXml([
            ['pid' => 'qucosa:42', 'identifier' => $urn],
        ]));

        self::assertSame('qucosa:42', $this->manager->callResolveFedoraPid($urn));
    }

    /**
     * Core regression: terms= returns parent + children that reference the parent URN.
     * We must return the parent's PID, not null.
     */
    public function testMultipleResultsOnlyParentHasExactIdentifierMatch(): void
    {
        $parentUrn = 'urn:nbn:de:bsz:14-qucosa2-1000895';
        $this->manager->setFindObjectsResponse($this->findObjectsXml([
            ['pid' => 'qucosa:42', 'identifier' => $parentUrn],
            ['pid' => 'qucosa:100', 'identifier' => 'urn:nbn:de:bsz:14-qucosa2-1001001'],
            ['pid' => 'qucosa:101', 'identifier' => 'urn:nbn:de:bsz:14-qucosa2-1001002'],
        ]));

        self::assertSame('qucosa:42', $this->manager->callResolveFedoraPid($parentUrn));
    }

    public function testNoExactMatchReturnsNull(): void
    {
        $urn = 'urn:nbn:de:bsz:14-qucosa2-1000895';
        $this->manager->setFindObjectsResponse($this->findObjectsXml([
            ['pid' => 'qucosa:100', 'identifier' => 'urn:nbn:de:bsz:14-qucosa2-1001001'],
            ['pid' => 'qucosa:101', 'identifier' => 'urn:nbn:de:bsz:14-qucosa2-1001002'],
        ]));

        self::assertNull($this->manager->callResolveFedoraPid($urn));
    }

    public function testHttpFailureReturnsNull(): void
    {
        $this->manager->setFindObjectsResponse(false);

        self::assertNull($this->manager->callResolveFedoraPid('urn:nbn:de:bsz:14-qucosa2-1000895'));
    }

    public function testEmptyResponseReturnsNull(): void
    {
        $this->manager->setFindObjectsResponse('');

        self::assertNull($this->manager->callResolveFedoraPid('urn:nbn:de:bsz:14-qucosa2-1000895'));
    }

    public function testMalformedXmlReturnsNull(): void
    {
        $this->manager->setFindObjectsResponse('not valid < xml >>');

        self::assertNull($this->manager->callResolveFedoraPid('urn:nbn:de:bsz:14-qucosa2-1000895'));
    }

    public function testEmptyResultListReturnsNull(): void
    {
        $this->manager->setFindObjectsResponse(
            '<?xml version="1.0" encoding="UTF-8"?>'
            . '<result xmlns="http://www.fedora.info/definitions/1/0/types/">'
            . '<resultList></resultList>'
            . '</result>'
        );

        self::assertNull($this->manager->callResolveFedoraPid('urn:nbn:de:bsz:14-qucosa2-1000895'));
    }

    public function testClientConfigurationManagerNullReturnsNull(): void
    {
        $manager = new TestableDocumentTransferManager();
        // clientConfigurationManager not set — remains null (default PHP uninitialized)
        $ref = new \ReflectionProperty(DocumentTransferManager::class, 'clientConfigurationManager');
        $ref->setAccessible(true);
        $ref->setValue($manager, null);

        self::assertNull($manager->callResolveFedoraPid('urn:nbn:de:bsz:14-qucosa2-1000895'));
    }

    public function deleteStates(): array
    {
        return ['delete' => [''], 'inactivate' => ['inactivate'], 'revert' => ['revert']];
    }

    /**
     * @dataProvider deleteStates
     */
    public function testChangeOfStateClearsTheParent(string $state): void
    {
        $urn = 'urn:nbn:de:bsz:14-qucosa2-1000895';
        $xml = '<mods:mods xmlns:mods="http://www.loc.gov/mods/v3"><mods:relatedItem type="series">'
            . '<mods:identifier type="urn">' . $urn . '</mods:identifier></mods:relatedItem></mods:mods>';

        self::assertTrue($this->deleteDocument($xml, $state, true));
        self::assertCount(1, $this->manager->findObjectsUrls);
        self::assertStringContainsString(rawurlencode($urn), $this->manager->findObjectsUrls[0]);
    }

    /**
     * @dataProvider deleteStates
     */
    public function testChangeOfStateSucceedsWithUnreadableMods(string $state): void
    {
        self::assertTrue($this->deleteDocument('not valid < xml >>', $state, true));
    }

    public function testFailedDeleteDoesNotClearTheParent(): void
    {
        self::assertFalse($this->deleteDocument('<mods/>', '', false));
        self::assertSame([], $this->manager->findObjectsUrls);
    }

    private function deleteDocument(string $xml, string $state, bool $remoteResult): bool
    {
        if (!class_exists('TYPO3\CMS\Extbase\DomainObject\AbstractEntity')) {
            eval('namespace TYPO3\CMS\Extbase\DomainObject; class AbstractEntity {}');
        }
        $repository = new class($remoteResult) {
            private $result;
            public function __construct(bool $result) { $this->result = $result; }
            public function delete($document, $state) { return $this->result; }
            public function update($document) {}
            public function remove($document) {}
        };
        $objectManager = new class($repository) {
            private $repository;
            public function __construct($repository) { $this->repository = $repository; }
            public function get($class) { return $this->repository; }
        };
        $document = new class($xml) {
            private $xml;
            public function __construct(string $xml) { $this->xml = $xml; }
            public function getXmlData() { return $this->xml; }
            public function getObjectIdentifier() { return 'qucosa:100'; }
            public function setTransferStatus($status) {}
            public function setState($state) {}
        };
        $this->manager->setRepositories($repository, $objectManager);
        $this->manager->setRemoteRepository($repository);

        return $this->manager->delete($document, $state);
    }
}
