<?php
namespace EWW\Dpf\Tests\Unit\Controller;

use EWW\Dpf\Configuration\ClientConfigurationManager;
use EWW\Dpf\Controller\GetFileController;
use EWW\Dpf\Domain\Repository\DocumentRepository;
use EWW\Dpf\Services\Mets\MetsSource;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use ReflectionProperty;
use TYPO3\CMS\Core\Error\Http\ForbiddenException;
use TYPO3\CMS\Extbase\Mvc\Web\Request;
use TYPO3\CMS\Extbase\Mvc\Web\Response;

/**
 * Fedora ignores a part after "#", but the database lookup does not. With such an
 * identifier, the document was delivered without its embargo check.
 */
class GetFileControllerIdentifierTest extends TestCase
{
    /**
     * @dataProvider refusedProvider
     */
    public function testRefusesIdentifier(string $action, $qid): void
    {
        $this->expectException(\Exception::class);
        $this->expectExceptionCode(404);
        $this->initialize($action, $qid);
    }

    public function refusedProvider(): array
    {
        return [
            'zip with fragment'        => ['zip', 'qucosa-107457#x'],
            'attachment with fragment' => ['attachment', 'qucosa-107457#x'],
            'mets with fragment'       => ['mets', 'qucosa-107457#x'],
            'dataCite with fragment'   => ['dataCite', 'qucosa-107457#x'],
            'preview with fragment'    => ['preview', 'qucosa-107457#x'],
            'second parameter'         => ['zip', 'qucosa-107457&pid=qucosa-1'],
            'path'                     => ['zip', '../qucosa-107457'],
            'encoded twice'            => ['zip', 'qucosa-107457%23x'],
            'line break at the end'    => ['zip', "qucosa-107457\n"],
            'empty'                    => ['zip', ''],
            'list'                     => ['zip', ['qucosa-107457']],
        ];
    }

    /**
     * @dataProvider acceptedProvider
     */
    public function testAcceptsIdentifier(string $qid): void
    {
        $this->initialize('zip', $qid);
        $this->addToAssertionCount(1);
    }

    public function acceptedProvider(): array
    {
        return [
            'object identifier' => ['qucosa-107457'],
            'with colon'        => ['qucosa:107457'],
            'process number'    => ['UBL-25-667'],
            'uid'               => ['4711'],
        ];
    }

    public function testActionThatIsNotAllowedGives403(): void
    {
        $this->expectException(ForbiddenException::class);
        $this->expectExceptionCode(403);
        $this->initialize('mets', 'qucosa-107457', ['dataCite', 'zip']);
    }

    private function initialize(string $action, $qid, array $allowedActions = null): void
    {
        $controller = new GetFileController(
            $this->createMock(DocumentRepository::class),
            $this->createMock(ClientConfigurationManager::class),
            $this->createMock(MetsSource::class)
        );
        $request = $this->createMock(Request::class);
        $request->method('getControllerActionName')->willReturn($action);
        $request->method('hasArgument')->with('qid')->willReturn(true);
        $request->method('getArgument')->with('qid')->willReturn($qid);
        $this->set($controller, 'request', $request);
        $this->set($controller, 'response', $this->createMock(Response::class));
        $this->set($controller, 'settings', ['allowedActions' => $allowedActions ?? [$action]]);
        $method = new ReflectionMethod(GetFileController::class, 'initializeAction');
        $method->setAccessible(true);
        $method->invoke($controller);
    }

    private function set(GetFileController $controller, string $name, $value): void
    {
        $property = new ReflectionProperty(GetFileController::class, $name);
        $property->setAccessible(true);
        $property->setValue($controller, $value);
    }
}
