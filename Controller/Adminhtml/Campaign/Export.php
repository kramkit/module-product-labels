<?php
declare(strict_types=1);

namespace KramKit\ProductLabels\Controller\Adminhtml\Campaign;

use KramKit\ProductLabels\Controller\Adminhtml\CampaignAction;
use KramKit\ProductLabels\Model\Transfer;
use Magento\Backend\App\Action\Context;
use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\Controller\Result\RawFactory;
use Magento\Framework\Exception\LocalizedException;

class Export extends CampaignAction implements HttpGetActionInterface
{
    public const ADMIN_RESOURCE = 'KramKit_ProductLabels::import';

    public function __construct(
        Context $context,
        private readonly Transfer $transfer,
        private readonly RawFactory $raw
    ) {
        parent::__construct($context);
    }

    public function execute()
    {
        $ids = [];
        foreach ((array) $this->getRequest()->getParam('ids', []) as $id) {
            if (is_scalar($id) && (int) $id > 0) {
                $ids[] = (int) $id;
            }
        }
        if (!$ids && $this->getRequest()->getParam('selection')) {
            $this->messageManager->addErrorMessage(__('Select at least one campaign to export.'));
            return $this->resultRedirectFactory->create()->setPath('productlabels/campaign/index');
        }
        try {
            $content = $this->transfer->export(array_values(array_unique($ids)));
            return $this->raw->create()
                ->setHeader('Content-Type', 'application/json; charset=utf-8', true)
                ->setHeader('Content-Disposition', 'attachment; filename="product-labels.json"', true)
                ->setHeader('X-Content-Type-Options', 'nosniff', true)
                ->setHeader('Cache-Control', 'no-store', true)
                ->setContents($content);
        } catch (LocalizedException $error) {
            $this->messageManager->addErrorMessage($error->getMessage());
            return $this->resultRedirectFactory->create()->setPath('productlabels/campaign/index');
        }
    }
}
