<?php
declare(strict_types=1);

namespace KramKit\ProductLabels\Api;

/** @api */
interface ManagementInterface
{
    /**
     * Return a draft and publication metadata.
     *
     * @param int $id
     * @return \KramKit\ProductLabels\Api\Data\ResultInterface
     */
    public function get(int $id): Data\ResultInterface;

    /**
     * Create a draft with ID and version zero or replace the specified version.
     *
     * @param int $id
     * @param int $version
     * @param string $document
     * @return \KramKit\ProductLabels\Api\Data\ResultInterface
     */
    public function save(int $id, int $version, string $document): Data\ResultInterface;

    /**
     * Evaluate the saved draft in an explicit store and audience.
     *
     * @param int $id
     * @param int $store
     * @param int $group
     * @param string $surface
     * @param int $time
     * @return \KramKit\ProductLabels\Api\Data\ResultInterface
     */
    public function review(int $id, int $store, int $group, string $surface, int $time = 0): Data\ResultInterface;

    /**
     * Queue publication. Poll the receipt in document before treating the revision as published.
     *
     * @param int $id
     * @param int $version
     * @param string $token
     * @return \KramKit\ProductLabels\Api\Data\ResultInterface
     */
    public function publish(int $id, int $version, string $token): Data\ResultInterface;

    /**
     * Read the calling operator's publication receipt.
     *
     * @param int $id
     * @param string $job
     * @return \KramKit\ProductLabels\Api\Data\ResultInterface
     */
    public function finalization(int $id, string $job): Data\ResultInterface;

    /**
     * Cancel the calling operator's pending publication.
     *
     * @param int $id
     * @param string $job
     * @return \KramKit\ProductLabels\Api\Data\ResultInterface
     */
    public function cancelFinalization(int $id, string $job): Data\ResultInterface;

    /**
     * Pause the current publication.
     *
     * @param int $id
     * @param int $version
     * @return \KramKit\ProductLabels\Api\Data\ResultInterface
     */
    public function pause(int $id, int $version): Data\ResultInterface;
}
