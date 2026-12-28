<?php
declare(strict_types=1);

namespace KramKit\ProductLabels\Api\Data;

/** @api */
interface ResultInterface
{
    /** @return int */
    public function getId(): int;
    /** @return int */
    public function getVersion(): int;
    /** @return string */
    public function getStatus(): string;
    /** @return string */
    public function getDocument(): string;
}
