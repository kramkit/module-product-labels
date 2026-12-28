<?php
declare(strict_types=1);

namespace KramKit\ProductLabels\Block\Adminhtml;

use KramKit\ProductLabels\Controller\Adminhtml\Campaign\Import;
use KramKit\ProductLabels\Model\Campaigns;
use KramKit\ProductLabels\Model\Config;
use KramKit\ProductLabels\Model\Storage\Access;
use KramKit\ProductLabels\Ui\CampaignForm;
use KramKit\ProductLabels\Ui\LocalTime;
use Magento\Backend\Block\Template;
use Magento\Backend\Block\Template\Context;
use Magento\Customer\Api\GroupRepositoryInterface;
use Magento\Framework\Api\SearchCriteriaBuilder;
use Magento\Framework\App\Request\DataPersistorInterface;
use Magento\Store\Model\StoreManagerInterface;

class Campaign extends Template
{
    private ?array $records = null;
    private ?array $storeNames = null;

    public function __construct(
        Context $context,
        private readonly Campaigns $campaigns,
        private readonly Config $config,
        private readonly Access $access,
        private readonly CampaignForm $form,
        private readonly LocalTime $time,
        private readonly StoreManagerInterface $stores,
        private readonly GroupRepositoryInterface $groups,
        private readonly SearchCriteriaBuilder $criteria,
        private readonly DataPersistorInterface $persistor,
        array $data = []
    ) {
        parent::__construct($context, $data);
    }

    public function can(string $permission): bool
    {
        return $this->_authorization->isAllowed('KramKit_ProductLabels::' . $permission);
    }

    public function url(string $action, array $params = []): string
    {
        return $this->getUrl('productlabels/campaign/' . $action, $params);
    }

    public function filters(): array
    {
        return $this->form->filters($this->getRequest()->getParams());
    }

    public function text(mixed $value): string
    {
        return is_scalar($value) ? (string) $value : '';
    }

    public function stores(): array
    {
        if ($this->storeNames === null) {
            $this->storeNames = [];
            foreach ($this->stores->getStores() as $store) {
                if ($this->access->allows([(int) $store->getId()])) {
                    $this->storeNames[(int) $store->getId()] = $store->getWebsite()->getName() . ' / ' . $store->getName();
                }
            }
        }
        return $this->storeNames;
    }

    public function groups(): array
    {
        $groups = [];
        foreach ($this->groups->getList($this->criteria->create())->getItems() as $group) {
            $groups[(int) $group->getId()] = $group->getCode();
        }
        ksort($groups);
        return $groups;
    }

    public function enabled(int $store): bool
    {
        return $this->config->enabled($store);
    }

    public function restrictions(): bool
    {
        return $this->config->restrictions() !== '';
    }

    public function approval(): bool
    {
        return $this->config->approval();
    }

    public function records(): array
    {
        if ($this->records !== null) {
            return $this->records;
        }

        $records = $this->campaigns->list();
        usort($records, static function (array $left, array $right): int {
            $status = (int) ($right['status'] === 'active') <=> (int) ($left['status'] === 'active');
            return $status ?: strcmp($right['updated_at'], $left['updated_at']);
        });
        return $this->records = $records;
    }

    public function filtered(): array
    {
        $filters = $this->filters();
        $query = $filters['q'] ?? '';
        $status = $filters['status'] ?? '';
        $store = (int) ($filters['store'] ?? 0);
        $conflict = ($filters['conflict'] ?? '') === '1';
        return array_values(array_filter($this->records(), function (array $record) use ($query, $status, $store, $conflict): bool {
            if ($status !== '' && $status !== $this->status($record)) {
                return false;
            }

            $target = $record['draft'];
            $live = $record['live'] ?? [];
            if ($store && !in_array($store, $target['stores'], true) && !in_array($store, $live['stores'] ?? [], true)) {
                return false;
            }
            $search = implode("\n", [$target['name'], $live['name'] ?? '', ...$target['skus'], ...$target['exclude'],
                ...($live['skus'] ?? []), ...($live['exclude'] ?? [])]);
            if ($query !== '' && mb_stripos($search, $query) === false) {
                return false;
            }

            return !$conflict || $this->potentialConflict($record);
        }));
    }

    public function positionNames(): array
    {
        return [
            'price' => __('Near the price'), 'name' => __('Near the name'), 'above' => __('Above the image'),
            'below' => __('Below the image'), 'top-start' => __('Top start'), 'top-end' => __('Top end'),
            'bottom-start' => __('Bottom start'), 'bottom-end' => __('Bottom end'),
        ];
    }

    public function surfaceNames(): array
    {
        return [
            'list' => __('Category and search'), 'product' => __('Product page'), 'widget' => __('Product widgets'),
            'related' => __('Related products'), 'upsell' => __('Upsells'), 'crosssell' => __('Cross-sells'),
            'wishlist' => __('Wish list'), 'compare' => __('Product comparison'), 'cart' => __('Cart'),
            'minicart' => __('Mini cart'), 'checkout' => __('Checkout'),
        ];
    }

    public function recipes(): array
    {
        return [
            'sale' => [__('Show actual savings'), __('Verified regular and final prices at quantity one.'), __('{percent}% off'),
                __('{percent}% off'), 'offer', 'price', 20, 5],
            'amount' => [__('Show the amount saved'), __('Verified savings in the store display currency.'), __('Save {amount}'),
                __('Save {amount}'), 'offer', 'price', 0, 5],
            'new' => [__('Highlight new products'), __('Magento product new-from and new-to dates.'), __('New arrival'),
                __('New'), 'discovery', 'name', 0, 5],
            'manual' => [__('Mark selected products'), __('Your explicit SKU or category selection.'), __('Staff pick'),
                __('Pick'), 'discovery', 'name', 0, 5],
            'low_stock' => [__('Show low availability'), __('Fresh, verified salable stock without backorders.'), __('Limited availability'),
                __('Limited'), 'availability', 'name', 0, 5],
            'sold_out' => [__('Mark sold-out products'), __('Verified stock status for the selected website.'), __('Sold out'),
                __('Sold out'), 'availability', 'name', 0, 5],
            'back_in_stock' => [__('Highlight a restock'), __('A recorded transition from unavailable to salable.'), __('Back in stock'),
                __('Restocked'), 'availability', 'name', 0, 7],
            'attribute' => [__('Highlight a product attribute'), __('A typed attribute condition you set in Advanced conditions.'),
                __('Featured'), __('Featured'), 'discovery', 'name', 0, 5],
            'ending' => [__('Show an offer ending soon'), __('A verified offer end within the selected number of hours.'),
                __('Offer ends soon'), __('Ending soon'), 'offer', 'price', 0, 48],
            'collection' => [__('Introduce a new collection'), __('Your selected SKUs or categories.'), __('New collection'),
                __('New'), 'discovery', 'name', 0, 5],
            'spotlight' => [__('Spotlight a category'), __('Products in one of the selected categories.'), __('Collection spotlight'),
                __('Spotlight'), 'discovery', 'name', 0, 5],
            'exclusive' => [__('Feature a store-exclusive selection'), __('Merchant-confirmed exclusivity in one selected store view.'),
                __('Store exclusive'), __('Exclusive'), 'discovery', 'name', 0, 5],
            'bestseller' => [__('Feature a bestseller'), __('Order-based ranking in one explicitly selected category.'),
                __('Bestseller'), __('Bestseller'), 'discovery', 'name', 0, 10],
            'trending' => [__('Highlight a trending product'), __('Recent qualifying order activity in one explicitly selected category.'),
                __('Trending now'), __('Trending'), 'discovery', 'name', 0, 5],
            'top_rated' => [__('Highlight a top-rated product'), __('Approved native reviews for the selected store view.'),
                __('Top rated'), __('Top rated'), 'discovery', 'name', 0, 5],
        ];
    }

    public function record(): array
    {
        $id = $this->text($this->getRequest()->getParam('id'));
        return (int) $id > 0 ? $this->campaigns->get((int) $id) : [];
    }

    public function editState(array $record): array
    {
        $id = (int) ($record['id'] ?? 0);
        $duplicate = (int) $this->text($this->getRequest()->getParam('duplicate'));
        $draft = $record['draft'] ?? [];
        if (!$id && $duplicate > 0 && $this->can('edit')) {
            $draft = $this->campaigns->get($duplicate)['draft'];
            $draft['name'] = mb_substr((string) __('Copy of %1', $draft['name']), 0, 100);
        }

        $fields = $this->form->fields($draft);
        if (!$id && $duplicate === 0) {
            $recipe = $this->text($this->getRequest()->getParam('recipe'));
            $recipe = isset($this->recipes()[$recipe]) ? $recipe : 'sale';
            [, , $main, $short, $family, $position, $minimum, $threshold] = $this->recipes()[$recipe];
            $fields = array_replace($fields, [
                'recipe' => $recipe, 'text' => (string) $main, 'short_text' => (string) $short, 'family' => $family,
                'position' => $position, 'minimum' => $minimum, 'threshold' => $threshold,
            ]);
            $defaultStore = $this->stores->getDefaultStoreView();
            $selectedStore = (int) ($this->filters()['store'] ?? 0);
            if ($selectedStore > 0 && isset($this->stores()[$selectedStore])) {
                $fields['stores'] = [$selectedStore];
            } elseif ($defaultStore && isset($this->stores()[(int) $defaultStore->getId()])) {
                $fields['stores'] = [(int) $defaultStore->getId()];
            } elseif ($this->stores()) {
                $fields['stores'] = [(int) array_key_first($this->stores())];
            }
        }

        $version = (int) ($record['version'] ?? 0);
        $error = '';
        $savedFields = $fields;
        $stored = $this->persistor->get(CampaignForm::PERSIST_KEY . '_' . $id);
        if (is_array($stored) && isset($stored['fields'], $stored['version'], $stored['message'])) {
            $this->persistor->clear(CampaignForm::PERSIST_KEY . '_' . $id);
            $fields = $stored['fields'];
            $version = (int) $stored['version'];
            $error = (string) $stored['message'];
        }

        $pin = $this->text($this->getRequest()->getParam('pin'));
        if ($pin !== '' && mb_strlen($pin) <= 64 && !preg_match('/[<>\x00-\x1f\x7f]/u', $pin)
            && $this->can('edit') && !in_array($pin, $this->form->lines($fields['skus']), true)) {
            $fields['skus'] = trim($fields['skus'] . "\n" . $pin);
        }

        return ['fields' => $fields, 'saved_fields' => $savedFields, 'version' => $version, 'error' => $error];
    }

    public function history(int $id): array
    {
        return $this->campaigns->history($id);
    }

    public function staged(): array
    {
        $stage = $this->persistor->get(Import::STAGING_KEY);
        return is_array($stage) ? array_intersect_key($stage, ['token' => true, 'result' => true]) : [];
    }

    public function appliedImport(): array
    {
        $applied = $this->persistor->get(Import::APPLIED_KEY);
        return is_array($applied) ? array_intersect_key($applied, ['updated' => true, 'created' => true, 'token' => true]) : [];
    }

    public function status(array $record): string
    {
        if ($record['status'] !== 'active') {
            return (string) $record['status'];
        }
        $live = $record['live'] ?? [];
        if (($live['end'] ?? 0) > 0 && $live['end'] <= time()) {
            return 'ended';
        }
        if (($live['start'] ?? 0) > time()) {
            return 'scheduled';
        }
        return 'active';
    }

    public function statusOptions(): array
    {
        return [
            'active' => __('Active'), 'scheduled' => __('Scheduled'), 'paused' => __('Paused'),
            'draft' => __('Draft'), 'ended' => __('Ended'), 'withdrawn' => __('Withdrawn'),
        ];
    }

    public function changed(array $record): bool
    {
        if (!$record['live']) {
            return true;
        }
        $metadata = ['id' => true, 'revision' => true];
        return array_diff_key($record['draft'], $metadata) != array_diff_key($record['live'], $metadata);
    }

    public function potentialConflict(array $record): bool
    {
        $draft = $record['draft'];
        foreach ($this->records() as $other) {
            $live = $other['live'] ?? null;
            if ((int) $other['id'] === (int) $record['id'] || $other['status'] !== 'active' || !$live
                || ($live['end'] && $live['end'] <= time())
                || $draft['family'] !== $live['family'] || !array_intersect($draft['stores'], $live['stores'])
                || !array_intersect($draft['surfaces'], $live['surfaces'])
                || ($draft['groups'] && $live['groups'] && !array_intersect($draft['groups'], $live['groups']))
                || ($draft['end'] && $draft['end'] <= $live['start'])
                || ($live['end'] && $live['end'] <= $draft['start'])) {
                continue;
            }

            return true;
        }
        return false;
    }

    public function date(int $timestamp, string $zone, string $format = 'Y-m-d H:i P'): string
    {
        return $this->time->format($timestamp, $zone, $format);
    }

    public function nextEvent(array $record): array
    {
        if ($this->status($record) === 'scheduled') {
            return [__('Starts'), (int) $record['live']['start']];
        }
        if ($this->status($record) === 'active' && !empty($record['live']['end'])) {
            return [__('Ends'), (int) $record['live']['end']];
        }
        return [];
    }

    public function calendar(array $records, string $month): array
    {
        $base = preg_match('/^\d{4}-(0[1-9]|1[0-2])$/D', $month)
            ? \DateTimeImmutable::createFromFormat('!Y-m', $month, new \DateTimeZone('UTC')) : false;
        $base = $base ?: new \DateTimeImmutable('first day of this month 00:00', new \DateTimeZone('UTC'));
        $dates = [];
        foreach ($records as $record) {
            $live = $record['live'];
            if ($record['status'] !== 'active' || !$live) {
                continue;
            }
            foreach (['start' => __('Starts'), 'end' => __('Ends')] as $field => $label) {
                if ($live[$field] && $this->date((int) $live[$field], $live['timezone'], 'Y-m') === $base->format('Y-m')) {
                    $dates[$this->date((int) $live[$field], $live['timezone'], 'Y-m-d')][] = [
                        'name' => $live['name'], 'id' => $record['id'], 'label' => $label,
                        'time' => $this->date((int) $live[$field], $live['timezone'], 'H:i P'), 'zone' => $live['timezone'],
                    ];
                }
            }
        }
        ksort($dates);
        return ['month' => $base->format('Y-m'), 'previous' => $base->modify('-1 month')->format('Y-m'),
            'next' => $base->modify('+1 month')->format('Y-m'), 'dates' => $dates];
    }
}
