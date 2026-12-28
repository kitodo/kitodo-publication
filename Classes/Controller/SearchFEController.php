<?php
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

use EWW\Dpf\Helper\LatestPublicationsQuery;
use EWW\Dpf\Helper\PdfTextSearch;
use TYPO3\CMS\Core\Log\LogManager;
use TYPO3\CMS\Core\Utility\GeneralUtility;
use TYPO3\CMS\Core\Utility\MathUtility;

/**
 * SearchFEController
 */
class SearchFEController extends \EWW\Dpf\Controller\AbstractSearchController
{
    /** Authors per hit in the result list. */
    const MAX_AUTHORS = 3;

    /** @var bool the request is a search form with input */
    private $formSent = false;

    /**
     * action
     * @var string
     */
    protected $action;

    /**
     * query
     * @var array
     */
    protected $query;

    /**
     * current page
     * @var int
     */
    protected $currentPage;

    /**
     * type
     * @var string
     */
    protected $type = 'object';

    /**
     * result list
     * @var array
     */
    protected $resultList;

    /**
     * documenTypeRepository
     *
     * @var \EWW\Dpf\Domain\Repository\DocumentTypeRepository
     * @inject
     */
    protected $documentTypeRepository;

    /**
     * __construct
     */
    public function __construct()
    {
        // get session data
        $session = $this->getSessionData('tx_dpf_frontendsearch');
        // The plain link to the search page starts empty, only links of the search itself keep the last search.
        if (\TYPO3\CMS\Core\Utility\GeneralUtility::_GET('tx_dpf_frontendsearch') === null) {
            $session = [];
        }
        // The parameter can also be a text instead of a list, "??" handles both.
        // get action
        $action = \TYPO3\CMS\Core\Utility\GeneralUtility::_GET('tx_dpf_frontendsearch')['action'] ?? null;
        // get query
        $query = \TYPO3\CMS\Core\Utility\GeneralUtility::_POST('tx_dpf_frontendsearch')['query'] ?? null;
        // get current page
        $currentPage = \TYPO3\CMS\Core\Utility\GeneralUtility::_GET('tx_dpf_frontendsearch')['@widget_0']['currentPage'] ?? null;

        // set action
        if ($action == 'extendedSearch' ||
            ($action != 'search' && (!empty($session) && key($session) == 'extendedSearch'))) {
            $this->action = 'extendedSearch';
        } else {
            $this->action = 'search';
        }

        // set query
        if ((!empty($query))) {
            $this->query = $this->filterSafelyParameters($query);
            $this->currentPage = 1;
            $this->formSent = true;
        } else {
            // restore query
            $this->query = (!empty($session[$this->action]['query'])) ? $session[$this->action]['query'] : array();
            // switch between the normal results and the results with PDF text
            $pdfText = \TYPO3\CMS\Core\Utility\GeneralUtility::_GET('tx_dpf_frontendsearch')['pdfText'] ?? null;
            if ($pdfText !== null && $this->action == 'search' && $this->query) {
                $this->query['pdfText'] = !empty($pdfText);
                $currentPage = $currentPage ?: 1;
            }
            // set current page
            if ((!empty($currentPage))) {
                $this->currentPage = MathUtility::forceIntegerInRange($currentPage, 1);
            } elseif (!empty($session[$this->action]['currentPage'])) {
                // restore current page
                $this->currentPage = MathUtility::forceIntegerInRange($session[$this->action]['currentPage'], 1);
            }
        }
    }

    /**
     * initializes the search action
     *
     * @return void
     * @throws \TYPO3\CMS\Extbase\Mvc\Exception\StopActionException
     */
    public function initializeSearchAction()
    {
        if ($this->action == 'extendedSearch') {
            $this->forward('extendedSearch');
        }
        $this->redirectSentForm();
    }

    /**
     * action search
     * @return void
     */
    public function searchAction()
    {
        try {
            if (!empty($this->query['fulltext'])) {
                $query = $this->searchFulltext($this->query['fulltext']);
                if (empty($this->settings['pdfTextSearch'])) {
                    $this->resultList = $this->getResults($query);
                } else {
                    $this->searchWithPdfTextChoice($query);
                }
                $this->setSession();
                $this->viewAssign();
            } else {
                $this->assignLatest();
            }
        } catch (\Exception $exception) {
            $severity = \TYPO3\CMS\Core\Messaging\AbstractMessage::ERROR;
            $key = 'LLL:EXT:dpf/Resources/Private/Language/locallang.xlf:error.unexpected';
            $message = \TYPO3\CMS\Extbase\Utility\LocalizationUtility::translate($key, 'dpf');

            $this->addFlashMessage(
                $message,
                '',
                $severity,
                true
            );
        }
    }

    /**
     * Loads the result list with or without the PDF text, and the number of documents for the other choice.
     *
     * @param array $query
     * @return void
     */
    private function searchWithPdfTextChoice($query)
    {
        $this->view->assign('pdfTextChoice', null);

        $pdfTextQuery = PdfTextSearch::extend($query, $this->query['fulltext']);
        $active = !empty($this->query['pdfText']) && $pdfTextQuery !== $query;
        $otherQuery = $pdfTextQuery;
        if ($active) {
            $otherQuery = $query;
            $query = $pdfTextQuery;
        }

        $this->resultList = $this->getResults($query);
        if ($otherQuery === $query) {
            return;
        }

        if ($active) {
            $this->describePdfText();
        }

        try {
            $otherQuery['body']['size'] = 0;
            $total = (int) $this->resultList['total'];
            $otherTotal = (int) $this->getResultList($otherQuery, $this->type)['total'];
            $choice = PdfTextSearch::choice($active, $total, $otherTotal);
            if ($active) {
                $choice = PdfTextSearch::choice($active, $otherTotal, $total);
            }
            $this->view->assign('pdfTextChoice', $choice);
        } catch (\Exception $exception) {
            // The results are there, only the switch is missing.
            $this->logError('PDF text search: ' . $exception->getMessage());
        }
    }

    /**
     * Adds a passage of the PDF text and its page to the hits.
     *
     * @return void
     */
    private function describePdfText()
    {
        $hits = $this->resultList['hits'] ?? [];
        $pages = [];
        try {
            $pageQuery = PdfTextSearch::pageQuery($hits, $this->query['fulltext']);
            if ($pageQuery) {
                $pages = PdfTextSearch::pages($this->getResultList($pageQuery, $this->type));
            }
        } catch (\Exception $exception) {
            $this->logError('Pages of the PDF text: ' . $exception->getMessage());
        }

        foreach (PdfTextSearch::describe($hits, $this->query['fulltext'], $pages) as $key => $note) {
            $this->resultList['hits'][$key]['pdfText'] = $note;
        }
    }

    /**
     * @param string $message
     * @return void
     */
    protected function logError($message)
    {
        GeneralUtility::makeInstance(LogManager::class)->getLogger(__CLASS__)->error($message);
    }

    /**
     * initializes the extended search action
     *
     * @return void
     * @throws \TYPO3\CMS\Extbase\Mvc\Exception\StopActionException
     */
    public function initializeExtendedSearchAction()
    {
        if ($this->action == 'search') {
            $this->forward('search');
        }
        $this->redirectSentForm();
    }

    /**
     * Shows the results at a normal address, so that the back button does not send the form again.
     * The actions catch all exceptions, also the one of the redirect. So this has to happen before them.
     *
     * @return void
     * @throws \TYPO3\CMS\Extbase\Mvc\Exception\StopActionException
     */
    private function redirectSentForm()
    {
        if ($this->formSent && is_array($this->query) && array_filter($this->query)) {
            $this->setSession();
            $this->redirect($this->action);
        }
    }

    /**
     * action extendedSearch
     * @return void
     */
    public function extendedSearchAction()
    {
        try {
            $this->docTypes();
            if (!empty(implode('', $this->query))) {
                $query = $this->extendedSearch($this->query);
                $this->resultList = $this->getResults($query);
                $this->setSession();
                $this->viewAssign();
            } else {
                $this->assignLatest();
            }
        } catch (\Exception $exception) {
            $severity = \TYPO3\CMS\Core\Messaging\AbstractMessage::ERROR;
            $key = 'LLL:EXT:dpf/Resources/Private/Language/locallang.xlf:error.unexpected';
            $message = \TYPO3\CMS\Extbase\Utility\LocalizationUtility::translate($key, 'dpf');

            $this->addFlashMessage(
                $message,
                '',
                $severity,
                true
            );
        }
    }

    /**
     * Assigns the latest publications, if the plugin setting latestDocuments is set.
     * A failure only hides the list, because the visitor did not search for anything.
     *
     * @return void
     */
    private function assignLatest()
    {
        if (empty($this->settings['latestDocuments'])) {
            return;
        }

        try {
            $query = LatestPublicationsQuery::build($this->resultsFilter(array()), $this->settings['latestDocuments']);
            if ($query) {
                $this->view->assign('latest', $this->getResultList($query, $this->type)['hits']);
            }
        } catch (\Exception $exception) {
            $this->logError('Latest publications: ' . $exception->getMessage());
        }
    }

    /**
     * elastic searc
     * @param  array $query
     * @return array $results
     */
    private function getResults($query)
    {
        $size = $this->settings['list']['paginate']['itemsPerPage'];
        $this->currentPage = min($this->currentPage, max(1, self::numberOfPages(self::MAX_HITS, $size)));

        $query['body']['from'] = ($this->currentPage - 1) * $size;
        $query['body']['size'] = $size;

        $resultList = $this->getResultList($query, $this->type);

        $typeNames = $this->documentTypeNames();
        foreach ($resultList['hits'] ?? [] as $key => $hit) {
            $content = $hit['_source']['_dissemination']['_content'] ?? [];
            $resultList['hits'][$key]['authors'] = self::shortAuthors($content['author'] ?? []);
            $resultList['hits'][$key]['type'] = $typeNames[$content['doctype'] ?? ''] ?? '';
        }

        return $resultList;
    }

    /**
     * Some publications have more than 100 authors, the result list shows three.
     *
     * @param array|null $authors
     * @return string
     */
    public static function shortAuthors($authors)
    {
        $authors = array_diff(array_map('trim', (array) $authors), ['']);
        $names = implode(', ', array_slice($authors, 0, self::MAX_AUTHORS));
        if (count($authors) > self::MAX_AUTHORS) {
            $names .= ' et al.';
        }

        return $names;
    }

    /**
     * action showSearchForm
     * dummy action for showSearchForm Action used in sidebar
     * @return void
     */
    public static function showSearchFormAction()
    {

    }

    /**
     * set session data
     * @return void
     */
    private function setSession()
    {
        $session[$this->action] = array (
                'query'       => $this->query,
                'currentPage' => $this->currentPage
            );
        $this->setSessionData('tx_dpf_frontendsearch', $session);
    }

    /**
     * create docTypes
     * @return void
     */
    private function docTypes()
    {
        // add empty field
        $docTypeArray = [0 => ' '] + $this->documentTypeNames();
        asort($docTypeArray);
        $this->view->assign('docTypes', $docTypeArray);
    }

    /**
     * @return array display names of the document types by their name
     */
    protected function documentTypeNames()
    {
        $names = [];
        foreach ($this->documentTypeRepository->findAll() as $documentType) {
            $names[$documentType->getName()] = $documentType->getDisplayName();
        }

        return $names;
    }

    /**
     * create view
     * @return void
     */
    private function viewAssign()
    {
        $this->view->assign('query',       $this->query);
        $this->view->assign('resultList',  $this->resultList);
        $this->view->assign('currentPage', $this->currentPage);
    }
}
