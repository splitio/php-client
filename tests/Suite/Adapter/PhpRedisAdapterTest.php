<?php

namespace SplitIO\Test\Suite\Adapter;

use SplitIO\Component\Cache\Pool;
use SplitIO\Component\Cache\Storage\Adapter\CacheStorageAdapterInterface;
use SplitIO\Component\Cache\Storage\Adapter\PhpRedis;
use SplitIO\Component\Cache\Storage\Adapter\SafeRedisWrapper;
use SplitIO\Component\Cache\Storage\Exception\AdapterException;
use SplitIO\Component\Common\Di;
use SplitIO\Sdk;

class PhpRedisAdapterTest extends \PHPUnit\Framework\TestCase
{
    /** @var \Redis|null */
    private $rawRedis = null;

    protected function setUp(): void
    {
        if (!extension_loaded('redis')) {
            $this->markTestSkipped('ext-redis is not loaded.');
        }

        $this->rawRedis = new \Redis();
        $this->rawRedis->connect(REDIS_HOST, REDIS_PORT);
    }

    protected function tearDown(): void
    {
        if ($this->rawRedis !== null) {
            $this->rawRedis->close();
        }
    }

    private function getMockedLogger()
    {
        $logger = $this
            ->getMockBuilder('\SplitIO\Component\Log\Logger')
            ->disableOriginalConstructor()
            ->setMethods(array(
                'warning', 'debug', 'error', 'info', 'critical', 'emergency',
                'alert', 'notice', 'write', 'log'
            ))
            ->getMock();

        Di::set(Di::KEY_LOG, $logger);

        return $logger;
    }

    private function createStandaloneAdapter(array $extraOptions = array(), array $extraParams = array())
    {
        $params = array_merge(array(
            'scheme' => 'tcp',
            'host' => REDIS_HOST,
            'port' => REDIS_PORT,
            'timeout' => 3.0,
            'database' => 0,
        ), $extraParams);

        $config = array('parameters' => $params);
        if (!empty($extraOptions)) {
            $config['options'] = $extraOptions;
        }

        return new PhpRedis($config);
    }

    // -------------------------------------------------------------------------
    // Configuration validation tests (parity with PRedis)
    // -------------------------------------------------------------------------

    public function testEmptyConfigurationThrows()
    {
        $this->expectException(AdapterException::class);
        $this->expectExceptionMessage('Wrong configuration of redis.');
        new PhpRedis(array());
    }

    public function testEmptySentinelsThrows()
    {
        $this->expectException(AdapterException::class);
        $this->expectExceptionMessage('At least one sentinel is required.');
        new PhpRedis(array(
            'sentinels' => array(),
            'options' => array('distributedStrategy' => 'sentinel'),
        ));
    }

    public function testSentinelsWithoutServiceThrows()
    {
        $logger = $this->getMockedLogger();
        $logger->expects($this->once())
            ->method('warning')
            ->with($this->equalTo("'replication' option was deprecated please use 'distributedStrategy'"));

        $this->expectException(AdapterException::class);
        $this->expectExceptionMessage('Master name is required in replication mode for sentinel.');
        new PhpRedis(array(
            'sentinels' => array('127.0.0.1:26379'),
            'options' => array('replication' => 'sentinel'),
        ));
    }

    public function testInvalidDistributedStrategyThrows()
    {
        $this->expectException(AdapterException::class);
        $this->expectExceptionMessage("Wrong configuration of redis 'distributedStrategy'.");
        new PhpRedis(array(
            'clusterNodes' => array('127.0.0.1:6379'),
            'options' => array('distributedStrategy' => 'invalid'),
        ));
    }

    public function testEmptyClusterNodesThrows()
    {
        $this->expectException(AdapterException::class);
        $this->expectExceptionMessage('At least one clusterNode is required.');
        new PhpRedis(array(
            'clusterNodes' => array(),
            'options' => array('distributedStrategy' => 'cluster'),
        ));
    }

    public function testInvalidKeyHashTagThrows()
    {
        $this->expectException(AdapterException::class);
        $this->expectExceptionMessage('keyHashTag is not valid.');
        new PhpRedis(array(
            'clusterNodes' => array('127.0.0.1:6379'),
            'options' => array(
                'distributedStrategy' => 'cluster',
                'keyHashTag' => 'INVALID',
            ),
        ));
    }

    public function testInvalidKeyHashTagsThrows()
    {
        $this->expectException(AdapterException::class);
        $this->expectExceptionMessage('keyHashTags size is zero after filtering valid elements.');
        new PhpRedis(array(
            'clusterNodes' => array('127.0.0.1:6379'),
            'options' => array(
                'distributedStrategy' => 'cluster',
                'keyHashTags' => array('one', 'two'),
            ),
        ));
    }

    public function testTlsWithDistributedStrategyThrows()
    {
        $this->expectException(AdapterException::class);
        $this->expectExceptionMessage('SSL/TLS cannot be used together with sentinel/cluster yet');
        new PhpRedis(array(
            'options' => array('distributedStrategy' => 'cluster'),
            'parameters' => array('tls' => array()),
        ));
    }

    public function testInvalidNodeParameterThrows()
    {
        $this->expectException(AdapterException::class);
        $this->expectExceptionMessage('Invalid Redis node configuration.');
        new PhpRedis(array(
            'parameters' => 12345,
        ));
    }

    // -------------------------------------------------------------------------
    // Standalone Redis integration tests
    // -------------------------------------------------------------------------

    public function testGetHitAndMiss()
    {
        $adapter = $this->createStandaloneAdapter();
        $key = 'phpredis_test_get_key';
        $this->rawRedis->set($key, 'hello-phpredis');

        try {
            $this->assertSame('hello-phpredis', $adapter->get($key));
            $this->assertNull($adapter->get('phpredis_nonexistent_key_' . uniqid()));
        } finally {
            $this->rawRedis->del($key);
        }
    }

    public function testGetAndGetKeysWithPrefix()
    {
        $prefix = 'phpredis-prefix-test';
        $adapter = $this->createStandaloneAdapter(array('prefix' => $prefix));

        $k1 = $prefix . '.SPLITIO.split.flag_a';
        $k2 = $prefix . '.SPLITIO.split.flag_b';
        $this->rawRedis->set($k1, 'val_a');
        $this->rawRedis->set($k2, 'val_b');

        try {
            $this->assertSame('val_a', $adapter->get('SPLITIO.split.flag_a'));

            $keys = $adapter->getKeys('SPLITIO.split.*');
            sort($keys);
            $this->assertSame(array('SPLITIO.split.flag_a', 'SPLITIO.split.flag_b'), $keys);
        } finally {
            $this->rawRedis->del($k1, $k2);
        }
    }

    public function testPrefixWithTrailingDotNotDuplicated()
    {
        $adapter = $this->createStandaloneAdapter(array('prefix' => 'phpredis-dot.'));
        $rawKey = 'phpredis-dot.my_key';
        $this->rawRedis->set($rawKey, 'dot-value');

        try {
            $this->assertSame('dot-value', $adapter->get('my_key'));
        } finally {
            $this->rawRedis->del($rawKey);
        }
    }

    public function testStandaloneWithUriParameters()
    {
        $uri = 'tcp://' . REDIS_HOST . ':' . REDIS_PORT . '?timeout=3&database=0';
        $adapter = new PhpRedis(array('parameters' => $uri));
        $key = 'phpredis_uri_key';
        $this->rawRedis->set($key, 'uri-val');

        try {
            $this->assertSame('uri-val', $adapter->get($key));
        } finally {
            $this->rawRedis->del($key);
        }
    }

    public function testStandaloneWithDatabaseSelection()
    {
        $adapter = $this->createStandaloneAdapter(array(), array('database' => 1));
        $key = 'phpredis_db1_key';

        $db1 = new \Redis();
        $db1->connect(REDIS_HOST, REDIS_PORT);
        $db1->select(1);
        $db1->set($key, 'from-db-1');

        try {
            $this->assertSame('from-db-1', $adapter->get($key));
        } finally {
            $db1->del($key);
            $db1->close();
        }
    }

    public function testFetchManyWithHitsAndMisses()
    {
        $adapter = $this->createStandaloneAdapter(array('prefix' => 'phpredis-mget'));
        $this->rawRedis->set('phpredis-mget.k1', 'v1');
        $this->rawRedis->set('phpredis-mget.k2', 'v2');

        try {
            $this->assertSame(array(), $adapter->fetchMany(array()));
            $result = $adapter->fetchMany(array('k1', 'missing_key', 'k2'));
            $this->assertSame(array(
                'k1' => 'v1',
                'missing_key' => null,
                'k2' => 'v2',
            ), $result);
        } finally {
            $this->rawRedis->del('phpredis-mget.k1', 'phpredis-mget.k2');
        }
    }

    public function testSetOperationsIsOnListAndSMembers()
    {
        $adapter = $this->createStandaloneAdapter(array('prefix' => 'phpredis-set'));
        $rawKey = 'phpredis-set.segment_a';
        $this->rawRedis->sAdd($rawKey, 'user_1', 'user_2');

        try {
            $this->assertTrue($adapter->isOnList('segment_a', 'user_1'));
            $this->assertFalse($adapter->isOnList('segment_a', 'user_999'));

            $members = $adapter->sMembers('segment_a');
            sort($members);
            $this->assertSame(array('user_1', 'user_2'), $members);
            $this->assertSame(array(), $adapter->sMembers('nonexistent_set'));
        } finally {
            $this->rawRedis->del($rawKey);
        }
    }

    public function testRightPushQueueSingleAndBatchAndExpireKey()
    {
        $adapter = $this->createStandaloneAdapter(array('prefix' => 'phpredis-queue'));
        $rawKey = 'phpredis-queue.impressions';
        $this->rawRedis->del($rawKey);

        try {
            $this->assertSame(0, $adapter->rightPushQueue('impressions', array()));
            $this->assertSame(1, $adapter->rightPushQueue('impressions', 'item-1'));
            $this->assertSame(3, $adapter->rightPushQueue('impressions', array('item-2', 'item-3')));

            $stored = $this->rawRedis->lRange($rawKey, 0, -1);
            $this->assertSame(array('item-1', 'item-2', 'item-3'), $stored);

            $this->assertTrue($adapter->expireKey('impressions', 120));
            $this->assertGreaterThan(0, $this->rawRedis->ttl($rawKey));
            $this->assertFalse($adapter->expireKey('nonexistent_queue_' . uniqid(), 120));
        } finally {
            $this->rawRedis->del($rawKey);
        }
    }

    // -------------------------------------------------------------------------
    // Cluster & Sentinel unit tests (mocked phpredis clients)
    // -------------------------------------------------------------------------

    public function testClusterModeBuildsSeedsAndPrefixAndStripsPrefixOnGetKeys()
    {
        $clusterMock = $this->getMockBuilder('\RedisCluster')
            ->disableOriginalConstructor()
            ->onlyMethods(array('setOption', 'get', 'keys'))
            ->getMock();

        $clusterMock->expects($this->once())
            ->method('setOption')
            ->with(\Redis::OPT_PREFIX, '{TAG}app.');

        $clusterMock->expects($this->once())
            ->method('get')
            ->with('k1')
            ->willReturn('cluster-val');

        $clusterMock->expects($this->once())
            ->method('keys')
            ->with('SPLITIO.*')
            ->willReturn(array('{TAG}app.SPLITIO.split.a', '{TAG}app.SPLITIO.split.b'));

        $captured = array();
        $adapter = new TestablePhpRedis(
            array(
                'clusterNodes' => array('tcp://node1:7000?timeout=2.5', 'node2:7001'),
                'options' => array(
                    'distributedStrategy' => 'cluster',
                    'keyHashTag' => '{TAG}',
                    'prefix' => 'app',
                ),
            ),
            null,
            function ($seeds, $timeout, $readTimeout, $persistent, $auth, $context) use ($clusterMock, &$captured) {
                $captured = compact('seeds', 'timeout', 'readTimeout', 'persistent', 'auth', 'context');
                return $clusterMock;
            }
        );

        $this->assertSame('cluster-val', $adapter->get('k1'));
        $this->assertSame(array('SPLITIO.split.a', 'SPLITIO.split.b'), $adapter->getKeys('SPLITIO.*'));
        $this->assertSame(array('node1:7000', 'node2:7001'), $captured['seeds']);
        $this->assertSame(2.5, $captured['timeout']);
    }

    public function testSentinelModeFailoverAndConnectsToResolvedMaster()
    {
        $failingSentinel = new class {
            public function getMasterAddrByName($service)
            {
                throw new \RedisException('Sentinel unreachable');
            }
        };

        $workingSentinel = new class {
            public $queriedService = null;
            public function getMasterAddrByName($service)
            {
                $this->queriedService = $service;
                return array('10.0.0.5', '6380');
            }
        };

        $redisMock = $this->getMockBuilder('\Redis')
            ->disableOriginalConstructor()
            ->onlyMethods(array('connect', 'auth', 'select', 'setOption', 'get'))
            ->getMock();

        $redisMock->expects($this->once())
            ->method('connect')
            ->with('10.0.0.5', 6380, 1.5, null, 0, 0.0)
            ->willReturn(true);

        $redisMock->expects($this->once())
            ->method('auth')
            ->with('secret-pass')
            ->willReturn(true);

        $redisMock->expects($this->once())
            ->method('select')
            ->with(2)
            ->willReturn(true);

        $redisMock->expects($this->once())
            ->method('setOption')
            ->with(\Redis::OPT_PREFIX, 'sent.');

        $redisMock->expects($this->once())
            ->method('get')
            ->with('flag')
            ->willReturn('on');

        $sentinelCalls = 0;
        $adapter = new TestablePhpRedis(
            array(
                'sentinels' => array('tcp://sentinel1:26379?timeout=1', 'tcp://sentinel2:26379?timeout=1'),
                'options' => array(
                    'distributedStrategy' => 'sentinel',
                    'service' => 'mymaster',
                    'prefix' => 'sent',
                    'password' => 'secret-pass',
                    'database' => 2,
                    'timeout' => 1.5,
                ),
            ),
            function () use ($redisMock) {
                return $redisMock;
            },
            null,
            function () use (&$sentinelCalls, $failingSentinel, $workingSentinel) {
                $sentinelCalls++;
                return ($sentinelCalls === 1) ? $failingSentinel : $workingSentinel;
            }
        );

        $this->assertSame('on', $adapter->get('flag'));
        $this->assertSame(2, $sentinelCalls);
        $this->assertSame('mymaster', $workingSentinel->queriedService);
    }

    public function testSentinelModeThrowsWhenNoSentinelResolvesMaster()
    {
        $emptySentinel = new class {
            public function getMasterAddrByName($service)
            {
                return false;
            }
        };

        $adapter = new TestablePhpRedis(
            array(
                'sentinels' => array('tcp://sentinel1:26379'),
                'options' => array(
                    'distributedStrategy' => 'sentinel',
                    'service' => 'mymaster',
                ),
            ),
            null,
            null,
            function () use ($emptySentinel) {
                return $emptySentinel;
            }
        );

        $this->expectException(AdapterException::class);
        $this->expectExceptionMessage("Unable to resolve master 'mymaster' from sentinels.");
        $adapter->get('flag');
    }

    // -------------------------------------------------------------------------
    // Pool, SafeRedisWrapper & Sdk::factory integration tests
    // -------------------------------------------------------------------------

    public function testPoolWithPhpRedisAdapter()
    {
        $pool = new Pool(array(
            'adapter' => array(
                'name' => 'phpredis',
                'options' => array(
                    'parameters' => array(
                        'host' => REDIS_HOST,
                        'port' => REDIS_PORT,
                    ),
                    'options' => array(
                        'prefix' => 'phpredis-pool',
                    ),
                ),
            ),
        ));

        $rawKey = 'phpredis-pool.pool_key';
        $this->rawRedis->set($rawKey, 'pool-val');

        try {
            $this->assertSame('pool-val', $pool->get('pool_key'));
        } finally {
            $this->rawRedis->del($rawKey);
        }
    }

    public function testPoolRejectsUnsupportedAdapterName()
    {
        $this->expectException(AdapterException::class);
        $this->expectExceptionMessage('Unsupported cache adapter: memcached');
        new Pool(array(
            'adapter' => array(
                'name' => 'memcached',
                'options' => array(),
            ),
        ));
    }

    public function testPoolAcceptsAdapterInstanceDirectly()
    {
        $stub = $this->createMock(CacheStorageAdapterInterface::class);
        $stub->expects($this->once())->method('get')->with('k')->willReturn('v');

        $pool = new Pool(array('adapter' => $stub));
        $this->assertSame('v', $pool->get('k'));
    }

    public function testSafeRedisWrapperCatchesPhpRedisExceptions()
    {
        $this->getMockedLogger();

        $adapter = new PhpRedis(array(
            'parameters' => array(
                'host' => '127.0.0.1',
                'port' => 1, // unreachable port -> triggers lazy connection error
                'timeout' => 0.1,
            ),
        ));

        $wrapper = new SafeRedisWrapper($adapter);
        $this->assertNull($wrapper->get('some'));
        $this->assertSame(array(), $wrapper->fetchMany(array('some')));
        $this->assertFalse($wrapper->isOnList('some', 'another'));
        $this->assertSame(array(), $wrapper->getKeys('some'));
        $this->assertSame(0, $wrapper->rightPushQueue('some', 'another'));
        $this->assertFalse($wrapper->expireKey('some', 10));
        $this->assertSame(array(), $wrapper->sMembers('key'));
    }

    public function testSdkFactoryRegistersPhpRedisCacheAdapter()
    {
        Di::set(Di::KEY_FACTORY_TRACKER, false);

        try {
            $factory = Sdk::factory('some-api-key', array(
                'cache' => array(
                    'adapter' => 'phpredis',
                    'parameters' => array(
                        'host' => REDIS_HOST,
                        'port' => REDIS_PORT,
                    ),
                    'options' => array(
                        'prefix' => 'phpredis-sdk-test',
                    ),
                ),
            ));

            $this->assertNotNull($factory);
            $rawKey = 'phpredis-sdk-test.sdk_key';
            $this->rawRedis->set($rawKey, 'sdk-val');

            try {
                $this->assertSame('sdk-val', Di::getCache()->get('sdk_key'));
            } finally {
                $this->rawRedis->del($rawKey);
            }
        } finally {
            Di::set(Di::KEY_FACTORY_TRACKER, false);
        }
    }
}

/**
 * Helper subclass to inject mocked phpredis clients for cluster/sentinel unit tests.
 */
class TestablePhpRedis extends PhpRedis
{
    /** @var callable|null */
    private $redisFactory;

    /** @var callable|null */
    private $clusterFactory;

    /** @var callable|null */
    private $sentinelFactory;

    public function __construct(
        array $options,
        $redisFactory = null,
        $clusterFactory = null,
        $sentinelFactory = null
    ) {
        parent::__construct($options);
        $this->redisFactory = $redisFactory;
        $this->clusterFactory = $clusterFactory;
        $this->sentinelFactory = $sentinelFactory;
    }

    protected function createRedisClient()
    {
        if ($this->redisFactory !== null) {
            return call_user_func($this->redisFactory);
        }
        return parent::createRedisClient();
    }

    protected function createRedisCluster(
        array $seeds,
        $timeout,
        $readTimeout,
        $persistent,
        $auth,
        array $context = array()
    ) {
        if ($this->clusterFactory !== null) {
            return call_user_func(
                $this->clusterFactory,
                $seeds,
                $timeout,
                $readTimeout,
                $persistent,
                $auth,
                $context
            );
        }
        return parent::createRedisCluster($seeds, $timeout, $readTimeout, $persistent, $auth, $context);
    }

    protected function createRedisSentinel(array $params)
    {
        if ($this->sentinelFactory !== null) {
            return call_user_func($this->sentinelFactory, $params);
        }
        return parent::createRedisSentinel($params);
    }
}
