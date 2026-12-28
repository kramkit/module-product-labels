<?php
declare(strict_types=1);

namespace KramKit\ProductLabels\Model;

use KramKit\ProductLabels\Api\Data\ResultInterface;

class Result implements ResultInterface
{
    public function __construct(private readonly array $campaign, private readonly ?array $review = null)
    {
    }

    public function getId(): int
    {
        return $this->campaign['id'];
    }

    public function getVersion(): int
    {
        return $this->campaign['version'];
    }

    public function getStatus(): string
    {
        return $this->campaign['status'];
    }

    public function getDocument(): string
    {
        return json_encode($this->review ?? $this->campaign['draft'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
    }
}
