<?php
declare(strict_types=1);

namespace KramKit\ProductLabels\Controller\Adminhtml\Campaign;

use KramKit\ProductLabels\Controller\Adminhtml\CampaignAction;
use KramKit\ProductLabels\Model\BrandPalette;
use Magento\Backend\App\Action\Context;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\Controller\Result\Json;
use Magento\Framework\Controller\Result\JsonFactory;
use Magento\Framework\Exception\LocalizedException;
use Psr\Log\LoggerInterface;

class Palette extends CampaignAction implements HttpPostActionInterface
{
    public const ADMIN_RESOURCE = 'KramKit_ProductLabels::edit';

    public function __construct(
        Context $context,
        private readonly BrandPalette $palette,
        private readonly JsonFactory $json,
        private readonly LoggerInterface $logger
    ) {
        parent::__construct($context);
    }

    public function execute(): Json
    {
        $result = $this->json->create()->setHeader('Cache-Control', 'private, no-store', true);
        try {
            $store = $this->id('store');
            $slot = $this->id('slot');
            $versions = match ($this->getRequest()->getParam('operation')) {
                'read' => $this->palette->versions($store, $slot),
                'save' => $this->palette->append($store, $slot, $this->getRequest()->getParams(), $this->actor()),
                default => throw new LocalizedException(__('Choose a palette operation.')),
            };
            return $result->setData(['versions' => $versions]);
        } catch (LocalizedException $e) {
            return $result->setHttpResponseCode(422)->setData(['error' => $e->getMessage()]);
        } catch (\Throwable $e) {
            $this->logger->error('Could not access brand colors.', ['exception' => $e]);
            return $result->setHttpResponseCode(500)->setData(['error' => __('The palette is unavailable.')]);
        }
    }
}
