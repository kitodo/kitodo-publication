<?php
namespace EWW\Dpf\Tests\Unit\Controller;

use EWW\Dpf\Configuration\ClientConfigurationManager;
use EWW\Dpf\Controller\GetFileController;
use EWW\Dpf\Domain\Repository\DocumentRepository;
use EWW\Dpf\Services\Mets\MetsCache;
use EWW\Dpf\Services\Mets\MetsSource;
use TYPO3\CMS\Core\Cache\Frontend\FrontendInterface;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use ReflectionProperty;
use TYPO3\CMS\Extbase\Mvc\Web\Request;

/**
 * Covers which METS address the access check of a file requests. Port 1 refuses the
 * connection, and the exception then contains the request that was sent.
 */
class GetFileControllerMetsUriTest extends TestCase
{
    const METS_URI = 'http://127.0.0.1:1/mets?pid=$pid&supplement=yes';
    const ACCESS_CHECK_URI = 'http://127.0.0.1:1/mets?pid=$pid';

    public function testAccessCheckUsesItsOwnUri(): void
    {
        $this->assertSame(
            'http://127.0.0.1:1/mets?pid=qucosa-123',
            $this->requestedUri(['metsAccessCheckUri' => self::ACCESS_CHECK_URI])
        );
    }

    /**
     * @dataProvider missingSettingProvider
     */
    public function testAccessCheckFallsBackToTheDisseminationUri(array $settings): void
    {
        $this->assertSame(
            'http://127.0.0.1:1/mets?pid=qucosa-123&supplement=yes',
            $this->requestedUri($settings)
        );
    }

    public function missingSettingProvider(): array
    {
        return [
            'setting is empty'   => [['metsAccessCheckUri' => '']],
            'setting is missing' => [[]],
        ];
    }

    public function testOtherActionsKeepTheDisseminationUri(): void
    {
        $controller = $this->controller(['metsAccessCheckUri' => self::ACCESS_CHECK_URI]);

        $this->assertSame(
            'http://127.0.0.1:1/mets?pid=qucosa-123&supplement=yes',
            $this->call($controller, 'metsUriFor', 'qucosa-123')
        );
    }

    public function testIdentifierCannotAddParameters(): void
    {
        $this->assertSame(
            'http://127.0.0.1:1/mets?pid=qucosa-123%26pid%3Dqucosa-456',
            $this->requestedUri(['metsAccessCheckUri' => self::ACCESS_CHECK_URI], 'qucosa-123&pid=qucosa-456')
        );
    }

    private function requestedUri(array $settings, string $identifier = 'qucosa-123'): string
    {
        $controller = $this->controller($settings);
        try {
            $this->call($controller, 'fetchMetsXml', $identifier);
        } catch (\Exception $exception) {
            $cause = $exception->getPrevious();
            $this->assertNotNull($cause, $exception->getMessage());
            return (string)$cause->getRequest()->getUri();
        }
        $this->fail('The request must fail');
    }

    private function controller(array $settings): GetFileController
    {
        $repository = $this->createMock(DocumentRepository::class);
        $configuration = $this->createMock(ClientConfigurationManager::class);
        $cache = new MetsCache($this->createMock(FrontendInterface::class));
        $controller = new GetFileController(
            $repository,
            $configuration,
            new MetsSource($repository, $configuration, $cache)
        );
        $request = $this->createMock(Request::class);
        $request->method('getControllerActionName')->willReturn('attachment');
        $this->set($controller, 'request', $request);
        $this->set($controller, 'settings', [
            'allowedActions' => ['attachment'],
            'api' => $settings + [
                'deliverInactiveSecretKey' => '',
                'metsDisseminationUri' => self::METS_URI,
                'zipDisseminationUri' => '',
            ],
        ]);
        $this->call($controller, 'initializeAction');
        return $controller;
    }

    private function set(GetFileController $controller, string $name, $value): void
    {
        $property = new ReflectionProperty(GetFileController::class, $name);
        $property->setAccessible(true);
        $property->setValue($controller, $value);
    }

    private function call(GetFileController $controller, string $name, ...$arguments)
    {
        $method = new ReflectionMethod(GetFileController::class, $name);
        $method->setAccessible(true);
        return $method->invoke($controller, ...$arguments);
    }
}
