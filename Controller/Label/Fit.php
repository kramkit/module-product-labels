<?php
declare(strict_types=1);

namespace KramKit\ProductLabels\Controller\Label;

use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\Controller\Result\Raw;
use Magento\Framework\Controller\Result\RawFactory;
use Magento\Framework\View\Element\Template;
use Magento\Framework\View\LayoutInterface;

/** Only the static shell is returned here. A single-use fragment authorizes the preview separately. */
class Fit implements HttpGetActionInterface
{
    public function __construct(private readonly RawFactory $result, private readonly LayoutInterface $layout)
    {
    }

    public function execute(): Raw
    {
        $block = $this->layout->createBlock(Template::class)->setTemplate('KramKit_ProductLabels::fit.phtml');
        return $this->result->create()->setHeader('Content-Type', 'text/html; charset=UTF-8', true)
            ->setHeader('Cache-Control', 'private, no-store', true)
            ->setHeader('Referrer-Policy', 'no-referrer', true)
            ->setHeader('X-Robots-Tag', 'noindex, nofollow', true)
            ->setContents($block->toHtml());
    }
}
