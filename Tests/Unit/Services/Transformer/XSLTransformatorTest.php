<?php
namespace EWW\Dpf\Tests\Unit\Services\Transformer;

use EWW\Dpf\Domain\Model\Document;
use EWW\Dpf\Domain\Model\DocumentType;
use EWW\Dpf\Services\Transformer\XSLTransformator;
use PHPUnit\Framework\TestCase;

class XSLTransformatorTest extends TestCase
{
    /**
     * @test
     */
    public function passesTheObjectIdentifierOfAMigratedDocument()
    {
        $params = $this->outputParams('qucosa-75573');

        $this->assertSame('qucosa-75573', $params['object_identifier']);
        $this->assertSame('UBL-21-927', $params['process_number']);
    }

    /**
     * @test
     */
    public function passesAnEmptyObjectIdentifierForANewDocument()
    {
        $this->assertSame('', $this->outputParams(null)['object_identifier']);
    }

    private function outputParams(?string $objectIdentifier): array
    {
        $documentType = $this->createMock(DocumentType::class);
        $documentType->method('getName')->willReturn('article');

        $document = $this->createMock(Document::class);
        $document->method('getDocumentType')->willReturn($documentType);
        $document->method('getProcessNumber')->willReturn('UBL-21-927');
        $document->method('getObjectIdentifier')->willReturn($objectIdentifier);

        return (new XSLTransformator())->getOutputParams($document, 'ubl', 'qucosa');
    }
}
