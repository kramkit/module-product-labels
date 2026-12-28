<?php

declare(strict_types=1);

namespace KramKit\ProductLabels\Model\Resolver;

use InvalidArgumentException;
use KramKit\ProductLabels\Model\Storefront\Batch;
use Magento\Authorization\Model\UserContextInterface;
use Magento\Framework\GraphQl\Config\Element\Field;
use Magento\Framework\GraphQl\Exception\GraphQlInputException;
use Magento\Framework\GraphQl\Query\ResolverInterface;
use Magento\Framework\GraphQl\Schema\Type\ResolveInfo;
use Magento\GraphQl\Model\Query\ContextInterface;
use Magento\Store\Model\StoreManagerInterface;

class ProductLabels implements ResolverInterface
{
    public function __construct(private readonly Batch $batch, private readonly StoreManagerInterface $stores)
    {
    }

    public function resolve(Field $field, $context, ResolveInfo $info, ?array $value = null, ?array $args = null): array
    {
        if (!$context instanceof ContextInterface
            || !in_array($context->getUserType(), [UserContextInterface::USER_TYPE_CUSTOMER, UserContextInterface::USER_TYPE_GUEST], true)
        ) {
            return [];
        }

        $store = $context->getExtensionAttributes()->getStore() ?? $this->stores->getStore();
        try {
            $response = $this->batch->resolve($args['requests'] ?? [], [
                'store' => (int) $store->getId(),
                'currency' => $store->getCurrentCurrencyCode(),
                'time' => time(),
            ], false);
        } catch (InvalidArgumentException $exception) {
            throw new GraphQlInputException(__($exception->getMessage()));
        }
        return $response['rows'];
    }
}
