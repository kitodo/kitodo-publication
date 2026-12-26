<?php
namespace EWW\Dpf\Helper;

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

use EWW\Dpf\Domain\Model\File;
use TYPO3\CMS\Core\Log\LogManager;
use TYPO3\CMS\Core\Utility\GeneralUtility;

class FormDataReader
{

    /**
     * documentTypeRepository
     *
     * @var \EWW\Dpf\Domain\Repository\DocumentTypeRepository
     * @inject
     */
    protected $documentTypeRepository = null;

    /**
     * metadataPageRepository
     *
     * @var \EWW\Dpf\Domain\Repository\MetadataPageRepository
     * @inject
     */
    protected $metadataPageRepository = null;

    /**
     * metadataGroupRepository
     *
     * @var \EWW\Dpf\Domain\Repository\MetadataGroupRepository
     * @inject
     */
    protected $metadataGroupRepository = null;

    /**
     * metadataObjectRepository
     *
     * @var \EWW\Dpf\Domain\Repository\MetadataObjectRepository
     * @inject
     */
    protected $metadataObjectRepository = null;

    /**
     * fileRepository
     *
     * @var \EWW\Dpf\Domain\Repository\FileRepository
     * @inject
     */
    protected $fileRepository = null;

    /**
     * documentRepository
     *
     * @var \EWW\Dpf\Domain\Repository\DocumentRepository
     * @inject
     */
    protected $documentRepository = null;

    /**
     * objectManager
     *
     * @var \TYPO3\CMS\Extbase\Object\ObjectManagerInterface
     * @inject
     */
    protected $objectManager;

    /**
     *
     * @var \TYPO3\CMS\Extbase\Configuration\ConfigurationManagerInterface
     * @inject
     */
    protected $configurationManager;

    /**
     * formData
     *
     * @var array
     */
    protected $formData;

    /**
     * documentType
     *
     * @var
     */
    protected $documentType;

    /**
     * uploadPath
     *
     * @var
     */
    protected $uploadPath;

    /**
     * basePath
     *
     * @var
     */
    protected $uploadBaseUrl;

    /**
     * True if an uploaded file could not be stored
     *
     * @var bool
     */
    protected $storingFailed = false;

    public function __construct()
    {

        $uploadFileUrl = new \EWW\Dpf\Helper\UploadFileUrl;

        $this->uploadBaseUrl = $uploadFileUrl->getUploadUrl() . "/";

        $this->uploadPath = PATH_site . $uploadFileUrl->getDirectory() . "/";

    }

    /**
     *
     * @param array $formData
     */
    public function setFormData($formData)
    {
        if (is_array($formData)) {
            array_walk_recursive($formData, function (&$value) {
                if (is_string($value)) {
                    $value = self::removeInvalidXmlCharacters($value);
                }
            });
        }

        $this->formData     = $formData;
        $this->documentType = $this->documentTypeRepository->findByUid($formData['type']);
    }

    /**
     * For a new document. The uids come from the request, so without this
     * a visitor could change documents and files of others.
     */
    public static function withoutExistingRecords(array $formData): array
    {
        return array_diff_key($formData, array_flip(['documentUid', 'primFile', 'secFiles', 'deleteFile']));
    }

    /**
     * Text copied from Word or a PDF can contain invisible control characters.
     * XML does not allow them, the document could not be saved.
     * A space replaces them, because Word uses one of them as a line break.
     */
    protected static function removeInvalidXmlCharacters(string $text): string
    {
        return preg_replace(
            '/[^\x{9}\x{A}\x{D}\x{20}-\x{D7FF}\x{E000}-\x{FFFD}\x{10000}-\x{10FFFF}]+/u',
            ' ',
            mb_scrub($text, 'UTF-8')
        );
    }

    protected function getFields()
    {

        $fields = array();

        if (is_array($this->formData['metadata'])) {
            foreach ($this->formData['metadata'] as $key => $value) {
                $formField = new \EWW\Dpf\Helper\FormField($key, $value);
                $fields[]  = $formField;
            }
        }

        return $fields;
    }

    protected function getDeletedFiles()
    {

        $deletedFiles = array();

        if (is_array($this->formData['deleteFile'])) {
            foreach ($this->formData['deleteFile'] as $key => $value) {

                $file = $this->fileRepository->findByUid($value);

                // Deleting the primary file is not allowed.
                if (!$file->isPrimaryFile()) {
                    $deletedFiles[] = $file;
                }

            }
        }

        return $deletedFiles;
    }

    protected function getNewAndUpdatedFiles()
    {

        $frameworkConfiguration = $this->configurationManager->getConfiguration(\TYPO3\CMS\Extbase\Configuration\ConfigurationManagerInterface::CONFIGURATION_TYPE_FRAMEWORK);
        $fullTextLabel          = $frameworkConfiguration['settings']['defaultValue']['fullTextLabel'];

        $newFiles = array();

        // Primary file
        if ($this->formData['primaryFile'] && $this->formData['primaryFile']['error'] != 4) {

            // Use the existing file entry
            $file     = null;
            $document = $this->documentRepository->findByUid($this->formData['documentUid']);
            if ($document) {
                $file = $this->fileRepository->getPrimaryFileByDocument($document);
            }

            $newPrimaryFile = $this->getUploadedFile($this->formData['primaryFile'], true, $file);
            $newPrimaryFile->setLabel($fullTextLabel);

            $newFiles[] = $newPrimaryFile;
        }

        if (is_array($this->formData['primFile'])) {

            foreach ($this->formData['primFile'] as $fileId => $fileData) {

                $file       = $this->fileRepository->findByUID($fileId);
                $fileStatus = $file->getStatus();

                if (empty($fileData['label'])) {
                    $fileData['label'] = $fullTextLabel;
                }

                if ($file->getLabel() != $fileData['label'] ||
                    $file->getDownload() != !empty($fileData['download']) ||
                    $file->getArchive() != !empty($fileData['archive'])) {

                    $file->setLabel($fileData['label']);
                    $file->setDownload(!empty($fileData['download']));
                    $file->setArchive(!empty($fileData['archive']));

                    if (empty($fileStatus)) {
                        $file->setStatus(\EWW\Dpf\Domain\Model\File::STATUS_CHANGED);
                    }

                    $newFiles[] = $file;
                }
            }

        }

        // Secondary files
        if (is_array($this->formData['secondaryFiles'])) {
            foreach ($this->formData['secondaryFiles'] as $tmpFile) {
                if ($tmpFile['error'] != 4) {
                    $f          = $this->getUploadedFile($tmpFile);
                    $newFiles[] = $f;
                }
            }
        }

        if (is_array($this->formData['secFiles'])) {

            foreach ($this->formData['secFiles'] as $fileId => $fileData) {

                $file       = $this->fileRepository->findByUID($fileId);
                $fileStatus = $file->getStatus();

                if ($file->getLabel() != $fileData['label'] ||
                    $file->getDownload() != !empty($fileData['download']) ||
                    $file->getArchive() != !empty($fileData['archive'])) {

                    $file->setLabel($fileData['label']);
                    $file->setDownload(!empty($fileData['download']));
                    $file->setArchive(!empty($fileData['archive']));

                    if (empty($fileStatus)) {
                        $file->setStatus(\EWW\Dpf\Domain\Model\File::STATUS_CHANGED);
                    }

                    $newFiles[] = $file;
                }
            }

        }

        return $newFiles;

    }

    public function uploadError()
    {
        if ($this->storingFailed) {
            return true;
        }

        if ($this->formData['primaryFile'] && $this->formData['primaryFile']['error'] != 0) {
            return true;
        }

        if (is_array($this->formData['secondaryFiles'])) {
            foreach ($this->formData['secondaryFiles'] as $tmpFile) {
                if ($tmpFile['error'] != 0 && $tmpFile['error'] != 4) {
                    return true;
                }
            }
        }

        return false;
    }

    protected function isUploadedFile($path): bool
    {
        return is_string($path) && is_uploaded_file($path);
    }

    protected function getUploadedFile($tmpFile, $primary = false, \EWW\Dpf\Domain\Model\File $file = null)
    {

        if (empty($file)) {
            $file = $this->objectManager->get(File::class);
        }

        $fileName = explode('.', uniqid(time(), true))[0];

        // The path can come from a normal form field. upload_copy_move() would copy any server file or URL.
        if ($this->isUploadedFile($tmpFile['tmp_name'])) {
            GeneralUtility::upload_copy_move($tmpFile['tmp_name'], $this->uploadPath . $fileName);
        }

        $contentType = '';
        if (is_file($this->uploadPath . $fileName)) {
            $finfo       = finfo_open(FILEINFO_MIME_TYPE);
            $contentType = finfo_file($finfo, $this->uploadPath . $fileName);
            finfo_close($finfo);
        } else {
            // The controller asks uploadError() and rejects the form.
            $this->storingFailed = true;
            GeneralUtility::makeInstance(LogManager::class)->getLogger(__CLASS__)->error(
                'Upload failed, see UPLOAD_ERR_* in the PHP manual for the error number',
                ['error' => $tmpFile['error'], 'size' => $tmpFile['size'], 'documentUid' => $this->formData['documentUid']]
            );
        }

        $ext = \EWW\Dpf\Service\FilenameGenerator::mimeToExtension($contentType);
        if ($ext !== '') {
            $newFileName = $fileName . $ext;
            rename($this->uploadPath . $fileName, $this->uploadPath . $newFileName);
            $fileName = $newFileName;
        }

        $file->setContentType($contentType);

        $file->setTitle($tmpFile['name']);
        $file->setLabel($tmpFile['label']);
        $file->setDownload(!empty($tmpFile['download']));
        $file->setArchive(!empty($tmpFile['archive']));
        $file->setLink($this->uploadBaseUrl . $fileName);
        $file->setPrimaryFile($primary);

        if ($primary) {
            if ($file->getDatastreamIdentifier()) {
                $file->setStatus(\EWW\Dpf\Domain\Model\File::STATUS_CHANGED);
            } else {
                $file->setStatus(\EWW\Dpf\Domain\Model\File::STATUS_ADDED);
            }
        } else {
            $file->setStatus(\EWW\Dpf\Domain\Model\File::STATUS_ADDED);
        }

        return $file;
    }

    /**
     * The id comes from a hidden form field and later goes into a request header.
     * Without a valid id, a new one is reserved when the document is released.
     */
    protected function getQucosaId(): string
    {
        $qucosaId = $this->formData['qucosaId'] ?? '';
        if (is_string($qucosaId) && preg_match('/\Aqucosa:[0-9]+\z/', $qucosaId)) {
            return $qucosaId;
        }
        return '';
    }

    public function getDocumentForm()
    {

        $fields = $this->getFields();

        $documentForm = new \EWW\Dpf\Domain\Model\DocumentForm();
        $documentForm->setUid($this->documentType->getUid());
        $documentForm->setDisplayName($this->documentType->getDisplayName());
        $documentForm->setName($this->documentType->getName());
        $documentForm->setDocumentUid($this->formData['documentUid']);
        $documentForm->setQucosaId($this->getQucosaId());
        $documentForm->setValid(!empty($this->formData['validDocument']));

        $documentData = array();

        foreach ($fields as $field) {
            $pageUid    = $field->getPageUid();
            $groupUid   = $field->getGroupUid();
            $groupIndex = $field->getGroupIndex();
            $fieldUid   = $field->getFieldUid();
            $fieldIndex = $field->getFieldIndex();
            $value      = $field->getValue();

            $documentData[$pageUid][$groupUid][$groupIndex][$fieldUid][$fieldIndex] = $value;
        }

        foreach ($documentData as $pageUid => $page) {
            $metadataPage     = $this->metadataPageRepository->findByUid($pageUid);
            $documentFormPage = new \EWW\Dpf\Domain\Model\DocumentFormPage();
            $documentFormPage->setUid($metadataPage->getUid());
            $documentFormPage->setDisplayName($metadataPage->getDisplayName());
            $documentFormPage->setName($metadataPage->getName());
            $documentFormPage->setBackendOnly($metadataPage->getBackendOnly());

            foreach ($page as $groupUid => $groupItem) {
                foreach ($groupItem as $group) {
                    $metadataGroup     = $this->metadataGroupRepository->findByUid($groupUid);
                    $documentFormGroup = new \EWW\Dpf\Domain\Model\DocumentFormGroup();
                    $documentFormGroup->setUid($metadataGroup->getUid());
                    $documentFormGroup->setDisplayName($metadataGroup->getDisplayName());
                    $documentFormGroup->setName($metadataGroup->getName());
                    $documentFormGroup->setMandatory($metadataGroup->getMandatory());
                    $documentFormGroup->setBackendOnly($metadataGroup->getBackendOnly());
                    $documentFormGroup->setMaxIteration($metadataGroup->getMaxIteration());

                    foreach ($group as $objectUid => $objectItem) {
                        foreach ($objectItem as $objectItem => $object) {
                            $metadataObject    = $this->metadataObjectRepository->findByUid($objectUid);
                            $documentFormField = new \EWW\Dpf\Domain\Model\DocumentFormField();
                            $documentFormField->setUid($metadataObject->getUid());
                            $documentFormField->setDisplayName($metadataObject->getDisplayName());
                            $documentFormField->setName($metadataObject->getName());
                            $documentFormField->setMandatory($metadataObject->getMandatory());
                            $documentFormField->setBackendOnly($metadataObject->getBackendOnly());
                            $documentFormField->setConsent($metadataObject->getConsent());
                            $documentFormField->setValidation($metadataObject->getValidation());
                            $documentFormField->setDataType($metadataObject->getDataType());
                            $documentFormField->setMaxIteration($metadataObject->getMaxIteration());
                            $documentFormField->setInputOptions($metadataObject->getInputOptionList());
                            $documentFormField->setInputField($metadataObject->getInputField());
                            $documentFormField->setFillOutService($metadataObject->getFillOutService());
                            $documentFormField->setGndFieldUid($metadataObject->getGndFieldUid());
                            $documentFormField->setMaxInputLength($metadataObject->getMaxInputLength());
                            $documentFormField->setValue($object, $metadataObject->getDefaultValue());

                            $documentFormGroup->addItem($documentFormField);
                        }
                    }

                    $documentFormPage->addItem($documentFormGroup);
                }
            }

            $documentForm->addItem($documentFormPage);
        }

        $documentForm->setDeletedFiles($this->getDeletedFiles());

        $documentForm->setNewFiles($this->getNewAndUpdatedFiles());

        return $documentForm;
    }

}
