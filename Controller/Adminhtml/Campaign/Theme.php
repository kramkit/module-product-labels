<?php
declare(strict_types=1);

namespace KramKit\ProductLabels\Controller\Adminhtml\Campaign;

use KramKit\ProductLabels\Controller\Adminhtml\CampaignAction;
use KramKit\ProductLabels\Model\Config;
use KramKit\ProductLabels\Model\Review;
use KramKit\ProductLabels\Model\Storefront\ThemeTicket;
use KramKit\ProductLabels\Model\Storefront\FitPlan;
use KramKit\ProductLabels\Model\Validator;
use KramKit\ProductLabels\Ui\CampaignForm;
use KramKit\ProductLabels\Ui\ReviewContext;
use Magento\Backend\App\Action\Context;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\Controller\Result\Json;
use Magento\Framework\Controller\Result\JsonFactory;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\UrlInterface;
use Magento\Store\Model\StoreManagerInterface;
use Psr\Log\LoggerInterface;

class Theme extends CampaignAction implements HttpPostActionInterface
{
    public const ADMIN_RESOURCE = 'KramKit_ProductLabels::diagnose';

    public function __construct(
        Context $context,
        private readonly CampaignForm $form,
        private readonly ReviewContext $reviewContext,
        private readonly Validator $validator,
        private readonly Review $review,
        private readonly ThemeTicket $ticket,
        private readonly FitPlan $fit,
        private readonly StoreManagerInterface $stores,
        private readonly Config $config,
        private readonly JsonFactory $json,
        private readonly LoggerInterface $logger
    ) {
        parent::__construct($context);
    }

    public function execute(): Json
    {
        $response = $this->json->create()->setHeader('Cache-Control', 'private, no-store', true);
        try {
            $form = $this->form->sanitize((array)$this->getRequest()->getParam('campaign', []));
            $draft = $this->validator->normalize($this->form->campaign($form));
            $input = (array)$this->getRequest()->getParam('preview', []);
            $input['surface'] = 'product';
            $input['group'] = 0;
            $ctx = $this->reviewContext->build($input, $draft);
            $sku = is_string($input['skus'] ?? null) ? $this->form->lines($input['skus']) : [];
            $parent = $input['parent'] ?? '';
            if (count($sku) !== 1 || $ctx['selection'] || !is_string($parent) || trim($parent) !== '') {
                throw new LocalizedException(__('Enter one product SKU and clear the variant fields.'));
            }
            $store = $ctx['store'];
            if (!$this->config->enabled($store)) {
                throw new LocalizedException(__('Enable Product Labels in this store view to use its theme.'));
            }
            if ($this->getRequest()->getParam('fit') === '1') {
                return $response->setData(['url' => $this->fit->create(
                    $draft, $this->id(), $ctx, $sku[0], $this->id('category'), $this->id('related')
                )]);
            }
            $row = $this->review->compare($draft, $this->id(), $ctx, $sku, 1)['rows'][0] ?? null;
            if (!$row || $row['status'] !== 'shown') {
                throw new LocalizedException(__('No visible draft on this product page. Check the SKU, targeting and preview time in Review changes.'));
            }
            $id = $row['id'];
            $token = $this->ticket->issue($store, $id, $row['after_labels']);
            $base = $this->stores->getStore($store)->getBaseUrl(UrlInterface::URL_TYPE_LINK);
            $code = $this->stores->getStore($store)->getCode();
            return $response->setData(['url' => $base . 'catalog/product/view/id/' . $id
                . '/?___store=' . rawurlencode($code) . '&kpl_preview=1#kpl-preview=' . $token]);
        } catch (LocalizedException $e) {
            return $response->setHttpResponseCode(422)->setData(['error' => $e->getMessage()]);
        } catch (\Throwable $e) {
            $this->logger->error('Product page preview failed.', ['exception' => $e]);
            return $response->setHttpResponseCode(500)->setData(['error' => __('The preview could not be prepared.')]);
        }
    }
}
