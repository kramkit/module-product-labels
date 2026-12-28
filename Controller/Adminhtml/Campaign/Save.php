<?php
declare(strict_types=1);

namespace KramKit\ProductLabels\Controller\Adminhtml\Campaign;

use KramKit\ProductLabels\Controller\Adminhtml\CampaignAction;
use KramKit\ProductLabels\Model\Campaigns;
use KramKit\ProductLabels\Ui\CampaignForm;
use Magento\Backend\App\Action\Context;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\App\Request\DataPersistorInterface;
use Magento\Framework\Exception\LocalizedException;

class Save extends CampaignAction implements HttpPostActionInterface
{
    public const ADMIN_RESOURCE = 'KramKit_ProductLabels::edit';

    public function __construct(
        Context $context,
        private readonly Campaigns $campaigns,
        private readonly CampaignForm $form,
        private readonly DataPersistorInterface $persistor
    ) {
        parent::__construct($context);
    }

    public function execute()
    {
        $id = $this->id();
        $version = $this->id('version');
        $fields = $this->form->sanitize((array) $this->getRequest()->getParam('campaign', []));
        try {
            if ($fields['all_products'] && $this->getRequest()->getParam('confirm_scope') !== '1') {
                throw new LocalizedException(__('Confirm the all-products scope before saving.'));
            }
            $record = $this->campaigns->save($this->form->campaign($fields), $id, $version, $this->actor());
            $this->persistor->clear(CampaignForm::PERSIST_KEY . '_' . $id);
            $this->messageManager->addSuccessMessage(__('The draft has been saved.'));
            return $this->edit((int) $record['id'], $this->form);
        } catch (LocalizedException $error) {
            $this->persistor->set(CampaignForm::PERSIST_KEY . '_' . $id, [
                'fields' => $fields, 'version' => $version, 'message' => $error->getMessage(),
            ]);
        }

        return $this->edit($id, $this->form);
    }
}
