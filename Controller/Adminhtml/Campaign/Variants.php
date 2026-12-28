<?php
declare(strict_types=1);

namespace KramKit\ProductLabels\Controller\Adminhtml\Campaign;

use KramKit\ProductLabels\Controller\Adminhtml\CampaignAction;
use KramKit\ProductLabels\Model\Storage\Records;
use KramKit\ProductLabels\Model\Validator;
use KramKit\ProductLabels\Model\VariantReview;
use KramKit\ProductLabels\Ui\CampaignForm;
use KramKit\ProductLabels\Ui\ReviewContext;
use Magento\Backend\App\Action\Context;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\Controller\Result\Json;
use Magento\Framework\Controller\Result\JsonFactory;
use Magento\Framework\Exception\LocalizedException;
use Psr\Log\LoggerInterface;

class Variants extends CampaignAction implements HttpPostActionInterface
{
    public const ADMIN_RESOURCE = 'KramKit_ProductLabels::diagnose';

    public function __construct(Context $context, private readonly CampaignForm $form,
        private readonly ReviewContext $reviewContext, private readonly Validator $validator,
        private readonly VariantReview $review, private readonly Records $records,
        private readonly JsonFactory $json, private readonly LoggerInterface $logger)
    {
        parent::__construct($context);
    }

    public function execute(): Json
    {
        $result = $this->json->create()->setHeader('Cache-Control', 'no-store', true);
        try {
            $data = $this->validator->normalize($this->form->campaign(
                $this->form->sanitize((array)$this->getRequest()->getParam('campaign', []))));
            $input = (array)$this->getRequest()->getParam('preview', []);
            // The family table deliberately ignores the single-child selection.
            $input['child'] = '';
            $context = $this->reviewContext->build($input, $data);
            $parent = is_string($input['parent'] ?? null) ? $input['parent'] : '';
            $query = $this->getRequest()->getParam('variant_query', '');
            $filter = $this->getRequest()->getParam('variant_filter', 'all');
            if (!is_string($query) || !is_string($filter) || !in_array($filter, ['all', 'misses'], true)) {
                throw new LocalizedException(__('Choose a valid variant filter.'));
            }
            $report = $this->review->inspect($data, $this->id(), $context, $parent, trim($query), $filter, $this->id('offset'));
            $campaigns = [];
            foreach ($report['rows'] as &$row) {
                $ids = array_unique(array_filter([...$row['winners'], $row['winner']]));
                $row['campaigns'] = [];
                foreach ($ids as $id) {
                    if (!array_key_exists($id, $campaigns)) {
                        $campaigns[$id] = null;
                        if ($this->_authorization->isAllowed('KramKit_ProductLabels::view')) {
                            try {
                                $record = $this->records->get((int)$id);
                                $campaigns[$id] = ['name' => $record['draft']['name'],
                                    'url' => $this->_backendUrl->getUrl('productlabels/campaign/edit', ['id' => $id])];
                            } catch (LocalizedException) {
                                // An inaccessible campaign can still affect the storefront decision.
                            }
                        }
                    }
                    if ($campaigns[$id]) {
                        $row['campaigns'][] = $campaigns[$id];
                    }
                }
                unset($row['winner'], $row['winners']);
            }
            return $result->setData($report);
        } catch (LocalizedException $error) {
            return $result->setHttpResponseCode(422)->setData(['error' => $error->getMessage()]);
        } catch (\Throwable $error) {
            $this->logger->error('Product label variant review failed', ['exception' => $error]);
            return $result->setHttpResponseCode(500)->setData(['error' => (string)__('The variant review could not be generated.')]);
        }
    }
}
