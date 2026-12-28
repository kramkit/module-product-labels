<?php
declare(strict_types=1);

namespace KramKit\ProductLabels\Controller\Adminhtml\Campaign;

use KramKit\ProductLabels\Controller\Adminhtml\CampaignAction;
use Magento\Backend\App\Action\Context;
use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\View\Result\Page;
use Magento\Framework\View\Result\PageFactory;

class Index extends CampaignAction implements HttpGetActionInterface
{
    public function __construct(Context $context, private readonly PageFactory $pages)
    {
        parent::__construct($context);
    }

    public function execute(): Page
    {
        return $this->page($this->pages->create(), 'Product Labels');
    }
}
