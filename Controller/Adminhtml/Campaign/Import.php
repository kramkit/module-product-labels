<?php
declare(strict_types=1);

namespace KramKit\ProductLabels\Controller\Adminhtml\Campaign;

use KramKit\ProductLabels\Controller\Adminhtml\CampaignAction;
use KramKit\ProductLabels\Model\Transfer;
use Magento\Backend\App\Action\Context;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\App\Request\DataPersistorInterface;
use Magento\Framework\Exception\LocalizedException;

class Import extends CampaignAction implements HttpPostActionInterface
{
    public const ADMIN_RESOURCE = 'KramKit_ProductLabels::import';
    public const STAGING_KEY = 'kramkit_productlabels_staged_import';
    public const APPLIED_KEY = 'kramkit_productlabels_applied_import';
    private const MAX_BYTES = 2 * 1024 * 1024;

    public function __construct(
        Context $context,
        private readonly Transfer $transfer,
        private readonly DataPersistorInterface $persistor
    ) {
        parent::__construct($context);
    }

    public function execute()
    {
        try {
            $operation = $this->getRequest()->getParam('operation', 'validate');
            if ($operation === 'apply') {
                $this->apply();
            } elseif ($operation === 'undo') {
                $this->undo();
            } elseif ($operation === 'discard') {
                $this->persistor->clear(self::STAGING_KEY);
                $this->messageManager->addSuccessMessage(__('The staged import was discarded.'));
            } else {
                $this->persistor->clear(self::STAGING_KEY);
                $content = $this->read();
                $report = $this->transfer->import($content, false, $this->actor());
                $this->persistor->set(self::STAGING_KEY, [
                    'content' => $content,
                    'result' => $report,
                    'token' => bin2hex(random_bytes(24)),
                ]);
                $this->messageManager->addSuccessMessage(__('The import preview is ready for review.'));
            }
        } catch (LocalizedException $error) {
            $this->messageManager->addErrorMessage($error->getMessage());
        }

        return $this->resultRedirectFactory->create()->setPath('productlabels/campaign/transfer');
    }

    private function read(): string
    {
        $file = $this->getRequest()->getFiles('upload');
        if (!is_array($file) || ($file['error'] ?? null) !== UPLOAD_ERR_OK || !is_string($file['tmp_name'] ?? null)
            || !is_uploaded_file($file['tmp_name'])) {
            throw new LocalizedException(__('Upload a JSON or CSV file.'));
        }
        $content = file_get_contents($file['tmp_name'], false, null, 0, self::MAX_BYTES + 1);
        if ($content === false || $content === '' || strlen($content) > self::MAX_BYTES) {
            throw new LocalizedException(__('The import file must contain data and be 2 MB or smaller.'));
        }
        return $content;
    }

    private function apply(): void
    {
        $staged = (array) $this->persistor->get(self::STAGING_KEY);
        $token = $this->getRequest()->getParam('staging_token');
        if (!is_string($token) || !isset($staged['content'], $staged['token']) || !hash_equals($staged['token'], $token)) {
            throw new LocalizedException(__('Validate the file again to apply the current import.'));
        }
        $report = $this->transfer->import($staged['content'], true, $this->actor(), $staged['result']['digest']);
        $this->persistor->clear(self::STAGING_KEY);
        if ($report['batch']) {
            $updated = count(array_filter($report['batch'], static fn (array $row): bool => empty($row['withdraw'])));
            $this->persistor->set(self::APPLIED_KEY, [
                'batch' => $report['batch'],
                'updated' => $updated,
                'created' => count($report['batch']) - $updated,
                'token' => bin2hex(random_bytes(24)),
                'actor' => $this->actor(),
            ]);
        }
        $this->messageManager->addSuccessMessage(__('%1 campaigns were imported as drafts.', (int) $report['count']));
    }

    private function undo(): void
    {
        if (!$this->_authorization->isAllowed('KramKit_ProductLabels::restore')) {
            throw new LocalizedException(__('You need revision restore permission to undo an import.'));
        }
        $applied = (array) $this->persistor->get(self::APPLIED_KEY);
        $token = $this->getRequest()->getParam('undo_token');
        if (!is_string($token) || !isset($applied['token'], $applied['batch'], $applied['actor'])
            || $applied['actor'] !== $this->actor() || !hash_equals($applied['token'], $token)) {
            throw new LocalizedException(__('Review the current import batch before restoring its previous drafts.'));
        }

        $restored = $this->transfer->undo($applied['batch'], $this->actor());
        $this->persistor->clear(self::APPLIED_KEY);
        $this->messageManager->addSuccessMessage(__('Undid import changes for %1 campaigns.', $restored));
    }
}
