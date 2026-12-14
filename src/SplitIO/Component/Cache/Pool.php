<?php
namespace SplitIO\Component\Cache;

use SplitIO\Component\Cache\Storage\Adapter\CacheStorageAdapterInterface;
use SplitIO\Component\Cache\Storage\Adapter\PhpRedis as PhpRedisAdapter;
use SplitIO\Component\Cache\Storage\Adapter\PRedis as PRedisAdapter;
use SplitIO\Component\Cache\Storage\Adapter\SafeRedisWrapper;
use SplitIO\Component\Cache\Storage\Exception\AdapterException;
use SplitIO\Component\Common\Di;

class Pool extends CacheKeyTrait
{
    /** @var null|\SplitIO\Component\Cache\Storage\Adapter\CacheStorageAdapterInterface */
    private $adapter = null;

    /**
     * @param array $options
     * @throws AdapterException
     */
    public function __construct(array $options = array())
    {
        if (isset($options['adapter']) && $options['adapter'] instanceof CacheStorageAdapterInterface) {
            $adapter = $options['adapter'];
        } else {
            $adapterName = (isset($options['adapter']['name']) && is_string($options['adapter']['name']))
                ? $options['adapter']['name']
                : 'predis';
            $adapterOptions = (isset($options['adapter']['options'])
                && is_array($options['adapter']['options'])) ? $options['adapter']['options'] : array();

            $adapter = $this->createAdapter($adapterName, $adapterOptions);
        }

        $this->adapter = new SafeRedisWrapper($adapter);
    }

    /**
     * @param string $adapterName
     * @param array $adapterOptions
     * @return CacheStorageAdapterInterface
     * @throws AdapterException
     */
    private function createAdapter($adapterName, array $adapterOptions)
    {
        switch ($adapterName) {
            case 'predis':
                return new PRedisAdapter($adapterOptions);
            case 'phpredis':
                return new PhpRedisAdapter($adapterOptions);
            default:
                throw new AdapterException("Unsupported cache adapter: " . $adapterName);
        }
    }

    /**
     * Returns a Cache Item representing the specified key.
     *
     * This method must always return a CacheItemInterface object, even in case of
     * a cache miss. It MUST NOT return null.
     *
     * @param string $key
     *   The key for which to return the corresponding Cache Item.
     *
     * @throws \InvalidArgumentException
     *   If the $key string is not a legal value a \Psr\Cache\InvalidArgumentException
     *   MUST be thrown.
     *
     * @return string
     */
    public function get($key)
    {
        $this->assertValidKey($key);
        Di::getLogger()->debug("Fetching item ** $key ** from cache");
        return $this->adapter->get($key);
    }

    /**
     * Returns a traversable set of cache items.
     *
     * @param array $keys
     * An indexed array of keys of items to retrieve.
     *
     * @throws \InvalidArgumentException
     *   If any of the keys in $keys are not a legal value a \Psr\Cache\InvalidArgumentException
     *   MUST be thrown.
     *
     * @return array|\Traversable
     *   A traversable collection of Cache Items keyed by the cache keys of
     *   each item. A Cache item will be returned for each key, even if that
     *   key is not found. However, if no keys are specified then an empty
     *   traversable MUST be returned instead.
     */
    public function fetchMany(array $keys = array())
    {
        return $this->adapter->fetchMany($keys);
    }

    public function isItemOnList($key, $value)
    {
        return $this->adapter->isOnList($key, $value);
    }

    public function getKeys($pattern = '*')
    {
        return $this->adapter->getKeys($pattern);
    }

    public function rightPushInList($queue, $item)
    {
        return $this->adapter->rightPushQueue($queue, $item);
    }

    public function expireKey($key, $ttl)
    {
        return $this->adapter->expireKey($key, $ttl);
    }

    public function sMembers($key)
    {
        return $this->adapter->sMembers($key);
    }
}
