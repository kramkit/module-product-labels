<?php
declare(strict_types=1);

namespace KramKit\ProductLabels\Model\Storage;

use Laminas\Http\Client\Adapter\Socket;

/** Capture failures that Magento's Varnish observer does not return to the event dispatcher. */
class VarnishPurgeStatus
{
    private array $pending = [];
    private ?array $activePurge = null;

    public function track(array $tags, callable $dispatch): bool
    {
        $index = count($this->pending);
        $this->pending[] = [
            'patterns' => array_map(static fn (string $tag): string => '((^|,)' . $tag . '(,|$))', $tags),
            'success' => true,
        ];
        try {
            $dispatch();
            return $this->pending[$index]['success'];
        } finally {
            array_pop($this->pending);
        }
    }

    public function aroundSendPurgeRequest(object $subject, callable $proceed, array|string $tags): bool
    {
        $index = array_key_last($this->pending);
        $matches = $index !== null && array_intersect($this->pending[$index]['patterns'], (array)$tags);
        $previous = $this->activePurge;
        $this->activePurge = $matches ? ['socket' => null] : null;
        try {
            $result = $proceed($tags);
            $socket = $this->activePurge['socket'] ?? null;
            if ($matches && (!$result || ($socket !== null && !$socket->allHostsConfirmed()))) {
                $this->pending[$index]['success'] = false;
            }
            return $result;
        } finally {
            $this->activePurge = $previous;
        }
    }

    public function afterCreate(object $subject, Socket $adapter): Socket
    {
        if ($this->activePurge === null) {
            return $adapter;
        }
        $socket = new VarnishPurgeSocket($adapter);
        $this->activePurge['socket'] = $socket;
        return $socket;
    }
}
