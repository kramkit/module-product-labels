<?php
declare(strict_types=1);

namespace KramKit\ProductLabels\Controller\Adminhtml\Campaign;

use KramKit\ProductLabels\Controller\Adminhtml\CampaignAction;
use KramKit\ProductLabels\Model\Finalizations;
use Magento\Backend\App\Action\Context;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\Controller\Result\Json;
use Magento\Framework\Controller\Result\JsonFactory;
use Magento\Framework\Data\Form\FormKey\Validator as FormKeyValidator;
use Magento\Framework\Exception\LocalizedException;
use Psr\Log\LoggerInterface;

class Finalization extends CampaignAction implements HttpPostActionInterface
{
    public function __construct(
        Context $context,
        private readonly Finalizations $finalizations,
        private readonly FormKeyValidator $formKey,
        private readonly JsonFactory $json,
        private readonly LoggerInterface $logger
    ) {
        parent::__construct($context);
    }

    protected function _isAllowed(): bool
    {
        return parent::_isAllowed() && ($this->_authorization->isAllowed('KramKit_ProductLabels::publish')
            || $this->_authorization->isAllowed('KramKit_ProductLabels::approve'));
    }

    public function execute(): Json
    {
        $request = $this->getRequest();
        $result = $this->json->create()->setHeader('Cache-Control', 'no-store', true);
        $id = $this->id();
        try {
            if (!is_string($request->getParam('form_key')) || !$this->formKey->validate($request)) {
                return $result->setHttpResponseCode(403)->setData([
                    'error' => (string) __('Your form session expired. Refresh the campaign to continue.'),
                ]);
            }
            $action = $request->getParam('finalization_action');
            if ($action === 'latest') {
                return $result->setData($this->finalizations->latest($this->actor(), $id));
            }
            $job = $request->getParam('job');
            if (!is_string($job) || !preg_match('/\A[0-9a-f]{32}\z/', $job)) {
                throw new LocalizedException(__('Choose an available final check.'));
            }
            return $result->setData(match ($action) {
                'status' => $this->finalizations->status($this->actor(), $id, $job),
                'cancel' => $this->finalizations->cancel($this->actor(), $id, $job),
                default => throw new LocalizedException(__('Choose a valid final check action.')),
            });
        } catch (LocalizedException $error) {
            return $result->setHttpResponseCode(422)->setData(['error' => $error->getMessage()]);
        } catch (\Throwable $error) {
            $this->logger->error('Product label final check status request failed', ['campaign' => $id]);
            return $result->setHttpResponseCode(500)->setData([
                'error' => (string) __('The final check status could not be retrieved. Check again in a moment.'),
            ]);
        }
    }
}
