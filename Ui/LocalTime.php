<?php
declare(strict_types=1);

namespace KramKit\ProductLabels\Ui;

use DateTimeImmutable;
use DateTimeZone;
use Magento\Framework\Exception\LocalizedException;

class LocalTime
{
    public function zone(string $name): DateTimeZone
    {
        if (!in_array($name, DateTimeZone::listIdentifiers(DateTimeZone::ALL_WITH_BC), true)) {
            throw new LocalizedException(__('Choose a valid IANA time zone.'));
        }

        return new DateTimeZone($name);
    }

    public function parse(string $local, DateTimeZone $zone, string $offset, string $field): int
    {
        if ($local === '') {
            return 0;
        }

        $format = strlen($local) === 19 ? 'Y-m-d\TH:i:s' : 'Y-m-d\TH:i';
        $wall = DateTimeImmutable::createFromFormat('!' . $format, $local, new DateTimeZone('UTC'));
        if (!$wall || $wall->format($format) !== $local) {
            throw new LocalizedException(__('%1 must be a valid local date and time.', $field));
        }

        $timestamp = $wall->getTimestamp();
        if ($timestamp <= 0 || (int) $wall->format('Y') > 9999) {
            throw new LocalizedException(__('%1 must be after January 1, 1970.', $field));
        }

        $candidates = [];
        foreach ($zone->getTransitions($timestamp - 172800, $timestamp + 172800) ?: [] as $transition) {
            $instant = $timestamp - (int) $transition['offset'];
            $date = (new DateTimeImmutable('@' . $instant))->setTimezone($zone);
            if ($date->format($format) === $local && $instant > 0) {
                $candidates[$date->format('P')] = $instant;
            }
        }

        if ($candidates === []) {
            throw new LocalizedException(__('%1 does not exist in %2 due to a clock change.', $field, $zone->getName()));
        }
        if ($offset !== '' && !isset($candidates[$offset])) {
            throw new LocalizedException(
                __('Choose a UTC offset of %1 for %2, or leave it blank when the time is unambiguous.',
                    implode(' / ', array_keys($candidates)), $field)
            );
        }
        if ($offset === '' && count($candidates) > 1) {
            throw new LocalizedException(
                __('%1 occurs twice in %2. Set its UTC offset to %3.',
                    $field, $zone->getName(), implode(' or ', array_keys($candidates)))
            );
        }

        return $offset === '' ? (int) reset($candidates) : $candidates[$offset];
    }

    public function format(int $timestamp, string $zone, string $format): string
    {
        return $timestamp > 0 ? (new DateTimeImmutable('@' . $timestamp))->setTimezone($this->zone($zone))
            ->format($format) : '';
    }
}
