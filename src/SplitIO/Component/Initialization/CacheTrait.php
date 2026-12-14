<?php
namespace SplitIO\Component\Initialization;

use SplitIO\Component\Cache\Pool;
use SplitIO\Component\Common\ServiceProvider;

class CacheTrait
{
    public static function addCache($adapter, array $options)
    {
        $adapterName = (is_string($adapter) && $adapter !== '') ? $adapter : 'predis';
        $prefix = $adapterName . '-';

        $getOption = function ($key) use ($options, $prefix) {
            if (isset($options[$prefix . $key])) {
                return $options[$prefix . $key];
            }
            if (isset($options['predis-' . $key])) {
                return $options['predis-' . $key];
            }
            return null;
        };

        $adapter_config = array(
            'name' => $adapterName,
            'options' => array(
                'options'               => $getOption('options'),
                'parameters'            => $getOption('parameters'),
                'sentinels'             => $getOption('sentinels'),
                'clusterNodes'          => $getOption('clusterNodes'),
                'distributedStrategy'   => $getOption('distributedStrategy'),
            )
        );

        ServiceProvider::registerCache(new Pool(array('adapter' => $adapter_config)));
    }
}
