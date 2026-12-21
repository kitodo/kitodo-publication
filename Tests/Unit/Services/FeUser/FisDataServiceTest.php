<?php
namespace EWW\Dpf\Tests\Unit\Services\FeUser;

use EWW\Dpf\Services\FeUser\FisDataService;
use Nimut\TestingFramework\TestCase\UnitTestCase;

/**
 * An unreachable FIS endpoint must not block the backoffice.
 */
class FisDataServiceTest extends UnitTestCase
{
    /** @var resource */
    private $server;

    /** @var FisDataService */
    private $service;

    protected function setUp(): void
    {
        parent::setUp();
        // The socket accepts connections in the kernel backlog but never answers.
        $this->server = stream_socket_server('tcp://127.0.0.1:0');
        $address = stream_socket_get_name($this->server, false);

        $this->service = new FisDataService();
        $this->setProperty('apiUrl', 'http://' . $address);
        $this->setProperty('timeoutSeconds', 1);
    }

    protected function tearDown(): void
    {
        fclose($this->server);
        parent::tearDown();
    }

    private function setProperty(string $name, $value): void
    {
        $property = new \ReflectionProperty(FisDataService::class, $name);
        $property->setAccessible(true);
        $property->setValue($this->service, $value);
    }

    /**
     * @test
     */
    public function personDataGivesUpWhenTheEndpointDoesNotAnswer()
    {
        $start = microtime(true);

        $this->assertNull($this->service->getPersonData('123'));
        $this->assertLessThan(4, microtime(true) - $start);
    }

    /**
     * @test
     */
    public function searchGivesUpWhenTheEndpointDoesNotAnswer()
    {
        $start = microtime(true);

        $this->assertNull($this->service->searchPersonRequest('Muster'));
        $this->assertLessThan(4, microtime(true) - $start);
    }
}
