<?php /** @noinspection PhpUnused */
/** @noinspection PhpRedundantCatchClauseInspection */
declare(strict_types=1);

namespace EWW\Dpf\Controller;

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

use DOMDocument;
use EWW\Dpf\Configuration\ClientConfigurationManager;
use EWW\Dpf\Security\CollectionAccess;
use EWW\Dpf\Security\PreviewToken;
use EWW\Dpf\Domain\Repository\DocumentRepository;
use EWW\Dpf\Domain\Workflow\DocumentWorkflow;
use EWW\Dpf\Helper\AccelRedirect;
use EWW\Dpf\Helper\DataCiteXml;
use EWW\Dpf\Services\ElasticSearch\PublicElasticSearch;
use EWW\Dpf\Services\FilenameGenerator;
use EWW\Dpf\Services\Identifier\Identifier;
use EWW\Dpf\Services\Storage\Fedora\ResourceTuple;
use EWW\Dpf\Services\Transformer\XSLTransformator;
use Exception;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\GuzzleException;
use GuzzleHttp\Psr7\Utils;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\StreamInterface;
use Throwable;
use TYPO3\CMS\Core\Error\Http\BadRequestException;
use TYPO3\CMS\Core\Error\Http\ForbiddenException;
use TYPO3\CMS\Core\Error\Http\StatusException;
use TYPO3\CMS\Core\Log\LogManager;
use TYPO3\CMS\Core\Utility\GeneralUtility;
use TYPO3\CMS\Extbase\Mvc\Controller\ActionController;
use TYPO3\CMS\Extbase\Mvc\RequestInterface as ExtbaseRequestInterface;
use TYPO3\CMS\Extbase\Mvc\ResponseInterface as ExtbaseResponseInterface;
use TYPO3\CMS\Extbase\Mvc\View\ViewInterface;
use function sprintf;
use function str_replace;

/**
 * Provides endpoint controller to access METS dissemination and Attachments and
 * other dissemination services for a configured Fedora repository.
 *
 * Structure of the endpoint URIs totally depend on proper RealURL configuration.
 *
 * Examples:
 *
 * 1. METS from Fedora
 *   http://localhost/api/qucosa-1234/mets/
 *
 *   This always returns METS which is supplemented with additional information.
 *   The embedded MODS record is not the original MODS as it is stored in the
 *   repository datastream.
 *
 * 2. Attachment from Fedora
 *   http://localhost/api/qucosa-1234/attachment/ATT-0/
 *
 * 3. DataCite from Kitodo.Publication (this extension)
 *
 * 4. ZIP file with allowed attachments for a given object
 *    http://localhost/api/3/preview/
 *
 * @author Alexander Bigga <alexander.bigga@slub-dresden.de>
 * @author Ralf Claussnitzer <ralf.claussnitzer@slub-dresden.de>
 * @author Florian Rügamer <florian.ruegamer@slub-dresden.de>
 */
class GetFileController extends ActionController
{
    /*
     * FIXME Implicit knowledge that should be encapsulated closer to the core
     *
     * This class implements a lot of the concepts of how Kitodo.Publication uses
     * a Fedora repository and serves as a gateway to other web services.
     */

    /**
     * documentRepository
     *
     * @var DocumentRepository
     */
    private $documentRepository;

    /**
     * clientConfigurationManager
     *
     * @var ClientConfigurationManager
     */
    private $clientConfigurationManager;

    /**
     * Secret key from settings to get access to inactive Fedora objects
     *
     * @var string
     */
    private $secretKey;

    /**
     * URI template of the METS dissemination service.
     *
     * `$pid` gets replaced by the requested identifier.
     *
     * @var string
     */
    private $metsUriTemplate;

    /**
     * URI template of the METS that is only used to check the access to a file.
     *
     * `$pid` gets replaced by the requested identifier.
     *
     * @var string
     */
    private $metsAccessCheckUriTemplate;

    /**
     * URI template of the METS dissemination service.
     *
     * `$metsUri` gets replaced by the METS URI for the requested identifier
     *
     * @var string
     */
    private $zipUriTemplate;

    /**
     * Construct the controller object.
     *
     * Dependencies are injected when called by the ObjectManager.
     *
     * @param DocumentRepository $documentRepository
     * @param ClientConfigurationManager $clientConfigurationManager
     */
    public function __construct(
        DocumentRepository         $documentRepository,
        ClientConfigurationManager $clientConfigurationManager)
    {
        parent::__construct();
        $this->documentRepository = $documentRepository;
        $this->clientConfigurationManager = $clientConfigurationManager;
    }

    /**
     * Default to `HTTP 400 Bad Request` response if an unknown action is given.
     *
     * Extbase always defaults to the first configured action in ext_localconf.php
     * when the specified action in the request does not match any of the configured ones.
     * So `index` is the first action and only here to return an error message.
     *
     * @return string `No such action`
     */
    public function indexAction(): string
    {
        $msg = "No such action";
        $this->response->setStatus(400, $msg);
        return $msg;
    }

    /**
     * Disseminate METS XML by delegating to a METS dissemination service.
     * If the given PID points to a local TYPO3 document METS is generated
     * without accessing the configured METS dissemination service.
     *
     * Example query parameters (without speaking URLs):
     * `&tx_dpf_getfile[action]=mets&tx_dpf_getfile[qid]=qucosa-1234`
     *
     * @param string $qid PID of the requested Qucosa resource
     * @param string $deliverInactive Secret key for delivering inactive documents
     * @return void Streams data to output buffer and exits
     * @throws StatusException
     */
    public function metsAction(string $qid, string $deliverInactive = ""): void
    {
        $objectIdentifier = $this->resolveObjectIdentifier($qid);
        if ($objectIdentifier !== null) {
            $state = $this->getKitodoPublicationState($this->resourcePathFor($objectIdentifier));
            if (!$this->canProceedWithState($state, $qid, $deliverInactive)) {
                throw new ForbiddenException(sprintf("Access to requested document %s is not permitted", $qid), 403);
            }
            $uri = $this->metsUriFor($objectIdentifier);
            try {
                $response = (new Client())->get($uri);
            } catch (GuzzleException $exception) {
                throw new Exception($exception->getMessage(), $exception->getCode(), $exception);
            }
            $this->assertStatusOk($response, $uri);
            $metsXml = $response->getBody()->getContents();
            $this->assertMayView($metsXml, $qid, $deliverInactive);
            $this->copyOrSetHeader($response,
                'Content-Disposition',
                'attachment; filename="' . str_replace([':'], "-", "$qid-mets.xml") . '"');
            $this->copyOrSetHeader($response, 'Content-Type', 'application/mets+xml');
            $this->copyOrSetHeader($response, 'Content-Length');
            $this->response->setContent($metsXml);
        } else {
            $document = $this->documentRepository->findByIdentifier($qid);
            if ($document === null) {
                $msg = "Document not found";
                $this->response->setStatus(404, $msg);
                $this->response->setContent($msg);
                return;
            }
            $state = $document->getRemoteState();
            if (!$this->canProceedWithState($state, $qid, $deliverInactive)) {
                throw new ForbiddenException(sprintf("Access to requested document %s is not permitted", $qid), 403);
            }
            $xml = (new XSLTransformator)->getTransformedOutputXML($document);
            $this->assertMayView($xml, $qid, $deliverInactive);
            $this->response->setHeader(
                'Content-Disposition',
                'attachment; filename="' . str_replace([':'], "-", "$qid-mets.xml") . '"');
            $this->response->setHeader('Content-Type', 'application/mets+xml');
            $this->response->setHeader('Content-Length', mb_strlen($xml));
            $this->response->setContent($xml);
        }
    }

    public function previewAction(string $qid, string $deliverInactive = ""): void
    {
        if (!$this->isValidToken($deliverInactive, $qid)) {
            throw new ForbiddenException("Preview requires valid token", 403);
        }
        $document = $this->documentRepository->findByIdentifier($qid);
        if ($document === null) {
            $msg = "Document not found";
            $this->response->setStatus(404, $msg);
            $this->response->setContent($msg);
            return;
        }
        $xml = (new XSLTransformator)->getTransformedOutputXML($document);
        $this->response->setHeader(
            'Content-Disposition',
            'attachment; filename="' . str_replace([':'], "-", "$qid-mets.xml") . '"');
        $this->response->setHeader('Content-Type', 'application/mets+xml');
        $this->response->setHeader('Content-Length', mb_strlen($xml));
        $this->response->setContent($xml);
    }

    /**
     * Resolves a request qid to the Fedora objectIdentifier a remote action
     * must actually use to build request paths against Fedora/the METS
     * dissemination service. Returns null when the document is local (i.e.
     * not remote), so a single DB/ES lookup serves both the isRemote check
     * and the objectIdentifier resolution previously done separately.
     *
     * findByIdentifier() already accepts either a process number (e.g.
     * `UBL-25-667`) or an objectIdentifier (e.g. `qucosa-99227`), but Fedora
     * containers are only ever keyed by objectIdentifier. For freshly
     * created UBL documents these two happen to be the same string
     * (DocumentStorage::ingest() sets objectIdentifier = strtolower(process
     * number)), which is why passing a process number appeared to work -
     * but for any migrated document, where the two differ, using the raw
     * qid as a Fedora path 404s even though the state/embargo checks above
     * resolve it correctly via the DB.
     *
     * @param string $qid Request identifier (process number or objectIdentifier)
     * @return string|null The Fedora objectIdentifier to use for path building, or null if local
     */
    private function resolveObjectIdentifier(string $qid): ?string
    {
        $document = $this->documentRepository->findByIdentifier($qid);
        if ($document !== null) {
            return $document->getObjectIdentifier() ?: null;
        }
        // Not in DB — migrated documents have no DB row at all, so check the
        // public ES index before falling back.
        $resolved = $this->resolveViaPublicIndex($qid);
        if ($resolved !== null) {
            return $resolved;
        }
        // Not in DB or public index — fall back: numeric = local UID, anything else = remote Fedora PID
        return Identifier::isUid($qid) ? null : $qid;
    }

    /**
     * Resolves a process-number qid to its Fedora objectIdentifier via the
     * public ES index, for documents that have no local DB row at all
     * (migrated documents — see resolveObjectIdentifier()'s docblock).
     * DB-only lookups miss these entirely, which is what let a colliding
     * local test document win by default (see #processNumber collision
     * fix, 2026-08-24).
     *
     * @return string|null The objectIdentifier, or null if qid isn't a
     *   process number, nothing matched, or the index is unreachable.
     */
    private function resolveViaPublicIndex(string $qid): ?string
    {
        if (!Identifier::isProcessNumber($qid)) {
            return null;
        }
        try {
            $es = GeneralUtility::makeInstance(PublicElasticSearch::class);
            $result = $es->search([
                'body' => [
                    'query' => ['term' => ['process_number' => $qid]],
                    'size'  => 1,
                ],
            ]);
        } catch (Throwable $e) {
            return null;
        }
        return $result['hits']['hits'][0]['_source']['objectIdentifier'] ?? null;
    }

    /**
     * Obtain the Kitodo.Publication state of a remote resource.
     *
     * @param string $uri Remote Kitodo.Publication resource URI
     * @return string Document workflow state
     */
    private function getKitodoPublicationState(string $uri): string
    {
        $client = $this->getAuthenticatedFedoraClient();
        $response = $client->get($uri, [
            'headers' => [
                'Accept' => 'application/ld+json'
            ]
        ]);

        $remoteState = ResourceTuple::create($response->getBody()->getContents())->getValue('kp:state');
        if ($remoteState == NULL) {
            throw new Exception("Failed to read state property from remote resource `$uri`");
        }
        return $remoteState;
    }

    /**
     * Returns a ready-to-use authenticated Fedora HTTP client
     * configured with host and REST endpoint base URI.
     *
     * @return Client Configured HTTP client.
     */
    protected function getAuthenticatedFedoraClient(): Client
    {
        $cfgm = $this->clientConfigurationManager;
        $host = $cfgm->getFedoraHost();
        $endpoint = $cfgm->getFedoraEndpoint();
        // FIXME Make URI scheme configurable
        return new Client([
            'base_uri' => "http://$host/$endpoint/",
            'auth' => [$cfgm->getFedoraUser(), $cfgm->getFedoraPassword()]
        ]);
    }

    /**
     * Return Fedora path to access a resource and it's attachment.
     *
     * @param string $qid Kitodo.Publication resource ID
     * @param string|null $attachment (Optional) Attachment ID
     * @return string Relative path to access the Fedora resource
     */
    private function resourcePathFor(string $qid, string $attachment = null): string
    {
        $root = $this->clientConfigurationManager->getFedoraRootContainer();
        // FIXME Make URI scheme configurable
        // Encode, because an identifier with a colon is read as host and port
        $resourceUri = "$root/" . rawurlencode($qid);
        if ($attachment !== null && $attachment !== '') {
            $resourceUri .= '/' . rawurlencode($attachment);
        }
        return $resourceUri;
    }

    /**
     * Check whether the specified object is considered active in the
     * Kitodo.Publication workflow. And if not, whether the request carries a
     * valid preview token for this document.
     *
     * Used by the metadata-only actions (mets, dataCite): these must stay
     * available under embargo, per #1969/#1985 - the container deliberately
     * stays REMOTE_STATE_ACTIVE while embargoed so metadata/landing page
     * remain public, only the file itself is withheld. See
     * canProceedWithStateForFileDelivery() for the actions that must not.
     *
     * @param string $state State of a Kitodo.Publication object
     * @param string $qid Document identifier the token must be bound to
     * @param string $givenToken HMAC preview token from the request
     * @return bool True if the state or token allows delivery
     */
    private function canProceedWithState(string $state, string $qid, string $givenToken = ''): bool
    {
        if ($this->isValidToken($givenToken, $qid)) {
            return true;
        }
        return $state === DocumentWorkflow::REMOTE_STATE_ACTIVE;
    }

    /**
     * Same as canProceedWithState(), plus: also reject an ACTIVE document
     * that is currently under embargo. Used by the actions that actually
     * deliver the full text file (attachment, zip). Embargo blocks delivery
     * as long as the Embargo-Enddatum field carries any value at all,
     * regardless of whether the date itself has already passed (#1985, see
     * Document::isActiveEmbargo()).
     *
     * @param string $state State of a Kitodo.Publication object
     * @param string $qid Document identifier the token must be bound to
     * @param string $givenToken HMAC preview token from the request
     * @return bool True if the state or token allows delivery
     */
    private function canProceedWithStateForFileDelivery(string $state, string $qid, string $givenToken = ''): bool
    {
        if (!$this->canProceedWithState($state, $qid, $givenToken)) {
            return false;
        }
        if ($this->isValidToken($givenToken, $qid)) {
            return true;
        }
        $document = $this->documentRepository->findByIdentifier($qid);
        return $document === null || !$document->isActiveEmbargo();
    }

    /**
     * Validate an HMAC preview token against the document qid and configured secret.
     *
     * Uses constant-time comparison to prevent timing attacks.
     *
     * @param string $token HMAC token from the request URL
     * @param string $qid Document identifier the token must be bound to
     * @return bool True if the token is valid and not expired
     */
    private function isValidToken(string $token, string $qid): bool
    {
        if (empty($this->secretKey)) {
            return false;
        }
        return PreviewToken::validate($token, $qid, $this->secretKey);
    }


    /**
     * Answer 404 for a document outside the "fulltext" collection, unless the
     * caller is an internal client or carries a valid preview token. 404 hides
     * that the document exists.
     *
     * @param string $metsXml METS of the requested document
     * @param string $qid Document identifier the token must be bound to
     * @param string $givenToken HMAC preview token from the request
     * @throws Exception 404 if the caller may not see the document
     */
    private function assertMayView(string $metsXml, string $qid, string $givenToken = ''): void
    {
        $allowed = CollectionAccess::mayView(
            CollectionAccess::isFulltextXml($metsXml),
            CollectionAccess::currentClientIsInternal(),
            $this->isValidToken($givenToken, $qid)
        );
        if (!$allowed) {
            throw new Exception('Document not found', 404);
        }
    }

    /**
     * Refuse files that are not public, unless the caller has a valid preview token.
     *
     * @param string $metsXml METS of the requested document
     * @param string $qid Document identifier the token must be bound to
     * @param string $attachment Attachment ID
     * @param string $givenToken HMAC preview token from the request
     * @throws ForbiddenException If the caller may not download the file
     */
    private function assertMayDownload(string $metsXml, string $qid, string $attachment, string $givenToken): void
    {
        if (!self::isPublicAttachment($metsXml, $attachment) && !$this->isValidToken($givenToken, $qid)) {
            throw new ForbiddenException(sprintf("Access to requested attachment %s/%s is not permitted", $qid, $attachment), 403);
        }
    }

    /**
     * Whether the METS lists the file as public. The landing page links the same
     * group. Blocked files are in the group ORIGINAL, deleted ones in DELETED.
     *
     * @param string $metsXml METS of the requested document
     * @param string $attachment Attachment ID
     * @return bool True if everybody may download the file
     */
    private static function isPublicAttachment(string $metsXml, string $attachment): bool
    {
        $previous = libxml_use_internal_errors(true);
        $mets = simplexml_load_string($metsXml);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
        if ($mets === false) {
            return false;
        }
        $mets->registerXPathNamespace('mets', 'http://www.loc.gov/METS/');
        $ids = $mets->xpath('/mets:mets/mets:fileSec/mets:fileGrp[@USE="DOWNLOAD"]/mets:file/@ID');
        return is_array($ids) && in_array($attachment, array_map('strval', $ids), true);
    }

    /**
     * Fetch the METS that decides about the access to the files of a remote document.
     *
     * @param string $objectIdentifier Fedora object identifier
     * @return string METS XML
     * @throws Exception If the service does not answer with status 200
     */
    protected function fetchMetsXml(string $objectIdentifier): string
    {
        $uri = str_replace('$pid', rawurlencode($objectIdentifier), $this->metsAccessCheckUriTemplate);
        try {
            $response = (new Client())->get($uri);
        } catch (GuzzleException $exception) {
            throw new Exception($exception->getMessage(), $exception->getCode(), $exception);
        }
        $this->assertStatusOk($response, $uri);
        return $response->getBody()->getContents();
    }

    /**
     * Return the METS Dissemination URI for the given resource identifier.
     *
     * The URI is calculated from the configured METS URI template.
     *
     * @param string $qid
     * @return array|string|string[]
     */
    private function metsUriFor(string $qid)
    {
        return str_replace("\$pid", $qid, $this->metsUriTemplate);
    }

    /**
     * Assert that the given HTTP response has status 200 OK.
     *
     * @param ResponseInterface $response Response to assert on
     * @param string $uri Requested URI used for error message
     * @return void
     * @throws StatusException thrown if the status code is not OK
     */
    private function assertStatusOk(ResponseInterface $response, string $uri): void
    {
        if ($response->getStatusCode() !== 200) {
            throw new Exception(sprintf('Failed to stream resource %s. Response was `%s`',
                $uri,
                $response->getReasonPhrase()),
                $response->getStatusCode());
        }
    }

    /**
     * Copy header line from given response. Set default if the specified header
     * does not exist in the given response.
     *
     * @param ResponseInterface $fromResponse
     * @param string $header Header name to copy (case insensitive)
     * @param string|null $default Default value to set, if the header does not exist
     * @return void
     */
    private function copyOrSetHeader(ResponseInterface $fromResponse,
                                     string            $header,
                                     string            $default = null): void
    {
        if ($fromResponse->hasHeader($header)) {
            $this->response->setHeader($header, $fromResponse->getHeaderLine($header));
        } else if ($default !== null) {
            $this->response->setHeader($header, $default);
        }
    }

    /**
     * Disseminate Zip file
     *
     * Example query parameters (without speaking URLs):
     * `&tx_dpf_getfile[action]=zip&tx_dpf_getfile[qid]=qucosa-1234`
     *
     * @param string $qid PID of the requested Qucosa resource
     * @return StreamInterface Result stream
     * @throws Exception If method is not allowed for the specified PID
     */
    public function zipAction(string $qid): StreamInterface
    {
        $objectIdentifier = $this->resolveObjectIdentifier($qid);
        if ($objectIdentifier === null) {
            throw new Exception("ZIP method not allowed for local documents", 405);
        }

        $state = $this->getKitodoPublicationState($this->resourcePathFor($objectIdentifier));
        if (!$this->canProceedWithStateForFileDelivery($state, $qid)) {
            throw new ForbiddenException(sprintf("Access to requested document %s is not permitted", $qid), 403);
        }

        $metsUri = $this->metsUriFor($objectIdentifier);
        $this->assertMayView($this->fetchMetsXml($objectIdentifier), $qid);
        $zipUri = str_replace('$metsUri', rawurlencode($metsUri), $this->zipUriTemplate);
        try {
            $response = (new Client())->get($zipUri);
        } catch (GuzzleException $exception) {
            throw new Exception($exception->getMessage(), $exception->getCode(), $exception);
        }

        $this->assertStatusOk($response, $zipUri);
        $this->copyOrSetHeader($response,
            'Content-Disposition',
            'attachment; filename="' . str_replace([':'], "-", "$qid.zip") . '"');
        $this->copyOrSetHeader($response, 'Content-Type', 'application/zip');
        $this->copyOrSetHeader($response, 'Content-Length');

        // FIXME This calls StreamInterface::__toString(). Is it buffering?
        return $response->getBody();
    }

    /**
     * Disseminate DataCite XML
     *
     * Example query parameters (without speaking URLs):
     * `&tx_dpf_getfile[action]=dataCite&tx_dpf_getfile[qid]=qucosa-1234`
     *
     * @param string $qid
     * @throws Exception If method is not allowed for the specified PID
     */
    public function dataCiteAction(string $qid): void
    {
        $objectIdentifier = $this->resolveObjectIdentifier($qid);
        if ($objectIdentifier !== null) {
            $state = $this->getKitodoPublicationState($this->resourcePathFor($objectIdentifier));
            if (!$this->canProceedWithState($state, $qid)) {
                throw new ForbiddenException(sprintf("Access to requested document %s is not permitted", $qid), 403);
            }
            $uri = $this->metsUriFor($objectIdentifier);
            try {
                $response = (new Client())->get($uri);
            } catch (GuzzleException $exception) {
                throw new Exception($exception->getMessage(), $exception->getCode());
            }
            $this->assertStatusOk($response, $uri);
            $metsXml = $response->getBody()->getContents();
            $this->assertMayView($metsXml, $qid);
        } else {
            $document = $this->documentRepository->findByIdentifier($qid);
            if ($document === null) {
                $msg = "Document not found";
                $this->response->setStatus(404, $msg);
                $this->response->setContent($msg);
                return;
            }
            $state = $document->getRemoteState();
            if (!$this->canProceedWithState($state, $qid)) {
                throw new ForbiddenException(sprintf("Access to requested document %s is not permitted", $qid), 403);
            }
            $metsXml = (new XSLTransformator)->getTransformedOutputXML($document);
            $this->assertMayView($metsXml, $qid);
        }

        $dataCiteXml = DataCiteXml::convertFromMetsXml($metsXml);
        $dom = new DOMDocument('1.0', 'UTF-8');
        $dom->loadXML($dataCiteXml);
        $title = $dom->getElementsByTagName('title')[0];

        $this->response->setHeader('Content-Disposition',
            'attachment; filename="' . self::sanitizeFilename($title->nodeValue) . '.DataCite.xml"');
        $this->response->setHeader('Content-Type', 'text/xml; charset=UTF-8');
        $this->response->setContent($dataCiteXml);
    }

    private static function sanitizeFilename($filename)
    {
        // remove anything which isn't a word, whitespace, number or any of the following caracters -_~,;[]().
        $filename = mb_ereg_replace("([^\w\s\d\-_~,;\[\]\(\).])", '', $filename);
        // turn diacritical characters to ASCII
        setlocale(LC_ALL, 'en_US.utf8');
        $filename = iconv('utf-8', 'us-ascii//TRANSLIT', trim($filename));
        // replace whitespaces with underscore
        $filename = preg_replace('/\s+/', '_', $filename);

        return $filename;
    }

    /**
     * Disseminate attachment for local or remote objects.
     *
     * If the requested object is a remote it needs to be in an active state to be delivered. To deliver
     * attachments of inactive objects the secret delivery key has to be passed. If the requested object
     * is local the secret key is mandatory. Local file identifiers can have TYPO3 temp names like
     * `1649348148624f0e3488a737.68511031` instead of the usual remote attachment names like `ATT-*`.
     *
     * Example query parameters (without speaking URLs):
     * `&tx_dpf_getfile[action]=attachment
     *          &tx_dpf_getfile[qid]=qucosa-1234
     *          &tx_dpf_getfile[attachment]=ATT-0
     *          &tx_dpf_getfile[deliverInactive]=<configured secret key>`
     *
     * @param string $qid
     * @param string $attachment
     * @param string $deliverInactive
     * @throws Exception If method is not allowed for the specified PID
     */
    public function attachmentAction(string $qid, string $attachment, string $deliverInactive = ""): void
    {
        $objectIdentifier = $this->resolveObjectIdentifier($qid);
        if ($objectIdentifier !== null) {
            $state = $this->getKitodoPublicationState($this->resourcePathFor($objectIdentifier));
            if (!$this->canProceedWithStateForFileDelivery($state, $qid, $deliverInactive)) {
                throw new ForbiddenException(sprintf("Access to requested document %s is not permitted", $qid), 403);
            }
            $metsXml = $this->fetchMetsXml($objectIdentifier);
            $this->assertMayView($metsXml, $qid, $deliverInactive);
            $this->assertMayDownload($metsXml, $qid, $attachment, $deliverInactive);
            $this->deliverRemoteFile($objectIdentifier, $qid, $attachment, $metsXml);
        } else {
            if (!$this->isValidToken($deliverInactive, $qid)) {
                throw new ForbiddenException("Access is not permitted", 403);
            }
            $document = $this->documentRepository->findByIdentifier($qid);
            if ($document === null) {
                $msg = "Document not found";
                $this->response->setStatus(404, $msg);
                $this->response->setContent($msg);
                return;
            }
            $file = $document->getFileByFileIdentifier($attachment);
            if ($file === null) {
                throw new Exception(sprintf("Attachment %s/%s not found", $qid, $attachment), 404);
            }
            if (!$file->getDownload()) {
                throw new ForbiddenException(sprintf("Access to requested attachment %s/%s is not permitted", $qid, $attachment), 403);
            }
            $this->response->setHeader('Content-Type', $file->getContentType());
            $this->setFilenameFromDocument($document, $file);
            $resource = fopen($file->getFilePath(), 'rb');
            $stream = Utils::streamFor($resource);
            // FIXME This calls StreamInterface::__toString(). Is it buffering?
            $this->response->setContent($stream);
        }
    }

    /**
     * Send a file from Fedora. The access checks must be done before.
     *
     * @param string $objectIdentifier Fedora object identifier
     * @param string $qid Requested identifier, used for the fallback file name
     * @param string $attachment Attachment ID
     * @param string $metsXml METS of the document
     * @throws Exception If Fedora does not deliver the file
     */
    private function deliverRemoteFile(string $objectIdentifier, string $qid, string $attachment, string $metsXml): void
    {
        $resourceUri = $this->resourcePathFor($objectIdentifier, $attachment);
        // nginx sets DPF_ACCEL_PREFIX if it can send the file, so that the PHP worker is free
        $host = (string)$this->clientConfigurationManager->getFedoraHost();
        $endpoint = $this->clientConfigurationManager->getFedoraEndpoint();
        $accelPath = AccelRedirect::path(
            "http://$host/$endpoint/$resourceUri",
            (string)($_SERVER['DPF_ACCEL_PREFIX'] ?? ''),
            $host
        );
        $method = 'GET';
        if ($accelPath !== '') {
            $method = 'HEAD'; // nginx gets the content, only the headers are needed here
        }
        $client = $this->getAuthenticatedFedoraClient();
        try {
            $response = $client->request($method, $resourceUri);
        } catch (GuzzleException $exception) {
            throw new Exception($exception->getMessage(), $exception->getCode(), $exception);
        }
        $this->assertStatusOk($response, $resourceUri);
        $this->copyOrSetHeader($response,
            'Content-Disposition',
            'attachment; filename="' . str_replace([':'], "-", "$qid-$attachment.bin") . '"');
        $this->copyOrSetHeader($response, 'Content-Type');
        $this->overrideFilenameFromMets($metsXml, $response->getHeaderLine('Content-Type'));
        if ($accelPath !== '') {
            $this->response->setHeader('X-Accel-Redirect', $accelPath);
            return;
        }
        $this->copyOrSetHeader($response, 'Content-Length');
        // FIXME This calls StreamInterface::__toString(). Is it buffering?
        $this->response->setContent($response->getBody());
    }

    /**
     * Set the generated download filename for a file of a local document.
     *
     * @param \EWW\Dpf\Domain\Model\Document $document
     * @param \EWW\Dpf\Domain\Model\File $file
     */
    private function setFilenameFromDocument($document, $file): void
    {
        $downloadFiles = [];
        foreach ($document->getFile() as $candidate) {
            if ($candidate->getDownload()) {
                $downloadFiles[] = $candidate->getFileIdentifier();
            }
        }
        $fileIndex = array_search($file->getFileIdentifier(), $downloadFiles, true);
        $filename = (new FilenameGenerator())->generate(
            (string)$document->getXmlData(),
            (string)$document->getSlubInfoData(),
            (string)$this->clientConfigurationManager->getFedraCollectionNamespace(),
            (string)$file->getContentType(),
            $fileIndex === false ? 0 : $fileIndex,
            count($downloadFiles)
        );
        if ($filename !== '') {
            $this->response->setHeader('Content-Disposition', 'attachment; filename="' . $filename . '"');
        }
    }

    /**
     * Replace the Content-Disposition of a Fedora attachment with the generated download filename.
     *
     * The file position is unknown for Fedora objects, so every file gets the name of the first one.
     * Any failure keeps the header that was already set.
     *
     * @param string $metsXml METS of the document
     * @param string $mimeType MIME type of the attachment
     */
    private function overrideFilenameFromMets(string $metsXml, string $mimeType): void
    {
        try {
            $filename = (new FilenameGenerator())->generate(
                $metsXml,
                $metsXml,
                (string)$this->clientConfigurationManager->getFedraCollectionNamespace(),
                $mimeType,
                0,
                1
            );
            if ($filename !== '') {
                $this->response->setHeader('Content-Disposition', 'attachment; filename="' . $filename . '"');
            }
        } catch (Throwable $e) {
            // Keep the Content-Disposition set before.
        }
    }

    /**
     * Wrap actual request processing to catch Exceptions and translate them into a proper HTTP error response.
     *
     * @param ExtbaseRequestInterface $request
     * @param ExtbaseResponseInterface $response
     * @return void
     */
    public function processRequest(ExtbaseRequestInterface $request, ExtbaseResponseInterface $response): void
    {
        try {
            parent::processRequest($request, $response);
        } catch (Exception $exception) {
            [$status, $text] = self::errorAnswer((int)$exception->getCode());
            if ($status >= 500) {
                GeneralUtility::makeInstance(LogManager::class)->getLogger(__CLASS__)
                    ->error($exception->getMessage(), ['code' => $exception->getCode()]);
            }
            $response->setStatus($status);
            $response->setContent($text);
        }
    }

    /**
     * HTTP status and text for the visitor. The exception message can contain
     * internal addresses, so it only goes to the log.
     *
     * @param int $code Exception code, which can be an HTTP status
     * @return array{0: int, 1: string}
     */
    private static function errorAnswer(int $code): array
    {
        $texts = [
            403 => 'Access is not permitted',
            404 => 'Document not found',
            405 => 'Method not allowed',
            410 => 'Document not found',
        ];
        if (isset($texts[$code])) {
            return [$code, $texts[$code]];
        }
        if ($code < 500 || $code > 599) {
            $code = 500;
        }
        return [$code, 'The document is not available at the moment'];
    }

    /**
     * Check if the dispatched action is allowed in the current TypoScript setup.
     *
     * @throws ForbiddenException if dispatched action is not currently allowed
     * @throws BadRequestException if dispatched action is unknown
     */
    protected function initializeAction(): void
    {
        parent::initializeAction();

        $action = $this->request->getControllerActionName();

        if ($action !== 'index' && $this->isForbidden($action)) {
            $this->response->setStatus(403);
            throw new ForbiddenException();
        }

        // Fedora ignores a part after "#", but the database lookup of the embargo does not
        if ($this->request->hasArgument('qid') && !Identifier::isValid($this->request->getArgument('qid'))) {
            throw new Exception('Document not found', 404);
        }

        if (!empty($this->settings['api'])) {
            $this->secretKey = $this->settings['api']['deliverInactiveSecretKey'];
            $this->metsUriTemplate = $this->settings['api']['metsDisseminationUri'];
            $this->zipUriTemplate = $this->settings['api']['zipDisseminationUri'];
            $this->metsAccessCheckUriTemplate = $this->metsUriTemplate;
            if (!empty($this->settings['api']['metsAccessCheckUri'])) {
                $this->metsAccessCheckUriTemplate = $this->settings['api']['metsAccessCheckUri'];
            }
        }

        if (empty($this->secretKey) || $this->secretKey === 'CHANGE-ME-IN-SITE-TEMPLATE') {
            $this->secretKey = '';
        }
    }

    private function isForbidden(string $action): bool
    {
        $allowed =
            array_key_exists('allowedActions', $this->settings)
            && is_array($this->settings['allowedActions'])
            && in_array($action, $this->settings['allowedActions'], true);
        return !$allowed;
    }

    protected function initializeView(ViewInterface $view)
    {
        // remove default view
        $this->view = null;
    }
}

