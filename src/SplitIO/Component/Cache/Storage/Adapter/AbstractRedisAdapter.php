<?php
namespace SplitIO\Component\Cache\Storage\Adapter;

use SplitIO\Component\Cache\Storage\Exception\AdapterException;
use SplitIO\Component\Common\Di;
use SplitIO\Component\Utils as SplitIOUtils;

/**
 * Base class for Redis cache storage adapters providing shared configuration
 * validation and key-prefix normalization.
 *
 * @package SplitIO\Component\Cache\Storage\Adapter
 */
abstract class AbstractRedisAdapter implements CacheStorageAdapterInterface
{
    /**
     * @param mixed $nodes
     * @param string $type
     * @return string|null
     */
    protected function isValidConfigArray($nodes, $type)
    {
        if (!is_array($nodes)) {
            return $type . "s must be an array.";
        }
        if (empty($nodes)) {
            return "At least one " . $type . " is required.";
        }
        if (SplitIOUtils\isAssociativeArray($nodes)) {
            return $type . "s must not be an associative array.";
        }
        return null;
    }

    /**
     * @param mixed $sentinels
     * @param array $options
     * @return bool
     * @throws AdapterException
     */
    protected function isValidSentinelConfig($sentinels, $options)
    {
        $msg = $this->isValidConfigArray($sentinels, 'sentinel');
        if (!is_null($msg)) {
            throw new AdapterException($msg);
        }
        if (!isset($options['service'])) {
            throw new AdapterException('Master name is required in replication mode for sentinel.');
        }
        return true;
    }

    /**
     * @param mixed $keyHashTag
     * @return array
     */
    protected function validateKeyHashTag($keyHashTag)
    {
        if (!is_string($keyHashTag)) {
            return array('valid' => false, 'msg' => 'keyHashTag must be string.');
        }
        if ((strlen($keyHashTag) < 3) || ($keyHashTag[0] != "{") ||
            (substr($keyHashTag, -1) != "}") || (substr_count($keyHashTag, "{") != 1) ||
            (substr_count($keyHashTag, "}") != 1)) {
            return array('valid' => false, 'msg' => 'keyHashTag is not valid.');
        }
        return array('valid' => true, 'msg' => '');
    }

    /**
     * @param mixed $options
     * @return string
     * @throws AdapterException
     */
    protected function getDefaultKeyHashTag($options)
    {
        if (!isset($options['keyHashTag'])) {
            return "{SPLITIO}";
        }
        $validation = $this->validateKeyHashTag($options['keyHashTag']);
        if (!($validation['valid'])) {
            throw new AdapterException($validation['msg']);
        }
        return $options['keyHashTag'];
    }

    /**
     * @param mixed $options
     * @return string
     * @throws AdapterException
     */
    protected function selectKeyHashTag($options)
    {
        if (!isset($options['keyHashTags'])) {
            return $this->getDefaultKeyHashTag($options);
        }
        $keyHashTags = $options['keyHashTags'];
        $msg = $this->isValidConfigArray($keyHashTags, 'keyHashTags');
        if (!is_null($msg)) {
            throw new AdapterException($msg);
        }
        $filteredArray = array_filter(
            $keyHashTags,
            function ($value) {
                return $this->validateKeyHashTag($value)['valid'];
            }
        );
        if (empty($filteredArray)) {
            throw new AdapterException('keyHashTags size is zero after filtering valid elements.');
        }
        return $filteredArray[array_rand($filteredArray, 1)];
    }

    /**
     * @param mixed $clusters
     * @return bool
     * @throws AdapterException
     */
    protected function isValidClusterConfig($clusters)
    {
        $msg = $this->isValidConfigArray($clusters, 'clusterNode');
        if (!is_null($msg)) {
            throw new AdapterException($msg);
        }
        return true;
    }

    /**
     * @param mixed $parameters
     * @param mixed $options
     * @throws AdapterException
     */
    protected function assertNoTlsWithDistributedStrategy($parameters, $options)
    {
        if (isset($options['distributedStrategy']) && isset($parameters['tls'])) {
            throw new AdapterException("SSL/TLS cannot be used together with sentinel/cluster yet");
        }
    }

    /**
     * Normalizes deprecated 'replication' option to 'distributedStrategy'.
     *
     * @param mixed $options
     * @return mixed
     */
    protected function resolveDistributedStrategy($options)
    {
        if (isset($options['replication'])) {
            Di::getLogger()->warning("'replication' option was deprecated please use 'distributedStrategy'");
            if (!isset($options['distributedStrategy'])) {
                $options['distributedStrategy'] = $options['replication'];
            }
        }
        return $options;
    }

    /**
     * @param mixed $prefix
     * @return string|null
     */
    protected static function normalizePrefix($prefix)
    {
        if ($prefix && is_string($prefix) && strlen($prefix)) {
            if ($prefix[strlen($prefix) - 1] == '.') {
                return $prefix;
            }
            return $prefix . '.';
        }
        return null;
    }

    /**
     * Strips the configured key prefix from a returned key.
     *
     * @param string $key
     * @param string|null $prefix
     * @return string
     */
    protected static function stripPrefix($key, $prefix)
    {
        if ($prefix && is_string($key) && strpos($key, $prefix) === 0) {
            return substr($key, strlen($prefix));
        }
        return $key;
    }
}
