<?php

declare(strict_types=1);

namespace KramKit\ProductLabels\Model;

use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Store\Model\ScopeInterface;

class Config
{
    private const BASE = 'kramkit_productlabels/general/';

    public function __construct(private readonly ScopeConfigInterface $config)
    {
    }

    public function enabled(int $store): bool
    {
        return $this->config->isSetFlag(self::BASE . 'enabled', ScopeInterface::SCOPE_STORE, $store);
    }

    public function approval(): bool
    {
        return $this->config->isSetFlag(self::BASE . 'approval');
    }

    public function restrictions(): string
    {
        return trim((string)$this->config->getValue(self::BASE . 'roles'));
    }
}
