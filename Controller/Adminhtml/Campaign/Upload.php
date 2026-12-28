<?php
declare(strict_types=1);

namespace KramKit\ProductLabels\Controller\Adminhtml\Campaign;

use KramKit\ProductLabels\Controller\Adminhtml\CampaignAction;
use KramKit\ProductLabels\Model\Assets;
use Magento\Backend\App\Action\Context;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\Controller\Result\Json;
use Magento\Framework\Controller\Result\JsonFactory;
use Magento\Framework\Exception\LocalizedException;
use Psr\Log\LoggerInterface;

class Upload extends CampaignAction implements HttpPostActionInterface
{
    public const ADMIN_RESOURCE = 'KramKit_ProductLabels::assets';

    public function __construct(
        Context $context,
        private readonly Assets $assets,
        private readonly JsonFactory $json,
        private readonly LoggerInterface $logger
    ) {
        parent::__construct($context);
    }

    public function execute(): Json
    {
        $result = $this->json->create()->setHeader('Cache-Control', 'no-store', true);
        try {
            return $result->setData(['path' => $this->assets->upload('asset')]);
        } catch (LocalizedException $error) {
            return $result->setHttpResponseCode(422)->setData(['error' => $error->getMessage()]);
        } catch (\Throwable $error) {
            $this->logger->error('Product label image upload failed', ['exception' => $error]);
            return $result->setHttpResponseCode(500)->setData(['error' => (string) __('The image could not be saved.')]);
        }
    }
}
