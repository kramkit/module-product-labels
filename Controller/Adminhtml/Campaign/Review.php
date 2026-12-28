<?php
declare(strict_types=1);

namespace KramKit\ProductLabels\Controller\Adminhtml\Campaign;

use KramKit\ProductLabels\Controller\Adminhtml\CampaignAction;
use KramKit\ProductLabels\Model\Review as CampaignReview;
use KramKit\ProductLabels\Model\ReviewJobs;
use KramKit\ProductLabels\Model\Storage\Records;
use KramKit\ProductLabels\Model\Validator;
use KramKit\ProductLabels\Ui\CampaignForm;
use KramKit\ProductLabels\Ui\ReviewContext;
use Magento\Backend\App\Action\Context;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\Controller\Result\Json;
use Magento\Framework\Controller\Result\JsonFactory;
use Magento\Framework\Exception\LocalizedException;
use Psr\Log\LoggerInterface;

class Review extends CampaignAction implements HttpPostActionInterface
{
    public const ADMIN_RESOURCE = 'KramKit_ProductLabels::diagnose';

    public function __construct(
        Context $context,
        private readonly CampaignForm $form,
        private readonly ReviewContext $reviewContext,
        private readonly Validator $validator,
        private readonly CampaignReview $reviewer,
        private readonly ReviewJobs $jobs,
        private readonly Records $records,
        private readonly JsonFactory $json,
        private readonly LoggerInterface $logger
    ) {
        parent::__construct($context);
    }

    public function execute(): Json
    {
        $result = $this->json->create()->setHeader('Cache-Control', 'no-store', true);
        try {
            $id = $this->id();
            $offset = $this->id('offset');
            $focus = CampaignReview::focus((array) $this->getRequest()->getParam('focus', []));
            $jobId = $this->getRequest()->getParam('review_job');
            if ($jobId !== null) {
                if (!is_string($jobId)) {
                    throw new LocalizedException(__('Choose an available background review.'));
                }
                return $result->setData($this->links(match ($this->getRequest()->getParam('review_operation', 'status')) {
                    'status' => $this->jobs->status($this->actor(), $id, $jobId, $offset, $focus),
                    'cancel' => $this->jobs->cancel($this->actor(), $id, $jobId),
                    default => throw new LocalizedException(__('Choose a valid background review action.'))
                }));
            }
            $form = $this->form->sanitize((array) $this->getRequest()->getParam('campaign', []));
            $data = $this->validator->normalize($this->form->campaign($form));
            $input = (array) $this->getRequest()->getParam('preview', []);
            $context = $this->reviewContext->build($input, $data);
            $skus = isset($input['skus']) && is_string($input['skus']) ? $this->form->lines($input['skus']) : [];
            if (isset($input['parent']) && is_string($input['parent']) && trim($input['parent']) !== '') {
                $skus[] = trim($input['parent']);
            }
            if (count($skus) > 50) {
                throw new LocalizedException(__('Review up to 50 individual SKUs at a time.'));
            }
            $skus = array_values(array_unique($skus));
            if (!$skus && !$context['selection']) {
                $workload = $this->jobs->workload($context['store']);
                if ($this->jobs->isBackground($workload)) {
                    return $result->setData($this->jobs->start($this->actor(), $id, $data, $context, $workload));
                }
            }
            $report = $this->reviewer->compare($data, $id, $context, $skus, ReviewJobs::PAGE_SIZE, $offset, $focus);
            $report['context'] = array_intersect_key($context, array_flip(['store', 'group', 'time', 'surface', 'currency']));
            $report['checked_at'] = gmdate(DATE_ATOM);
            $report['offset'] = $offset;
            return $result->setData($this->links($report));
        } catch (LocalizedException $error) {
            return $result->setHttpResponseCode(422)->setData(['error' => $error->getMessage()]);
        } catch (\Throwable $error) {
            $this->logger->error('Product label campaign review failed', ['exception' => $error]);
            return $result->setHttpResponseCode(500)->setData(['error' => (string) __('The preview could not be generated.')]);
        }
    }

    private function links(array $report): array
    {
        if (empty($report['rows'])) {
            return $report;
        }
        $winners = [];
        foreach ($report['rows'] as &$row) {
            $id = (int) ($row['winner'] ?? 0);
            if (!$id) {
                continue;
            }
            if (!array_key_exists($id, $winners)) {
                $winners[$id] = '';
                if ($this->_authorization->isAllowed('KramKit_ProductLabels::view')) {
                    try {
                        $this->records->get($id);
                        $winners[$id] = $this->_backendUrl->getUrl('productlabels/campaign/edit', ['id' => $id]);
                    } catch (LocalizedException) {
                        // The evaluated placement can be affected by a campaign with a wider store scope.
                    }
                }
            }
            if ($winners[$id] === '') {
                $row['winner'] = $row['winner_priority'] = null;
                $row['winner_name'] = '';
            } else {
                $row['winner_url'] = $winners[$id];
            }
        }
        return $report;
    }
}
