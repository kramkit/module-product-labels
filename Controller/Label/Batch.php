<?php

declare(strict_types=1);

namespace KramKit\ProductLabels\Controller\Label;

use InvalidArgumentException;
use JsonException;
use KramKit\ProductLabels\Model\Storefront\Batch as LabelBatch;
use KramKit\ProductLabels\Model\Storefront\QuoteItems;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\App\Request\Http;
use Magento\Framework\Controller\Result\Json;
use Magento\Framework\Controller\Result\JsonFactory;
use Magento\Store\Model\StoreManagerInterface;

class Batch implements HttpPostActionInterface
{
    public function __construct(
        private readonly Http $request,
        private readonly JsonFactory $jsonFactory,
        private readonly LabelBatch $batch,
        private readonly StoreManagerInterface $stores,
        private readonly \KramKit\ProductLabels\Model\Storefront\ThemeTicket $tickets,
        private readonly QuoteItems $quoteItems
    ) {
    }

    public function execute(): Json
    {
        $result = $this->jsonFactory->create();
        $result->setHeader('Cache-Control', 'private, no-store, max-age=0', true);
        $result->setHeader('Pragma', 'no-cache', true);
        $result->setHeader('X-Content-Type-Options', 'nosniff', true);

        $type = explode(';', (string) $this->request->getHeader('Content-Type'), 2)[0];
        if (strtolower(trim($type)) !== 'application/json') {
            return $result->setHttpResponseCode(415)->setData(['message' => __('Expected a JSON request.')]);
        }

        $content = $this->request->getContent();
        if (!is_string($content) || strlen($content) > 16384) {
            return $result->setHttpResponseCode(413)->setData(['message' => __('The request is too large.')]);
        }

        try {
            $payload = json_decode($content, true, 8, JSON_THROW_ON_ERROR);
            if (is_array($payload) && isset($payload['preview'], $payload['product'])
                && is_string($payload['preview']) && is_int($payload['product'])
            ) {
                $preview = $this->tickets->consume(
                    $payload['preview'], (int)$this->stores->getStore()->getId(), $payload['product'],
                    is_string($payload['surface'] ?? null) ? $payload['surface'] : 'product'
                );
                return $preview ? $result->setData($preview) : $result->setHttpResponseCode(410)->setData([]);
            }
            if (!is_array($payload) || array_keys($payload) !== ['requests'] || !is_array($payload['requests'])) {
                throw new InvalidArgumentException();
            }
            if (!array_is_list($payload['requests']) || count($payload['requests']) > LabelBatch::LIMIT) {
                throw new InvalidArgumentException();
            }
            $store = $this->stores->getStore();
            $quoteItems = null;
            foreach ($payload['requests'] as $request) {
                if (is_array($request) && in_array($request['surface'] ?? null, LabelBatch::QUOTE_SURFACES, true)) {
                    $quoteItems = $this->quoteItems->forStore((int) $store->getId());
                    break;
                }
            }
            $evaluatedAt = microtime(true);
            $response = $this->batch->resolve($payload['requests'], [
                'store' => (int) $store->getId(),
                'currency' => $store->getCurrentCurrencyCode(),
                'time' => (int) $evaluatedAt,
            ], true, $quoteItems);
            $response['evaluatedAt'] = $evaluatedAt;
            return $result->setData($response);
        } catch (InvalidArgumentException | JsonException) {
            return $result->setHttpResponseCode(400)->setData(['message' => __('Invalid product label request.')]);
        }
    }
}
