<?php
namespace EWW\Dpf\Tests\Unit\Controller;

use EWW\Dpf\Controller\DocumentFormController;
use EWW\Dpf\Domain\Model\Document;
use EWW\Dpf\Domain\Model\DocumentForm;
use EWW\Dpf\Domain\Repository\DocumentRepository;
use EWW\Dpf\Helper\DocumentMapper;
use EWW\Dpf\Security\AuthorizationChecker;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use TYPO3\CMS\Extbase\Object\ObjectManager;

/**
 * DocumentMapper::getDocument() already queues changes of the files, so the
 * rights must be checked before it is called.
 */
class DocumentFormControllerTest extends TestCase
{
    /** @dataProvider refusedRequests */
    public function testRefusedDocumentIsNotTouched(string $action, bool $exists): void
    {
        $document = null;
        if ($exists) {
            $document = $this->createMock(Document::class);
        }
        $repository = $this->createMock(DocumentRepository::class);
        $repository->method('findByUid')->with(5)->willReturn($document);
        $checker = $this->createMock(AuthorizationChecker::class);
        $checker->method('isGranted')->willReturn(false);
        $mapper = $this->createMock(DocumentMapper::class);
        $mapper->expects($this->never())->method('getDocument');
        $objectManager = $this->createMock(ObjectManager::class);
        $objectManager->method('get')->willReturn($mapper);
        $form = $this->createMock(DocumentForm::class);
        $form->method('getDocumentUid')->willReturn(5);

        $controller = $this->getMockBuilder(DocumentFormController::class)
            ->disableOriginalConstructor()->setMethods(['denyEdit'])->getMock();
        $controller->expects($this->once())->method('denyEdit');
        $properties = [
            'documentRepository' => $repository,
            'authorizationChecker' => $checker,
            'documentMapper' => $mapper,
            'objectManager' => $objectManager,
        ];
        foreach ($properties as $name => $value) {
            $property = new ReflectionProperty(DocumentFormController::class, $name);
            $property->setAccessible(true);
            $property->setValue($controller, $value);
        }

        $controller->$action($form);
    }

    public function refusedRequests(): array
    {
        return [
            'update without rights' => ['updateAction', true],
            'update of an unknown document' => ['updateAction', false],
            'edit without rights' => ['editAction', true],
            'edit of an unknown document' => ['editAction', false],
        ];
    }
}
