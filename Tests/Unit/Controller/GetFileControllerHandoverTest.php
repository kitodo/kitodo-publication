<?php
namespace EWW\Dpf\Tests\Unit\Controller;

use EWW\Dpf\Configuration\ClientConfigurationManager;
use EWW\Dpf\Controller\GetFileController;
use EWW\Dpf\Domain\Model\Document;
use EWW\Dpf\Domain\Repository\DocumentRepository;
use EWW\Dpf\Services\Mets\MetsCache;
use EWW\Dpf\Services\Mets\MetsSource;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;
use TYPO3\CMS\Extbase\Mvc\Web\Response as WebResponse;

/**
 * Covers who sends the file of a remote document: nginx (X-Accel-Redirect) if the
 * web server offers it, otherwise PHP. The access checks must run in both cases.
 */
class GetFileControllerHandoverTest extends TestCase
{
    const METS = '<mets:mets xmlns:mets="http://www.loc.gov/METS/" xmlns:slub="http://slub-dresden.de/">'
        . '<mets:amdSec><mets:techMD><slub:info><slub:collections><slub:collection>fulltext</slub:collection>'
        . '</slub:collections></slub:info></mets:techMD></mets:amdSec>'
        . '<mets:dmdSec><mods:mods xmlns:mods="http://www.loc.gov/mods/v3">'
        . '<mods:titleInfo usage="primary"><mods:title>Leipzig</mods:title></mods:titleInfo></mods:mods></mets:dmdSec>'
        . '<mets:fileSec><mets:fileGrp USE="DOWNLOAD"><mets:file ID="ATT-0"/></mets:fileGrp>'
        . '<mets:fileGrp USE="ORIGINAL"><mets:file ID="ATT-1"/></mets:fileGrp></mets:fileSec></mets:mets>';

    /** @var array Requests sent to Fedora */
    private $requests = [];

    /** @var int Number of METS requests */
    public $metsRequests = 0;

    protected function tearDown(): void
    {
        unset($_SERVER['DPF_ACCEL_PREFIX']);
        parent::tearDown();
    }

    public function testNginxSendsTheFileIfTheWebServerOffersIt(): void
    {
        $_SERVER['DPF_ACCEL_PREFIX'] = '/_fedora';

        $response = $this->request('ATT-0');

        $this->assertSame(
            '/_fedora/fcrepo/rest/qucosa/qucosa-123/ATT-0',
            $this->header($response, 'X-Accel-Redirect')
        );
        $this->assertSame('HEAD', $this->requests[1]['request']->getMethod());
        $this->assertSame('application/pdf', $this->header($response, 'Content-Type'));
        $this->assertSame('', $this->header($response, 'Content-Length'));
        $this->assertSame('', (string)$response->getContent());
    }

    public function testPhpSendsTheFileWithoutHandover(): void
    {
        $response = $this->request('ATT-0');

        $this->assertSame('', $this->header($response, 'X-Accel-Redirect'));
        $this->assertSame('GET', $this->requests[1]['request']->getMethod());
        $this->assertSame('%PDF', (string)$response->getContent());
    }

    public function testFileNameComesFromTheMetsThatIsAlreadyLoaded(): void
    {
        $response = $this->request('ATT-0');

        $this->assertSame('attachment; filename="Leipzig.pdf"', $this->header($response, 'Content-Disposition'));
        $this->assertSame(1, $this->metsRequests);
    }

    /**
     * @dataProvider refusedProvider
     */
    public function testNoHandoverForRefusedFile(string $attachment, string $state, bool $embargo): void
    {
        $_SERVER['DPF_ACCEL_PREFIX'] = '/_fedora';
        try {
            $this->request($attachment, $state, $embargo);
            $this->fail('The file must be refused');
        } catch (\Exception $exception) {
            $this->assertSame(403, $exception->getCode(), $exception->getMessage());
        }
        // Only the state was requested, never the file
        $this->assertCount(1, $this->requests);
    }

    public function refusedProvider(): array
    {
        return [
            'file is not public'  => ['ATT-1', 'ACTIVE', false],
            'document is deleted' => ['ATT-0', 'DELETED', false],
            'embargo'             => ['ATT-0', 'ACTIVE', true],
        ];
    }

    private function request(string $attachment, string $state = 'ACTIVE', bool $embargo = false): WebResponse
    {
        $document = $this->createMock(Document::class);
        $document->method('getObjectIdentifier')->willReturn('qucosa-123');
        $document->method('isActiveEmbargo')->willReturn($embargo);
        $repository = $this->createMock(DocumentRepository::class);
        $repository->method('findByIdentifier')->willReturn($document);

        $configuration = $this->createMock(ClientConfigurationManager::class);
        $configuration->method('getFedoraHost')->willReturn('fedora.example:8080');
        $configuration->method('getFedoraEndpoint')->willReturn('fcrepo/rest');
        $configuration->method('getFedoraRootContainer')->willReturn('qucosa');

        $stack = HandlerStack::create(new MockHandler([
            new Response(200, [], $this->stateJson($state)),
            new Response(200, ['Content-Type' => 'application/pdf', 'Content-Length' => '4'], '%PDF'),
        ]));
        $stack->push(Middleware::history($this->requests));
        $client = new Client(['handler' => $stack, 'base_uri' => 'http://fedora.example:8080/fcrepo/rest/']);

        $controller = new HandoverTestGetFileController($repository, $configuration, $client, $this);
        $controller->attachmentAction('qucosa-123', $attachment);
        return $controller->webResponse();
    }

    private function stateJson(string $state): string
    {
        return json_encode([['https://www.kitodo.org/kitodo-publication/state' => [['@value' => $state]]]]);
    }

    private function header(WebResponse $response, string $name): string
    {
        foreach ($response->getHeaders() as $header) {
            if (stripos($header, $name . ':') === 0) {
                return trim(substr($header, strlen($name) + 1));
            }
        }
        return '';
    }
}

/**
 * Replaces the requests to Fedora.
 */
class HandoverTestMetsSource extends MetsSource
{
    private $client;

    public function __construct($repository, $configuration, $client)
    {
        parent::__construct($repository, $configuration, new MetsCache());
        $this->client = $client;
    }

    public function fedoraClient(): Client
    {
        return $this->client;
    }
}

/**
 * Replaces the requests to the METS service.
 */
class HandoverTestGetFileController extends GetFileController
{
    private $test;

    public function __construct($repository, $configuration, $client, $test)
    {
        parent::__construct($repository, $configuration, new HandoverTestMetsSource($repository, $configuration, $client));
        $this->test = $test;
        $this->response = new WebResponse();
    }

    protected function fetchMetsXml(string $objectIdentifier): string
    {
        $this->test->metsRequests++;
        return GetFileControllerHandoverTest::METS;
    }

    public function webResponse(): WebResponse
    {
        return $this->response;
    }
}
