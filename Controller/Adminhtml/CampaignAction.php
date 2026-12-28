<?php
declare(strict_types=1);

namespace KramKit\ProductLabels\Controller\Adminhtml;

use KramKit\ProductLabels\Ui\CampaignForm;
use Magento\Backend\App\Action;
use Magento\Framework\View\Result\Page;

abstract class CampaignAction extends Action
{
    public const ADMIN_RESOURCE = 'KramKit_ProductLabels::view';

    protected function actor(): string
    {
        return 'admin-' . (int) $this->_auth->getUser()->getId();
    }

    protected function id(string $parameter = 'id'): int
    {
        $value = $this->getRequest()->getParam($parameter);
        return is_scalar($value) ? max(0, (int) $value) : 0;
    }

    protected function page(Page $page, string $title): Page
    {
        $page->setActiveMenu('KramKit_ProductLabels::campaigns');
        $page->getConfig()->getTitle()->prepend(__($title));
        return $page;
    }

    protected function edit(int $id, CampaignForm $form)
    {
        return $this->resultRedirectFactory->create()->setPath(
            'productlabels/campaign/edit',
            ['id' => $id] + $form->filters((array) $this->getRequest()->getParam('back', []))
        );
    }
}
