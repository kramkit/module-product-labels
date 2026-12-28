<?php
declare(strict_types=1);

namespace KramKit\ProductLabels\Model\Storage;

use Laminas\Http\Client\Adapter\Socket;

/** Observe just the socket calls made by Magento's native Varnish purge. */
class VarnishPurgeSocket extends Socket
{
    private int $attempts = 0;
    private int $confirmed = 0;
    private bool $successfulResponse = false;

    public function __construct(private readonly Socket $adapter)
    {
        parent::__construct();
    }

    public function setOptions($options = [])
    {
        return $this->adapter->setOptions($options);
    }

    public function connect($host, $port = 80, $secure = false)
    {
        ++$this->attempts;
        $this->successfulResponse = false;
        return $this->adapter->connect($host, $port, $secure);
    }

    public function write($method, $uri, $httpVer = '1.1', $headers = [], $body = '')
    {
        return $this->adapter->write($method, $uri, $httpVer, $headers, $body);
    }

    public function read()
    {
        $response = $this->adapter->read();
        $this->successfulResponse = is_string($response)
            && preg_match('~\AHTTP/\d+(?:\.\d+)?[ \t]+2\d{2}(?=[ \t\r\n]|$)~', $response) === 1;
        return $response;
    }

    public function close()
    {
        $result = $this->adapter->close();
        if ($this->successfulResponse) {
            ++$this->confirmed;
            $this->successfulResponse = false;
        }
        return $result;
    }

    public function allHostsConfirmed(): bool
    {
        return $this->attempts > 0 && $this->confirmed === $this->attempts;
    }
}
