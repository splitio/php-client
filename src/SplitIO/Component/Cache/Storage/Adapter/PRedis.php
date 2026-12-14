<?php
namespace SplitIO\Component\Cache\Storage\Adapter;

use SplitIO\Component\Cache\Storage\Exception\AdapterException;

/**
 * Class PRedis
 *
 * @package SplitIO\Component\Cache\Storage\Adapter
 */
class PRedis extends AbstractRedisAdapter
{
    /** @var \Predis\Client|null  */
    private $client = null;

    /**
     * @param array $options
     * @throws AdapterException
     */
    public function __construct(array $options)
    {
        if (!class_exists('\Predis\Client')) {
            throw new AdapterException("PRedis class is not loaded");
        }
        $_redisConfig = $this->getRedisConfiguration($options);

        $this->client = new \Predis\Client($_redisConfig['redis'], $_redisConfig['options']);
    }

    /**
     * @param mixed $options
     * @return array
     * @throws AdapterException
     */
    private function getRedisConfiguration($options)
    {
        $redisConfigutation = array(
            'redis' => null,
            'options' => null
        );

        $parameters = (isset($options['parameters'])) ? $options['parameters'] : null;
        $sentinels = (isset($options['sentinels'])) ? $options['sentinels'] : null;
        $clusters = (isset($options['clusterNodes'])) ? $options['clusterNodes'] : null;
        $_options = (isset($options['options'])) ? $options['options'] : null;

        $this->assertNoTlsWithDistributedStrategy($parameters, $_options);

        if ($_options && isset($_options['prefix'])) {
            $_options['prefix'] = self::normalizePrefix($_options['prefix']);
        }

        if (isset($parameters)) {
            $redisConfigutation['redis'] = $parameters;
        } else {
            $_options = $this->resolveDistributedStrategy($_options);
            if (isset($_options['distributedStrategy'])) {
                switch ($_options['distributedStrategy']) {
                    case 'cluster':
                        if ($this->isValidClusterConfig($clusters)) {
                            $keyHashTag = $this->selectKeyHashTag($_options);
                            $_options['cluster'] = 'redis';
                            $redisConfigutation['redis'] = $clusters;
                            $prefix = isset($_options['prefix']) ? $_options['prefix'] : '';
                            $_options['prefix'] = $keyHashTag . $prefix;
                        }
                        break;
                    case 'sentinel':
                        if ($this->isValidSentinelConfig($sentinels, $_options)) {
                            $_options['replication'] = 'sentinel';
                            $redisConfigutation['redis'] = $sentinels;
                        }
                        break;
                    default:
                        throw new AdapterException("Wrong configuration of redis 'distributedStrategy'.");
                }
            } else {
                throw new AdapterException("Wrong configuration of redis.");
            }
        }
        $redisConfigutation['options'] = $_options;
        return $redisConfigutation;
    }

    /**
     * @param string $key
     * @return string
     */
    public function get($key)
    {
        return $this->client->get($key);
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
     * @return array
     */
    public function fetchMany(array $keys = array())
    {
        $toReturn = array();
        if (empty($keys)) {
            return $toReturn;
        }
        $values = $this->client->mget($keys);
        foreach ($keys as $index => $key) {
            $toReturn[$key] = $values[$index];
        }
        return $toReturn;
    }

    /**
     * @param $key
     * @param $value
     * @return mixed
     */
    public function isOnList($key, $value)
    {
        return $this->client->sIsMember($key, $value);
    }

    /**
     * @param string $key
     * @return mixed
     */
    public function sMembers($key)
    {
        return $this->client->smembers($key);
    }

    public function getKeys($pattern = '*')
    {
        $prefix = null;
        if ($this->client->getOptions()->__isset("prefix")) {
            $prefix = $this->client->getOptions()->__get("prefix")->getPrefix();
        }

        if ($this->client->getOptions()->__isset("distributedStrategy") &&
            $this->client->getOptions()->__get("distributedStrategy") == "cluster") {
            $keys = array();
            foreach ($this->client as $nodeClient) {
                $nodeClientKeys = $nodeClient->keys($pattern);
                $keys = array_merge($keys, $nodeClientKeys);
            }
        } else {
            $keys = $this->client->keys($pattern);
        }
        if ($prefix) {
            if (is_array($keys)) {
                foreach ($keys as $index => $key) {
                    $keys[$index] = str_replace($prefix, '', $key);
                }
            } else {
                $keys = str_replace($prefix, '', $keys);
            }
        }
        return $keys;
    }

    public function rightPushQueue($queueName, $item)
    {
        if (!is_array($item)) {
            return $this->client->rpush($queueName, array($item));
        } else {
            return $this->client->rpush($queueName, $item);
        }
    }

    public function expireKey($key, $ttl)
    {
        return $this->client->expire($key, $ttl);
    }
}
