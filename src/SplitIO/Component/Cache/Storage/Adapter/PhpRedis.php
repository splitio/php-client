<?php
namespace SplitIO\Component\Cache\Storage\Adapter;

use SplitIO\Component\Cache\Storage\Exception\AdapterException;

/**
 * Class PhpRedis
 *
 * Cache storage adapter backed by the native ext-redis (phpredis) PHP extension.
 * Supports standalone (\Redis), cluster (\RedisCluster), and sentinel (\RedisSentinel) modes.
 *
 * @package SplitIO\Component\Cache\Storage\Adapter
 */
class PhpRedis extends AbstractRedisAdapter
{
    const MODE_STANDALONE = 'standalone';
    const MODE_CLUSTER = 'cluster';
    const MODE_SENTINEL = 'sentinel';

    /** @var \Redis|\RedisCluster|null */
    private $client = null;

    /** @var string */
    private $mode = self::MODE_STANDALONE;

    /** @var array */
    private $config = array();

    /** @var string|null */
    private $prefix = null;

    /**
     * @param array $options
     * @throws AdapterException
     */
    public function __construct(array $options)
    {
        if (!extension_loaded('redis') || !class_exists('\Redis')) {
            throw new AdapterException("PhpRedis extension is not loaded");
        }

        $resolved = $this->parseConfiguration($options);
        $this->mode = $resolved['mode'];
        $this->config = $resolved['config'];
        $this->prefix = $resolved['prefix'];
    }

    /**
     * @param array $options
     * @return array
     * @throws AdapterException
     */
    private function parseConfiguration(array $options)
    {
        $parameters = isset($options['parameters']) ? $options['parameters'] : null;
        $sentinels = isset($options['sentinels']) ? $options['sentinels'] : null;
        $clusters = isset($options['clusterNodes']) ? $options['clusterNodes'] : null;
        $_options = isset($options['options']) && is_array($options['options']) ? $options['options'] : array();

        $this->assertNoTlsWithDistributedStrategy($parameters, $_options);

        $prefix = isset($_options['prefix']) ? self::normalizePrefix($_options['prefix']) : null;

        if (isset($parameters)) {
            return array(
                'mode' => self::MODE_STANDALONE,
                'prefix' => $prefix,
                'config' => array(
                    'parameters' => $this->normalizeNodeParameters($parameters),
                    'options' => $_options,
                ),
            );
        }

        $_options = $this->resolveDistributedStrategy($_options);

        if (!isset($_options['distributedStrategy'])) {
            throw new AdapterException("Wrong configuration of redis.");
        }

        switch ($_options['distributedStrategy']) {
            case 'cluster':
                $this->isValidClusterConfig($clusters);
                $keyHashTag = $this->selectKeyHashTag($_options);
                $clusterPrefix = $keyHashTag . ($prefix !== null ? $prefix : '');
                return array(
                    'mode' => self::MODE_CLUSTER,
                    'prefix' => $clusterPrefix,
                    'config' => array(
                        'clusterNodes' => $clusters,
                        'options' => $_options,
                    ),
                );

            case 'sentinel':
                $this->isValidSentinelConfig($sentinels, $_options);
                return array(
                    'mode' => self::MODE_SENTINEL,
                    'prefix' => $prefix,
                    'config' => array(
                        'sentinels' => $sentinels,
                        'options' => $_options,
                    ),
                );

            default:
                throw new AdapterException("Wrong configuration of redis 'distributedStrategy'.");
        }
    }

    /**
     * Lazily initializes and returns the underlying phpredis client.
     *
     * @return \Redis|\RedisCluster
     * @throws AdapterException|\RedisException
     */
    protected function getClient()
    {
        if ($this->client !== null) {
            return $this->client;
        }

        switch ($this->mode) {
            case self::MODE_CLUSTER:
                $this->client = $this->connectCluster($this->config['clusterNodes'], $this->config['options']);
                break;

            case self::MODE_SENTINEL:
                $this->client = $this->connectSentinel($this->config['sentinels'], $this->config['options']);
                break;

            default:
                $this->client = $this->connectStandalone($this->config['parameters']);
                break;
        }

        if ($this->prefix !== null && $this->prefix !== '') {
            $this->client->setOption(\Redis::OPT_PREFIX, $this->prefix);
        }

        return $this->client;
    }

    /**
     * @param array $params
     * @return \Redis
     * @throws AdapterException|\RedisException
     */
    private function connectStandalone(array $params)
    {
        $client = $this->createRedisClient();

        $scheme = isset($params['scheme']) ? strtolower((string) $params['scheme']) : 'tcp';
        $timeout = isset($params['timeout']) ? (float) $params['timeout'] : 0.0;
        $readTimeout = isset($params['read_write_timeout']) ? (float) $params['read_write_timeout'] : 0.0;
        $persistent = !empty($params['persistent']);
        $persistentId = (isset($params['persistent']) && is_string($params['persistent']))
            ? $params['persistent'] : null;

        $context = $this->buildStreamContext($params);

        if ($scheme === 'unix') {
            $socketPath = isset($params['path']) ? $params['path'] : (isset($params['host']) ? $params['host'] : '');
            $connected = $persistent
                ? $client->pconnect($socketPath, 0, $timeout, $persistentId, 0, $readTimeout)
                : $client->connect($socketPath, 0, $timeout, null, 0, $readTimeout);
        } else {
            $host = isset($params['host']) ? $params['host'] : '127.0.0.1';
            if (($scheme === 'tls' || $scheme === 'ssl') && strpos($host, '://') === false) {
                $host = $scheme . '://' . $host;
            }
            $port = isset($params['port']) ? (int) $params['port'] : 6379;

            if ($persistent) {
                $connected = !empty($context)
                    ? $client->pconnect($host, $port, $timeout, $persistentId, 0, $readTimeout, $context)
                    : $client->pconnect($host, $port, $timeout, $persistentId, 0, $readTimeout);
            } else {
                $connected = !empty($context)
                    ? $client->connect($host, $port, $timeout, null, 0, $readTimeout, $context)
                    : $client->connect($host, $port, $timeout, null, 0, $readTimeout);
            }
        }

        if (!$connected) {
            throw new AdapterException("Failed to connect to Redis server.");
        }

        $auth = $this->extractAuth($params);
        if ($auth !== null) {
            if (!$client->auth($auth)) {
                throw new AdapterException("Redis authentication failed.");
            }
        }

        if (isset($params['database']) && (int) $params['database'] !== 0) {
            if (!$client->select((int) $params['database'])) {
                throw new AdapterException("Failed to select Redis database " . (int) $params['database'] . ".");
            }
        }

        if ($readTimeout > 0) {
            $client->setOption(\Redis::OPT_READ_TIMEOUT, $readTimeout);
        }

        return $client;
    }

    /**
     * @param array $clusterNodes
     * @param array $options
     * @return \RedisCluster
     * @throws AdapterException|\RedisException
     */
    private function connectCluster(array $clusterNodes, array $options)
    {
        $seeds = array();
        $timeout = isset($options['timeout']) ? (float) $options['timeout'] : 0.0;
        $readTimeout = isset($options['read_write_timeout']) ? (float) $options['read_write_timeout'] : 0.0;
        $persistent = !empty($options['persistent']);
        $auth = $this->extractAuth($options);

        if ($auth === null && isset($options['parameters']) && is_array($options['parameters'])) {
            $auth = $this->extractAuth($options['parameters']);
        }

        foreach ($clusterNodes as $node) {
            $parsed = $this->normalizeNodeParameters($node);
            $scheme = isset($parsed['scheme']) ? strtolower((string) $parsed['scheme']) : 'tcp';
            $host = isset($parsed['host']) ? $parsed['host'] : '127.0.0.1';
            $port = isset($parsed['port']) ? (int) $parsed['port'] : 6379;

            $seed = ($scheme === 'tls' || $scheme === 'ssl')
                ? ($scheme . '://' . $host . ':' . $port)
                : ($host . ':' . $port);
            $seeds[] = $seed;

            if ($timeout === 0.0 && isset($parsed['timeout'])) {
                $timeout = (float) $parsed['timeout'];
            }
            if ($readTimeout === 0.0 && isset($parsed['read_write_timeout'])) {
                $readTimeout = (float) $parsed['read_write_timeout'];
            }
            if ($auth === null) {
                $auth = $this->extractAuth($parsed);
            }
        }

        $context = $this->buildStreamContext($options);

        return $this->createRedisCluster($seeds, $timeout, $readTimeout, $persistent, $auth, $context);
    }

    /**
     * @param array $sentinels
     * @param array $options
     * @return \Redis
     * @throws AdapterException|\RedisException
     */
    private function connectSentinel(array $sentinels, array $options)
    {
        $serviceName = $options['service'];
        $masterAddress = null;
        $lastException = null;

        foreach ($sentinels as $node) {
            $parsed = $this->normalizeNodeParameters($node, 26379);
            try {
                $sentinel = $this->createRedisSentinel($parsed);
                $address = $sentinel->getMasterAddrByName($serviceName);
                if (is_array($address) && count($address) >= 2 && !empty($address[0])) {
                    $masterAddress = $address;
                    break;
                }
            } catch (\Exception $e) {
                $lastException = $e;
            }
        }

        if ($masterAddress === null) {
            if ($lastException !== null) {
                throw new AdapterException(
                    "Unable to resolve master '" . $serviceName . "' from sentinels: " . $lastException->getMessage(),
                    0,
                    $lastException
                );
            }
            throw new AdapterException("Unable to resolve master '" . $serviceName . "' from sentinels.");
        }

        $masterParams = isset($options['parameters']) && is_array($options['parameters'])
            ? $options['parameters']
            : array();
        $masterParams['host'] = $masterAddress[0];
        $masterParams['port'] = (int) $masterAddress[1];

        if (!isset($masterParams['password']) && isset($options['password'])) {
            $masterParams['password'] = $options['password'];
        }
        if (!isset($masterParams['username']) && isset($options['username'])) {
            $masterParams['username'] = $options['username'];
        }
        if (!isset($masterParams['database']) && isset($options['database'])) {
            $masterParams['database'] = $options['database'];
        }
        if (!isset($masterParams['timeout']) && isset($options['timeout'])) {
            $masterParams['timeout'] = $options['timeout'];
        }
        if (!isset($masterParams['read_write_timeout']) && isset($options['read_write_timeout'])) {
            $masterParams['read_write_timeout'] = $options['read_write_timeout'];
        }

        return $this->connectStandalone($masterParams);
    }

    /**
     * Parses a node definition (array or URI string) into a normalized parameter array.
     *
     * @param mixed $node
     * @param int $defaultPort
     * @return array
     * @throws AdapterException
     */
    protected function normalizeNodeParameters($node, $defaultPort = 6379)
    {
        if (is_array($node)) {
            $params = $node;
            if (!isset($params['port']) && (!isset($params['scheme']) || strtolower($params['scheme']) !== 'unix')) {
                $params['port'] = $defaultPort;
            }
            return $params;
        }

        if (!is_string($node) || $node === '') {
            throw new AdapterException("Invalid Redis node configuration.");
        }

        $uri = (strpos($node, '://') === false) ? ('tcp://' . $node) : $node;
        $parts = parse_url($uri);
        if ($parts === false) {
            throw new AdapterException("Invalid Redis URI: " . $node);
        }

        $params = array();
        if (isset($parts['scheme'])) {
            $params['scheme'] = $parts['scheme'];
        }
        if (isset($parts['host'])) {
            $params['host'] = $parts['host'];
        }
        if (isset($parts['port'])) {
            $params['port'] = (int) $parts['port'];
        } elseif (!isset($params['scheme']) || strtolower($params['scheme']) !== 'unix') {
            $params['port'] = $defaultPort;
        }
        if (isset($parts['path'])) {
            $params['path'] = $parts['path'];
        }
        if (isset($parts['user'])) {
            $params['username'] = urldecode($parts['user']);
        }
        if (isset($parts['pass'])) {
            $params['password'] = urldecode($parts['pass']);
        }
        if (isset($parts['query'])) {
            $query = array();
            parse_str($parts['query'], $query);
            foreach ($query as $key => $value) {
                $params[$key] = $value;
            }
        }

        return $params;
    }

    /**
     * @param array $params
     * @return string|array|null
     */
    private function extractAuth(array $params)
    {
        if (isset($params['auth']) && $params['auth'] !== '' && $params['auth'] !== null) {
            return $params['auth'];
        }
        if (isset($params['password']) && $params['password'] !== '' && $params['password'] !== null) {
            if (is_array($params['password'])) {
                return $params['password'];
            }
            if (isset($params['username']) && $params['username'] !== '' && $params['username'] !== null) {
                return array($params['username'], $params['password']);
            }
            return $params['password'];
        }
        return null;
    }

    /**
     * @param array $params
     * @return array
     */
    private function buildStreamContext(array $params)
    {
        if (isset($params['tls']) && is_array($params['tls'])) {
            return array('stream' => $params['tls']);
        }
        if (isset($params['ssl']) && is_array($params['ssl'])) {
            return array('stream' => $params['ssl']);
        }
        return array();
    }

    /**
     * @return \Redis
     */
    protected function createRedisClient()
    {
        return new \Redis();
    }

    /**
     * @param array $seeds
     * @param float $timeout
     * @param float $readTimeout
     * @param bool $persistent
     * @param string|array|null $auth
     * @param array $context
     * @return \RedisCluster
     */
    protected function createRedisCluster(
        array $seeds,
        $timeout,
        $readTimeout,
        $persistent,
        $auth,
        array $context = array()
    ) {
        if (!empty($context)) {
            return new \RedisCluster(null, $seeds, $timeout, $readTimeout, $persistent, $auth, $context);
        }
        return new \RedisCluster(null, $seeds, $timeout, $readTimeout, $persistent, $auth);
    }

    /**
     * @param array $params
     * @return \RedisSentinel
     */
    protected function createRedisSentinel(array $params)
    {
        $host = isset($params['host']) ? $params['host'] : '127.0.0.1';
        $port = isset($params['port']) ? (int) $params['port'] : 26379;
        $timeout = isset($params['timeout']) ? (float) $params['timeout'] : 0.0;
        $readTimeout = isset($params['read_write_timeout']) ? (float) $params['read_write_timeout'] : 0.0;
        $auth = $this->extractAuth($params);

        $redisExtVersion = phpversion('redis');
        if ($redisExtVersion !== false && version_compare($redisExtVersion, '6.0.0', '>=')) {
            $sentinelOptions = array(
                'host' => $host,
                'port' => $port,
                'connectTimeout' => $timeout,
                'readTimeout' => $readTimeout,
            );
            if ($auth !== null) {
                $sentinelOptions['auth'] = $auth;
            }
            return new \RedisSentinel($sentinelOptions);
        }

        if ($auth !== null) {
            return new \RedisSentinel($host, $port, $timeout, null, 0, $readTimeout, $auth);
        }
        return new \RedisSentinel($host, $port, $timeout, null, 0, $readTimeout);
    }

    /**
     * @param string $key
     * @return string|null
     */
    public function get($key)
    {
        $value = $this->getClient()->get($key);
        return ($value === false) ? null : $value;
    }

    /**
     * @param array $keys
     * @return array
     */
    public function fetchMany(array $keys = array())
    {
        $toReturn = array();
        if (empty($keys)) {
            return $toReturn;
        }
        $values = $this->getClient()->mGet($keys);
        if (!is_array($values)) {
            return $toReturn;
        }
        foreach ($keys as $index => $key) {
            $val = isset($values[$index]) ? $values[$index] : false;
            $toReturn[$key] = ($val === false) ? null : $val;
        }
        return $toReturn;
    }

    /**
     * @param string $key
     * @param mixed $value
     * @return bool
     */
    public function isOnList($key, $value)
    {
        return (bool) $this->getClient()->sIsMember($key, $value);
    }

    /**
     * @param string $key
     * @return array
     */
    public function sMembers($key)
    {
        $members = $this->getClient()->sMembers($key);
        return is_array($members) ? $members : array();
    }

    /**
     * @param string $pattern
     * @return array
     */
    public function getKeys($pattern = '*')
    {
        $keys = $this->getClient()->keys($pattern);
        if (!is_array($keys)) {
            return array();
        }
        if ($this->prefix !== null && $this->prefix !== '') {
            $prefix = $this->prefix;
            foreach ($keys as $index => $key) {
                $keys[$index] = self::stripPrefix($key, $prefix);
            }
        }
        return $keys;
    }

    /**
     * @param string $queueName
     * @param mixed $item
     * @return int
     */
    public function rightPushQueue($queueName, $item)
    {
        $items = is_array($item) ? array_values($item) : array($item);
        if (empty($items)) {
            return 0;
        }
        $result = $this->getClient()->rPush($queueName, ...$items);
        return ($result === false) ? 0 : (int) $result;
    }

    /**
     * @param string $key
     * @param int $ttl
     * @return bool
     */
    public function expireKey($key, $ttl)
    {
        return (bool) $this->getClient()->expire($key, (int) $ttl);
    }
}
