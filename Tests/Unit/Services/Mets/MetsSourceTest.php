<?php

namespace EWW\Dpf\Tests\Unit\Services\Mets;

use EWW\Dpf\Configuration\ClientConfigurationManager;
use EWW\Dpf\Domain\Model\Document;
use EWW\Dpf\Domain\Repository\DocumentRepository;
use EWW\Dpf\Domain\Workflow\DocumentWorkflow;
use EWW\Dpf\Services\Mets\MetsCache;
use EWW\Dpf\Services\Mets\MetsSource;
use PHPUnit\Framework\TestCase;

/**
 * The landing page and the API get their METS here. Both rely on the state check.
 */
class MetsSourceTest extends TestCase
{
    const URI = 'http://mets/?pid=$pid&supplement=yes';

    public function testLoadsTheMetsOfAnActiveDocument(): void
    {
        $source = $this->source(null, DocumentWorkflow::REMOTE_STATE_ACTIVE);

        $this->assertSame('<mets/>', $source->forDocument('qucosa-1', self::URI, false));
        $this->assertSame(['http://mets/?pid=qucosa-1&supplement=yes'], $source->loaded);
    }

    public function testUsesTheObjectIdentifierOfAProcessNumber(): void
    {
        $document = $this->createMock(Document::class);
        $document->method('getObjectIdentifier')->willReturn('qucosa-1');
        $source = $this->source($document, DocumentWorkflow::REMOTE_STATE_ACTIVE);

        $source->forDocument('UBL-26-1', self::URI, false);
        $this->assertSame(['http://mets/?pid=qucosa-1&supplement=yes'], $source->loaded);
    }

    /**
     * @dataProvider hiddenStateProvider
     */
    public function testRefusesAHiddenDocumentBeforeTheMetsIsLoaded(string $state): void
    {
        $source = $this->source(null, $state);
        try {
            $source->forDocument('qucosa-1', self::URI, false);
            $this->fail('The document must be refused');
        } catch (\Exception $exception) {
            $this->assertSame(403, $exception->getCode());
        }
        $this->assertSame([], $source->loaded);
    }

    /**
     * @dataProvider hiddenStateProvider
     */
    public function testAPreviewTokenOpensAHiddenDocument(string $state): void
    {
        $this->assertSame('<mets/>', $this->source(null, $state)->forDocument('qucosa-1', self::URI, true));
    }

    public function hiddenStateProvider(): array
    {
        return [
            'inactive' => [DocumentWorkflow::REMOTE_STATE_INACTIVE],
            'deleted' => [DocumentWorkflow::REMOTE_STATE_DELETED],
        ];
    }

    public function testReadsTheStateAgainForEveryRequest(): void
    {
        $source = $this->source(null, DocumentWorkflow::REMOTE_STATE_ACTIVE);
        $source->forDocument('qucosa-1', self::URI, false);

        $source->state = DocumentWorkflow::REMOTE_STATE_INACTIVE;
        $this->expectExceptionCode(403);
        $source->forDocument('qucosa-1', self::URI, false);
    }

    public function testUnknownLocalDocument(): void
    {
        $this->expectExceptionCode(404);
        $this->source(null, '')->forDocument('123', self::URI, true);
    }

    public function testLocalDocumentNeedsAToken(): void
    {
        $document = $this->createMock(Document::class);
        $document->method('getObjectIdentifier')->willReturn('');
        $document->method('getRemoteState')->willReturn(DocumentWorkflow::REMOTE_STATE_NONE);

        $this->expectExceptionCode(403);
        $this->source($document, '')->forDocument('123', self::URI, false);
    }

    public function testMissingSettingIsAServerError(): void
    {
        $this->expectExceptionCode(500);
        $this->source(null, DocumentWorkflow::REMOTE_STATE_ACTIVE)->forDocument('qucosa-1', '', false);
    }

    private function source(?Document $document, string $state): MetsSource
    {
        $repository = $this->createMock(DocumentRepository::class);
        $repository->method('findByIdentifier')->willReturn($document);
        $source = new class (
            $repository,
            $this->createMock(ClientConfigurationManager::class),
            $this->createMock(MetsCache::class)
        ) extends MetsSource {
            public $state;
            public $loaded = [];

            public function state(string $objectIdentifier): string
            {
                return $this->state;
            }

            public function load(string $uri, string $objectIdentifier): string
            {
                $this->loaded[] = $uri;
                return '<mets/>';
            }
        };
        $source->state = $state;
        return $source;
    }
}
