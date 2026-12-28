<?php
declare(strict_types=1);

namespace KramKit\ProductLabels\Controller\Adminhtml\Campaign;

use KramKit\ProductLabels\Controller\Adminhtml\CampaignAction;
use KramKit\ProductLabels\Model\Campaigns;
use KramKit\ProductLabels\Model\Finalizations;
use KramKit\ProductLabels\Ui\CampaignForm;
use Magento\Backend\App\Action\Context;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\Controller\Result\JsonFactory;
use Magento\Framework\Data\Form\FormKey\Validator as FormKeyValidator;
use Magento\Framework\Exception\LocalizedException;
use Psr\Log\LoggerInterface;

class Transition extends CampaignAction implements HttpPostActionInterface
{
    private const PERMISSIONS = ['publish' => 'publish', 'pause' => 'publish', 'pause_many' => 'publish', 'approve' => 'approve', 'restore' => 'restore'];

    public function __construct(
        Context $context,
        private readonly Campaigns $campaigns,
        private readonly CampaignForm $form,
        private readonly Finalizations $finalizations,
        private readonly FormKeyValidator $formKey,
        private readonly JsonFactory $json,
        private readonly LoggerInterface $logger
    ) {
        parent::__construct($context);
    }

    protected function _isAllowed(): bool
    {
        $action = $this->getRequest()->getParam('operation');
        return is_string($action) && isset(self::PERMISSIONS[$action])
            && parent::_isAllowed()
            && $this->_authorization->isAllowed('KramKit_ProductLabels::' . self::PERMISSIONS[$action]);
    }

    public function execute()
    {
        $id = $this->id();
        $operation = (string) $this->getRequest()->getParam('operation');
        if ($operation === 'publish' || $operation === 'approve') {
            return $this->queue($id, $operation);
        }
        if ($operation === 'pause_many') {
            try {
                $count = $this->campaigns->pauseMany((array)$this->getRequest()->getParam('versions', []), $this->actor());
                $this->messageManager->addSuccessMessage(__('Paused %1 campaigns. Drafts are unchanged.', $count));
            } catch (LocalizedException $error) {
                $this->messageManager->addErrorMessage($error->getMessage());
            }
            return $this->resultRedirectFactory->create()->setPath('productlabels/campaign/index', [
                '_query' => $this->form->filters((array)$this->getRequest()->getParam('back', [])),
            ]);
        }
        try {
            $this->campaigns->action(
                $id,
                $this->id('version'),
                $operation,
                $this->actor(),
                $this->id('revision')
            );
            $this->messageManager->addSuccessMessage(match ($operation) {
                'pause' => __('The campaign has been paused.'),
                'restore' => __('The selected revision has been copied to the draft for review.'),
            });
        } catch (LocalizedException $error) {
            $this->messageManager->addErrorMessage($error->getMessage());
        }

        return $this->edit($id, $this->form);
    }

    private function queue(int $id, string $operation)
    {
        $request = $this->getRequest();
        $result = $request->getParam('finalization_response') === 'json'
            ? $this->json->create()->setHeader('Cache-Control', 'no-store', true)
            : null;
        $token = $request->getParam('review_token');
        try {
            if (!is_string($request->getParam('form_key')) || !$this->formKey->validate($request)) {
                throw new LocalizedException(__('Your form session expired. Refresh the campaign and review it again.'));
            }
            $job = $this->finalizations->start(
                $this->actor(),
                $id,
                $this->id('version'),
                $operation,
                is_string($token) ? $token : ''
            );
            if ($result !== null) {
                return $result->setHttpResponseCode(in_array($job['status'], ['queued', 'running'], true) ? 202 : 200)
                    ->setData($job);
            }
            $this->messageManager->addNoticeMessage(__('See the final check status in the Publication section.'));
        } catch (LocalizedException $error) {
            if ($result !== null) {
                return $result->setHttpResponseCode(422)->setData(['error' => $error->getMessage()]);
            }
            $this->messageManager->addErrorMessage($error->getMessage());
        } catch (\Throwable $error) {
            $this->logger->error('Product label final check request failed', ['campaign' => $id, 'operation' => $operation]);
            $message = __('The final check could not be confirmed. Check its status before trying again.');
            if ($result !== null) {
                return $result->setHttpResponseCode(500)->setData(['error' => (string) $message]);
            }
            $this->messageManager->addErrorMessage($message);
        }

        return $this->edit($id, $this->form);
    }
}
