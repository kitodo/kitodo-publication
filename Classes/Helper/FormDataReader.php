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

use EWW\Dpf\Domain\Model\DocumentFormField;
use EWW\Dpf\Domain\Model\File;
use EWW\Dpf\Domain\Model\FileValidationResults;
use EWW\Dpf\Domain\Model\MetadataObject;
use EWW\Dpf\Security\RemoteUrl;
use TYPO3\CMS\Core\Core\Environment;

class FormDataReader
{

    /**
     * documentTypeRepository
     *
     * @var \EWW\Dpf\Domain\Repository\DocumentTypeRepository
     * @TYPO3\CMS\Extbase\Annotation\Inject
     */
    protected $documentTypeRepository = null;

    /**
     * metadataPageRepository
     *
     * @var \EWW\Dpf\Domain\Repository\MetadataPageRepository
     * @TYPO3\CMS\Extbase\Annotation\Inject
     */
    protected $metadataPageRepository = null;

    /**
     * metadataGroupRepository
     *
     * @var \EWW\Dpf\Domain\Repository\MetadataGroupRepository
     * @TYPO3\CMS\Extbase\Annotation\Inject
     */
    protected $metadataGroupRepository = null;

    /**
     * metadataObjectRepository
     *
     * @var \EWW\Dpf\Domain\Repository\MetadataObjectRepository
     * @TYPO3\CMS\Extbase\Annotation\Inject
     */
    protected $metadataObjectRepository = null;

    /**
     * fileRepository
     *
     * @var \EWW\Dpf\Domain\Repository\FileRepository
     * @TYPO3\CMS\Extbase\Annotation\Inject
     */
    protected $fileRepository = null;

    /**
     * documentRepository
     *
     * @var \EWW\Dpf\Domain\Repository\DocumentRepository
     * @TYPO3\CMS\Extbase\Annotation\Inject
     */
    protected $documentRepository = null;

    /**
     * objectManager
     *
     * @var \TYPO3\CMS\Extbase\Object\ObjectManagerInterface
     * @TYPO3\CMS\Extbase\Annotation\Inject
     */
    protected $objectManager;

    /**
     *
     * @var \TYPO3\CMS\Extbase\Configuration\ConfigurationManagerInterface
     * @TYPO3\CMS\Extbase\Annotation\Inject
     */
    protected $configurationManager;

    /**
     * depositLicenseRepository
     *
     * @var \EWW\Dpf\Domain\Repository\DepositLicenseRepository
     * @TYPO3\CMS\Extbase\Annotation\Inject
     */
    protected $depositLicenseRepository = null;

    /**
     * formData
     *
     * @var array
     */
    protected $formData;

    /**
     * documentType
     *
     */
    protected $documentType;

    /**
     * uploadPath
     *
     */
    protected $uploadPath;

    /**
     * basePath
     *
     */
    protected $uploadBaseUrl;

    /**
     * Files and addresses that were not accepted
     *
     * @var string[]
     */
    protected $rejectedFiles = [];

    public function __construct()
    {

        $uploadFileUrl = new \EWW\Dpf\Helper\UploadFileUrl;

        $this->uploadBaseUrl = $uploadFileUrl->getUploadUrl() . "/";

        $this->uploadPath = Environment::getPublicPath() . "/" . $uploadFileUrl->getDirectory() . "/";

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
                if (is_array($value)) {
                    $formField = new FormField($key, array_shift($value));
                    $fields[]  = $formField;
                } else {
                    $formField = new FormField($key, $value);
                    $fields[]  = $formField;
                }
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
                // if (!$file->isPrimaryFile()) {
                //    $deletedFiles[] = $file;
                // }

                $deletedFiles[] = $file;
            }
        }

        return $deletedFiles;
    }

    /**
     * @return array
     */
    public function uploadErrors()
    {
        $errorFiles = $this->rejectedFiles;

        if (is_array($this->formData) && array_key_exists('metadata', $this->formData)) {
            foreach ($this->formData['metadata'] as $metadata) {
                if (is_array($metadata) && array_key_exists('file', $metadata)) {
                    if (
                        $metadata['file']['error'] != UPLOAD_ERR_OK &&
                        $metadata['file']['error'] != UPLOAD_ERR_NO_FILE
                    ) {
                        $errorFiles[] = $metadata['file']['name'];
                    }
                }
            }
        }

        return $errorFiles;
    }

    protected function getUrlFile($fileUrl, $primary = false, \EWW\Dpf\Domain\Model\File $file = null)
    {
        if (empty($file)) {
            $file = $this->objectManager->get(File::class);
        }

        $fileName = uniqid((string)time(), true);

        # get remote mimetype
        $file->setContentType('application/octet-stream');
        // A plain name is a file that is already stored. A path could leave the upload directory.
        if (!preg_match('/^\w[\w.\-]*$/D', $fileUrl)) {
            $response = RemoteUrl::probe($fileUrl);
            if ($response === null) {
                $this->rejectedFiles[] = $fileUrl;
                $fileUrl = $fileName;
            } elseif ($response['status'] === 200) {
                $file->setContentType($response['contentType']);
            }
        }

        $path_parts = pathinfo($fileUrl);
        $origFilename = $path_parts['filename']? $path_parts['filename'] : 'unknown-file-name';
        $origFilename .= $path_parts['extension']? '.'.$path_parts['extension'] : '';
        $file->setTitle($origFilename);

        $file->setLink($fileUrl);
        $file->setValidationResults(new FileValidationResults());
        $file->setPrimaryFile($primary);
        $file->setFileIdentifier(uniqid((string)time(), true));

        if ($primary) {
            if ($file->getDatastreamIdentifier()) {
                $file->setStatus(\EWW\Dpf\Domain\Model\File::STATUS_CHANGED);
                $file->setFileGroupDeleted(false);
            } else {
                $file->setStatus(\EWW\Dpf\Domain\Model\File::STATUS_ADDED);
            }
        } else {
            $file->setStatus(\EWW\Dpf\Domain\Model\File::STATUS_ADDED);
        }

        return $file;
    }

    protected function getUploadedFile($tmpFile, $primary = false, \EWW\Dpf\Domain\Model\File $file = null)
    {

        if (empty($file)) {
            $file = $this->objectManager->get(File::class);
        }

        $fileName = uniqid((string)time(), true);

        // The path can come from a normal form field. upload_copy_move() would copy any server file or URL.
        if (is_string($tmpFile['tmp_name']) && is_uploaded_file($tmpFile['tmp_name'])) {
            \TYPO3\CMS\Core\Utility\GeneralUtility::upload_copy_move($tmpFile['tmp_name'], $this->uploadPath . $fileName);
        } elseif ($tmpFile['error'] == UPLOAD_ERR_OK) {
            $this->rejectedFiles[] = $tmpFile['name'];
        }

        $finfo       = finfo_open(FILEINFO_MIME_TYPE);

        $contentType = '';

        if (file_exists($this->uploadPath . $fileName)) {
            $contentType = finfo_file($finfo, $this->uploadPath . $fileName);
        }

        finfo_close($finfo);

        $file->setContentType($contentType);

        $file->setTitle($tmpFile['name']);
        $file->setLink($fileName);
        $file->setValidationResults(new FileValidationResults());
        $file->setPrimaryFile($primary);
        $file->setFileIdentifier(uniqid((string)time(), true));

        if ($primary) {
            if ($file->getDatastreamIdentifier()) {
                $file->setStatus(\EWW\Dpf\Domain\Model\File::STATUS_CHANGED);
                $file->setFileGroupDeleted(false);
            } else {
                $file->setStatus(\EWW\Dpf\Domain\Model\File::STATUS_ADDED);
            }
        } else {
            $file->setStatus(\EWW\Dpf\Domain\Model\File::STATUS_ADDED);
        }

        return $file;
    }

    public function getDocumentForm()
    {
        $fields = $this->getFields();

        $documentForm = new \EWW\Dpf\Domain\Model\DocumentForm();
        $documentForm->setCsrfToken($this->formData['csrfToken']);
        $documentForm->setUid($this->documentType->getUid());
        $documentForm->setDisplayName($this->documentType->getDisplayName());
        $documentForm->setName($this->documentType->getName());
        $documentForm->setDocumentUid($this->formData['documentUid']);
        $documentForm->setFedoraPid($this->formData['fedoraPid']);
        $documentForm->setReservedFedoraPid($this->formData['reservedFedoraPid']);
        $documentForm->setValid(!empty($this->formData['validDocument']));
        if ($this->formData['comment']) {
            $documentForm->setComment($this->formData['comment']);
        }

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

            $documentFormPage->setAccessRestrictionRoles($metadataPage->getAccessRestrictionRoles());

            foreach ($page as $groupUid => $groupItem) {
                foreach ($groupItem as $groupItemIndex => $group) {
                    $metadataGroup     = $this->metadataGroupRepository->findByUid($groupUid);
                    $documentFormGroup = new \EWW\Dpf\Domain\Model\DocumentFormGroup();
                    $documentFormGroup->setUid($metadataGroup->getUid());
                    $documentFormGroup->setDisplayName($metadataGroup->getDisplayName());
                    $documentFormGroup->setName($metadataGroup->getName());
                    $documentFormGroup->setMandatory($metadataGroup->getMandatory());

                    $documentFormGroup->setAccessRestrictionRoles($metadataGroup->getAccessRestrictionRoles());

                    $documentFormGroup->setInfoText($metadataGroup->getInfoText());
                    $documentFormGroup->setGroupType($metadataGroup->getGroupType());
                    $documentFormGroup->setMaxIteration($metadataGroup->getMaxIteration());

                    $fileLabel = "";
                    $fileDownload = "";
                    $fileArchive = "";

                    $fileIdentifier = '';
                    if (array_key_exists('fileIdentifier', $group)) {
                        $fileIdentifier = array_shift($group['fileIdentifier']);
                        unset($group['fileIdentifier']);
                    }

                    // Needed for the suggestion compare feature
                    $documentFormGroup->setId($groupUid."-".$groupItemIndex);

                    foreach ($group as $objectUid => $objectItem) {

                        foreach ($objectItem as $objectItemIndex => $object) {

                            /** @var MetadataObject $metadataObject */
                            $metadataObject    = $this->metadataObjectRepository->findByUid($objectUid);

                            $documentFormField = new DocumentFormField();
                            $documentFormField->setUid($metadataObject->getUid());
                            $documentFormField->setDisplayName($metadataObject->getDisplayName());
                            $documentFormField->setName($metadataObject->getName());
                            $documentFormField->setMandatory($metadataObject->getMandatory());

                            $documentFormField->setAccessRestrictionRoles($metadataObject->getAccessRestrictionRoles());

                            $documentFormField->setConsent($metadataObject->getConsent());
                            $documentFormField->setDisplayDoiLink($metadataObject->isDisplayDoiLink());
                            $documentFormField->setValidation($metadataObject->getValidation());
                            $documentFormField->setValidationErrorMessage($metadataObject->getValidationErrorMessage());
                            $documentFormField->setValidator($metadataObject->getValidator());
                            $documentFormField->setMaxIteration($metadataObject->getMaxIteration());
                            $documentFormField->setInputOptionList($metadataObject->getInputOptionList());
                            $documentFormField->setInputField($metadataObject->getInputField());
                            $documentFormField->setFillOutService($metadataObject->getFillOutService());
                            $documentFormField->setGndFieldUid($metadataObject->getGndFieldUid());
                            $documentFormField->setMaxInputLength($metadataObject->getMaxInputLength());
                            $documentFormField->setHelpText($metadataObject->getHelpText());
                            $documentFormField->setExistingValue($object, $metadataObject->getDefaultValue());
                            $depositLicense = $this->depositLicenseRepository->findByUid($metadataObject->getDepositLicense());
                            $documentFormField->setDepositLicense($depositLicense);

                            $documentFormField->setId($groupUid . "-" . $groupItemIndex . "-" . $objectUid . "-" . $objectItemIndex);

                            $documentFormGroup->addItem($documentFormField);

                            if ($metadataGroup->isFileGroup()) {

                                // Use the existing file entry
                                $file = null;
                                $document = $this->documentRepository->findByUid($this->formData['documentUid']);
                                if ($document) {
                                    if ($metadataGroup->isPrimaryFileGroup()) {
                                        $file = $document->getPrimaryFile();
                                    } else {
                                        $file = $document->getFileByFileIdentifier($fileIdentifier);
                                    }
                                }

                                if ($metadataObject->isUploadField() ) {
                                    if ($object && is_array($object) &&
                                        array_key_exists('error', $object) &&
                                        $object['error'] != UPLOAD_ERR_NO_FILE)
                                    {
                                        if (empty($file)) {
                                            $file = $this->objectManager->get(File::class);
                                            $file = $this->getUploadedFile(
                                                $object,
                                                $metadataGroup->isPrimaryFileGroup(),
                                                $file);
                                            $documentFormField->setFile($file);
                                        } else {
                                            $file = $this->getUploadedFile(
                                                $object,
                                                $metadataGroup->isPrimaryFileGroup(),
                                                $file);
                                            $documentFormField->setFile($file);
                                        }

                                        $documentFormField->setValue($file->getLink());
                                        $fileIdentifier = $file->getFileIdentifier();
                                        $documentForm->addFile($file);

                                    } elseif ($object && !is_array($object)) {

                                        if (empty($file) || $object != $file->getLink()) {
                                            $file = $this->getUrlFile(
                                                $object,
                                                $metadataGroup->isPrimaryFileGroup(),
                                                $file
                                            );
                                        }

                                        $documentFormField->setFile($file);
                                        $fileIdentifier = $file->getFileIdentifier();
                                        $documentForm->addFile($file);
                                    }
                                } else {
                                    if ($metadataObject->isFileLabelField()) {
                                        $fileLabel = $object;
                                    }

                                    if ($metadataObject->isFileDownloadField()) {
                                        $fileDownload = !empty($object);
                                    }

                                    if ($metadataObject->isFileArchiveField()) {
                                        $fileArchive = !empty($object);
                                    }

                                }

                                if ($file) {
                                    $file->setLabel($fileLabel);
                                    $file->setDownload($fileDownload);
                                    $file->setArchive($fileArchive);
                                }

                            }
                        }
                    }

                    if (!$metadataGroup->isFileGroup() || $fileIdentifier) {
                        $documentFormPage->addItem($documentFormGroup);
                    }
                }
            }

            $documentForm->addItem($documentFormPage);
        }

        return $documentForm;
    }
}
