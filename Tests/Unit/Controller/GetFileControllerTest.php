<?php
namespace EWW\Dpf\Tests\Unit\Controller;

use EWW\Dpf\Configuration\ClientConfigurationManager;
use EWW\Dpf\Controller\GetFileController;
use EWW\Dpf\Domain\Model\Document;
use EWW\Dpf\Domain\Repository\DocumentRepository;
use EWW\Dpf\Domain\Workflow\DocumentWorkflow;
use EWW\Dpf\Services\ElasticSearch\PublicElasticSearch;
use EWW\Dpf\Services\Mets\MetsCache;
use EWW\Dpf\Services\Mets\MetsSource;
use GuzzleHttp\Psr7\Uri;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use TYPO3\CMS\Core\Utility\GeneralUtility;

/**
 * Covers GetFileController's two state-gate methods (private, reached via
 * reflection): canProceedWithState() (mets, dataCite - metadata only) and
 * canProceedWithStateForFileDelivery() (attachment, zip - the actual full
 * text). Both are choke points their respective actions route through.
 *
 * #1985: an ACTIVE document under active embargo (Embargo-Enddatum
 * non-empty) must not have its full text delivered. But #1969/#1985 also
 * require metadata and the landing page to stay available under embargo -
 * the container deliberately stays REMOTE_STATE_ACTIVE while embargoed. A
 * first version of this fix blocked embargo in the one shared method every
 * action used, which broke the landing page itself (its own internal METS
 * fetch routes through metsAction -> canProceedWithState()).
 */
class GetFileControllerTest extends TestCase
{
    protected function tearDown(): void
    {
        // stubPublicIndexSearchResult() queues instances via addInstance();
        // purge them so an instance left unconsumed by one test (e.g. an
        // assertion failing before it's consumed) can't leak into the next.
        GeneralUtility::purgeInstances();
        parent::tearDown();
    }

    private function callMethod(
        string $methodName,
        GetFileController $controller,
        string $state,
        string $qid,
        string $token = ''
    ): bool {
        $method = new ReflectionMethod(GetFileController::class, $methodName);
        $method->setAccessible(true);
        return $method->invoke($controller, $state, $qid, $token);
    }

    private function makeController(?Document $document): GetFileController
    {
        $documentRepository = $this->createMock(DocumentRepository::class);
        $documentRepository->method('findByIdentifier')->willReturn($document);

        $clientConfigurationManager = $this->createMock(ClientConfigurationManager::class);

        return new GetFileController(
            $documentRepository,
            $clientConfigurationManager,
            new MetsSource($documentRepository, $clientConfigurationManager, new MetsCache())
        );
    }

    private function makeDocument(bool $activeEmbargo, string $objectIdentifier = ''): Document
    {
        $doc = $this->createMock(Document::class);
        $doc->method('isActiveEmbargo')->willReturn($activeEmbargo);
        $doc->method('getObjectIdentifier')->willReturn($objectIdentifier);
        return $doc;
    }

    private function callResolveObjectIdentifier(GetFileController $controller, string $qid): ?string
    {
        $property = new \ReflectionProperty(GetFileController::class, 'metsSource');
        $property->setAccessible(true);
        return $property->getValue($controller)->resolveObjectIdentifier($qid);
    }

    /**
     * Queues a PublicElasticSearch mock for the next GeneralUtility::makeInstance()
     * call so resolveViaPublicIndex() doesn't reach out to a real ES server.
     */
    private function stubPublicIndexSearchResult(?string $foundObjectIdentifier): void
    {
        $es = $this->createMock(PublicElasticSearch::class);
        $hits = $foundObjectIdentifier === null
            ? []
            : [['_source' => ['objectIdentifier' => $foundObjectIdentifier]]];
        $es->method('search')->willReturn(['hits' => ['hits' => $hits]]);
        GeneralUtility::addInstance(PublicElasticSearch::class, $es);
    }

    public function testFileDeliveryBlockedForActiveDocumentUnderEmbargo(): void
    {
        $controller = $this->makeController($this->makeDocument(true));
        $this->assertFalse($this->callMethod(
            'canProceedWithStateForFileDelivery',
            $controller, DocumentWorkflow::REMOTE_STATE_ACTIVE, 'ubl-25-667'
        ));
    }

    public function testFileDeliveryAllowedForActiveDocumentWithoutEmbargo(): void
    {
        $controller = $this->makeController($this->makeDocument(false));
        $this->assertTrue($this->callMethod(
            'canProceedWithStateForFileDelivery',
            $controller, DocumentWorkflow::REMOTE_STATE_ACTIVE, 'ubl-25-667'
        ));
    }

    public function testMetadataDeliveryNotBlockedByEmbargo(): void
    {
        // mets/dataCite actions call canProceedWithState() - metadata and
        // the landing page must stay visible under embargo (#1969/#1985).
        $controller = $this->makeController($this->makeDocument(true));
        $this->assertTrue($this->callMethod(
            'canProceedWithState',
            $controller, DocumentWorkflow::REMOTE_STATE_ACTIVE, 'ubl-25-667'
        ));
    }

    public function testInactiveDocumentIsBlockedForFileDeliveryRegardlessOfEmbargo(): void
    {
        $controller = $this->makeController($this->makeDocument(false));
        $this->assertFalse($this->callMethod(
            'canProceedWithStateForFileDelivery',
            $controller, DocumentWorkflow::REMOTE_STATE_INACTIVE, 'ubl-25-667'
        ));
    }

    public function testInactiveDocumentIsBlockedForMetadata(): void
    {
        $controller = $this->makeController($this->makeDocument(false));
        $this->assertFalse($this->callMethod(
            'canProceedWithState',
            $controller, DocumentWorkflow::REMOTE_STATE_INACTIVE, 'ubl-25-667'
        ));
    }

    public function testUnknownQidUnderActiveStateIsAllowedForFileDelivery(): void
    {
        // No local Document row (e.g. plain remote Fedora object never
        // touched by the embargo working-copy workflow) - can't be
        // embargoed, existing ACTIVE-state behaviour is preserved.
        $controller = $this->makeController(null);
        $this->assertTrue($this->callMethod(
            'canProceedWithStateForFileDelivery',
            $controller, DocumentWorkflow::REMOTE_STATE_ACTIVE, 'qucosa-11203'
        ));
    }

    /**
     * Only files in the DOWNLOAD group of the METS are public. Blocked files are
     * in ORIGINAL, deleted ones in DELETED. FOXML and METS are not listed.
     *
     * @dataProvider publicAttachmentProvider
     */
    public function testOnlyFilesOfTheDownloadGroupArePublic(string $attachment, bool $expected): void
    {
        $mets = '<mets:mets xmlns:mets="http://www.loc.gov/METS/"><mets:fileSec>'
            . '<mets:fileGrp USE="ORIGINAL"><mets:file ID="ATT-0"/></mets:fileGrp>'
            . '<mets:fileGrp USE="DOWNLOAD"><mets:file ID="ATT-1"/><mets:file ID="ATT-10"/></mets:fileGrp>'
            . '<mets:fileGrp USE="DELETED"><mets:file ID="ATT-2"/></mets:fileGrp>'
            . '</mets:fileSec></mets:mets>';
        $method = new ReflectionMethod(GetFileController::class, 'isPublicAttachment');
        $method->setAccessible(true);

        $this->assertSame($expected, $method->invoke(null, $mets, $attachment));
    }

    public function publicAttachmentProvider(): array
    {
        return [
            'public' => ['ATT-1', true],
            'second public' => ['ATT-10', true],
            'blocked' => ['ATT-0', false],
            'deleted' => ['ATT-2', false],
            'not listed' => ['FOXML', false],
            'path to a blocked file' => ['ATT-1/../ATT-0', false],
        ];
    }

    public function testNoAttachmentIsPublicWhenTheMetsIsUnreadable(): void
    {
        $method = new ReflectionMethod(GetFileController::class, 'isPublicAttachment');
        $method->setAccessible(true);

        $this->assertFalse($method->invoke(null, 'no xml', 'ATT-0'));
    }

    /**
     * #1969/#1985: process-number and objectIdentifier URLs resolved to the
     * same DB row for the state/embargo checks (findByIdentifier() already
     * handles both), but Fedora path building used the raw request qid
     * directly - which 404s for any migrated document, where objectIdentifier
     * (the old Fedora 3 qucosa-ID) differs from the process number it was
     * later assigned. Found live: landing-page/UBL-25-667 (process number)
     * failed while landing-page/qucosa-99227 (objectIdentifier, same
     * document) worked.
     */
    public function testResolvesProcessNumberToObjectIdentifier(): void
    {
        $controller = $this->makeController($this->makeDocument(false, 'qucosa-99227'));
        $this->assertSame('qucosa-99227', $this->callResolveObjectIdentifier($controller, 'UBL-25-667'));
    }

    public function testObjectIdentifierResolvesToItself(): void
    {
        $controller = $this->makeController($this->makeDocument(false, 'qucosa-99227'));
        $this->assertSame('qucosa-99227', $this->callResolveObjectIdentifier($controller, 'qucosa-99227'));
    }

    public function testUnknownQidResolvesToItself(): void
    {
        // No local Document row at all - nothing to resolve against, the
        // qid must already be the Fedora objectIdentifier itself.
        $controller = $this->makeController(null);
        $this->assertSame('qucosa-11203', $this->callResolveObjectIdentifier($controller, 'qucosa-11203'));
    }

    /**
     * Process-number collision fix, 2026-08-24: a migrated document has no
     * local DB row at all, so findByIdentifier() (checked above by
     * testUnknownQidResolvesToItself) can't resolve its process number.
     * Found live: a colliding local test document with the same process
     * number was served instead of the real, DB-row-less migrated document
     * (landing-page/UBL-25-667 resolved to "test 217" instead of
     * qucosa-99227). resolveObjectIdentifier() must fall back to the public
     * ES index - which does have the mapping - before giving up and
     * returning the qid unresolved.
     */
    public function testResolvesProcessNumberViaPublicIndexWhenNoDbRow(): void
    {
        $controller = $this->makeController(null);
        $this->stubPublicIndexSearchResult('qucosa-99227');
        $this->assertSame('qucosa-99227', $this->callResolveObjectIdentifier($controller, 'UBL-25-667'));
    }

    public function testUnknownQidStillResolvesToItselfWhenPublicIndexHasNoMatch(): void
    {
        $controller = $this->makeController(null);
        $this->stubPublicIndexSearchResult(null);
        $this->assertSame('UBL-25-667', $this->callResolveObjectIdentifier($controller, 'UBL-25-667'));
    }

    /**
     * A local Document row with no objectIdentifier is the "not remote"
     * case previously carried by the separate isRemote() method - merged
     * into resolveObjectIdentifier() to remove the duplicate DB/ES lookup
     * (bug_003). Callers now branch on null instead of a boolean.
     */
    public function testLocalDocumentWithoutObjectIdentifierResolvesToNull(): void
    {
        $controller = $this->makeController($this->makeDocument(false, ''));
        $this->assertNull($this->callResolveObjectIdentifier($controller, 'ubl-25-667'));
    }

    /**
     * An unencoded colon makes the URI parser read "qucosa:99999" as host and
     * port. The request then failed with a 500 instead of a 404.
     *
     * @dataProvider resourcePathProvider
     */
    public function testResourcePathEncodesIdentifiers(string $expected, string $qid, ?string $attachment): void
    {
        $clientConfigurationManager = $this->createMock(ClientConfigurationManager::class);
        $clientConfigurationManager->method('getFedoraRootContainer')->willReturn('qucosa');
        $source = new MetsSource(
            $this->createMock(DocumentRepository::class),
            $clientConfigurationManager,
            new MetsCache()
        );

        $path = $source->resourcePath($qid, $attachment);

        $this->assertSame($expected, $path);
        $this->assertSame($expected, (string)new Uri($path));
    }

    public function resourcePathProvider(): array
    {
        return [
            'new identifier' => ['qucosa/qucosa-99227', 'qucosa-99227', null],
            'with attachment' => ['qucosa/qucosa-99227/ATT-0', 'qucosa-99227', 'ATT-0'],
            'process number' => ['qucosa/ubl-25-667', 'ubl-25-667', ''],
            'old identifier with colon' => ['qucosa/qucosa%3A99999/ATT-0', 'qucosa:99999', 'ATT-0'],
            'no way out of the container' => ['qucosa/..%2Fx/..%2Fy', '../x', '../y'],
        ];
    }

    /**
     * @dataProvider errorProvider
     */
    public function testErrorAnswerHidesInternalDetails(int $status, string $text, int $code): void
    {
        $method = new ReflectionMethod(GetFileController::class, 'errorAnswer');
        $method->setAccessible(true);

        $this->assertSame([$status, $text], $method->invoke(null, $code));
    }

    public function errorProvider(): array
    {
        return [
            'forbidden' => [403, 'Access is not permitted', 403],
            'not found' => [404, 'Document not found', 404],
            'method not allowed' => [405, 'Method not allowed', 405],
            'deleted in Fedora' => [410, 'Document not found', 410],
            'Fedora not available' => [503, 'The document is not available at the moment', 503],
            'Fedora login failed' => [500, 'The document is not available at the moment', 401],
            'Fedora server error' => [500, 'The document is not available at the moment', 500],
            'no HTTP status' => [500, 'The document is not available at the moment', 0],
            'TYPO3 error code' => [500, 'The document is not available at the moment', 1289386765],
            'redirect without target' => [500, 'The document is not available at the moment', 302],
        ];
    }
}
