<?php
declare(strict_types=1);

namespace KramKit\ProductLabels\Model;

use KramKit\ProductLabels\Api\Data\ResultInterface;
use KramKit\ProductLabels\Api\ManagementInterface;
use Magento\Authorization\Model\UserContextInterface;
use Magento\Framework\Exception\LocalizedException;

class Management implements ManagementInterface
{
    public function __construct(
        private readonly Campaigns $campaigns,
        private readonly Review $reviewer,
        private readonly Finalizations $actions,
        private readonly UserContextInterface $user
    ) {
    }

    public function get(int $id): ResultInterface
    {
        return new Result($this->campaigns->get($id));
    }

    public function save(int $id, int $version, string $document): ResultInterface
    {
        $data = strlen($document) <= 2097152 ? json_decode($document, true, 64) : null;
        if (!is_array($data)) {
            throw new LocalizedException(__('Supply a JSON campaign up to 2 MB.'));
        }
        return new Result($this->campaigns->save($data, $id, $version, $this->actor()));
    }

    public function review(int $id, int $store, int $group, string $surface, int $time = 0): ResultInterface
    {
        $row = $this->campaigns->get($id);
        return new Result($row, $this->reviewer->compare($row['draft'], $id, [
            'store' => $store, 'group' => $group, 'surface' => $surface, 'time' => $time ?: time()
        ]));
    }

    public function publish(int $id, int $version, string $token): ResultInterface
    {
        $receipt = $this->actions->start($this->actor(), $id, $version, 'publish', $token);
        return new Result($this->campaigns->get($id), $receipt);
    }

    public function finalization(int $id, string $job): ResultInterface
    {
        $receipt = $this->actions->status($this->actor(), $id, $job);
        return new Result($this->campaigns->get($id), $receipt);
    }

    public function cancelFinalization(int $id, string $job): ResultInterface
    {
        $receipt = $this->actions->cancel($this->actor(), $id, $job);
        return new Result($this->campaigns->get($id), $receipt);
    }

    public function pause(int $id, int $version): ResultInterface
    {
        return new Result($this->campaigns->action($id, $version, 'pause', $this->actor()));
    }

    private function actor(): string
    {
        $type = (int)$this->user->getUserType();
        $prefix = match ($type) {
            UserContextInterface::USER_TYPE_ADMIN => 'admin-',
            UserContextInterface::USER_TYPE_INTEGRATION => 'integration-',
            default => throw new LocalizedException(__('A campaign operator is required.')),
        };
        return $prefix . (int)$this->user->getUserId();
    }
}
