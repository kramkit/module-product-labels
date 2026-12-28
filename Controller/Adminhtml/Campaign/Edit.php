<?php
declare(strict_types=1);

namespace KramKit\ProductLabels\Controller\Adminhtml\Campaign;

use KramKit\ProductLabels\Controller\Adminhtml\CampaignAction;
use Magento\Backend\App\Action\Context;
use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\View\Result\PageFactory;

class Edit extends CampaignAction implements HttpGetActionInterface
{
    public function __construct(Context $context, private readonly PageFactory $pages)
    {
        parent::__construct($context);
    }

    public function execute()
    {
        if (!$this->id() && !$this->_authorization->isAllowed('KramKit_ProductLabels::edit')) {
            return $this->_redirect('productlabels/campaign/index');
        }

        return $this->page($this->pages->create(), $this->id() ? 'Campaign' : 'New campaign');
    }
}
