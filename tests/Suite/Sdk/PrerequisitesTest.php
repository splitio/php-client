<?php
namespace SplitIO\Test\Suite\Sdk;

use SplitIO\Component\Common\Di;
use SplitIO\Grammar\Condition\Matcher\PrerequisitesMatcher;
use SplitIO\Sdk\Evaluator;
use SplitIO\Sdk\Impressions\ImpressionLabel;

class PrerequisitesTest extends \PHPUnit\Framework\TestCase
{
    private static function evaluator(array $treatments)
    {
        return new class($treatments) {
            private $treatments;
            public function __construct($treatments)
            {
                $this->treatments = $treatments;
            }
            public function evaluateFeature($key, $bucketingKey, $name, $attributes = null)
            {
                return array('treatment' => isset($this->treatments[$name]) ? $this->treatments[$name] : 'control');
            }
        };
    }

    public function testMatcherSinglePrerequisite()
    {
        $ev = self::evaluator(array('always-on' => 'on', 'always-off' => 'off'));
        $this->assertTrue((new PrerequisitesMatcher(array(array('n' => 'always-on', 'ts' => array('x', 'on')))))
            ->match('k', null, null, $ev));
        $this->assertFalse((new PrerequisitesMatcher(array(array('n' => 'always-on', 'ts' => array('off', 'v1')))))
            ->match('k', null, null, $ev));
        $this->assertTrue((new PrerequisitesMatcher(array(array('n' => 'always-off', 'ts' => array('off')))))
            ->match('k', null, null, $ev));
    }

    public function testMatcherMultiplePrerequisites()
    {
        $ev = self::evaluator(array('always-on' => 'on', 'always-off' => 'off'));
        $ok = array(array('n' => 'always-on', 'ts' => array('on')), array('n' => 'always-off', 'ts' => array('off')));
        $ko = array(array('n' => 'always-on', 'ts' => array('on')), array('n' => 'always-off', 'ts' => array('on')));
        $this->assertTrue((new PrerequisitesMatcher($ok))->match('k', null, null, $ev));
        $this->assertFalse((new PrerequisitesMatcher($ko))->match('k', null, null, $ev));
    }

    public function testMatcherEdgeCases()
    {
        $ev = self::evaluator(array('always-on' => 'on'));
        $this->assertTrue((new PrerequisitesMatcher(null))->match('k', null, null, $ev));
        $this->assertTrue((new PrerequisitesMatcher(array()))->match('k', null, null, $ev));
        $this->assertFalse((new PrerequisitesMatcher(array(array('n' => 'missing', 'ts' => array('on', 'off')))))
            ->match('k', null, null, $ev));
        $this->assertFalse((new PrerequisitesMatcher(array(array('n' => 'always-on', 'ts' => array()))))
            ->match('k', null, null, $ev));
    }

    public function testEvaluatorAndManager()
    {
        Di::set(Di::KEY_FACTORY_TRACKER, false);
        $parameters = array('scheme' => 'redis', 'host' => REDIS_HOST, 'port' => REDIS_PORT, 'timeout' => 881);
        $factory = \SplitIO\Sdk::factory('test-api-key', array('cache' => array(
            'adapter' => 'predis',
            'parameters' => $parameters,
            'options' => array('prefix' => TEST_PREFIX)
        )));
        $redis = new \Predis\Client(array('host' => REDIS_HOST, 'port' => REDIS_PORT), array('prefix' => TEST_PREFIX));

        $flag = function ($name, $default, $treatment, $prerequisites = null) {
            $split = array(
                'name' => $name, 'trafficTypeName' => 'user', 'seed' => 1, 'status' => 'ACTIVE',
                'killed' => false, 'defaultTreatment' => $default, 'changeNumber' => 5, 'algo' => 2,
                'conditions' => array(array(
                    'conditionType' => 'ROLLOUT',
                    'matcherGroup' => array('combiner' => 'AND', 'matchers' => array(
                        array('matcherType' => 'ALL_KEYS', 'negate' => false)
                    )),
                    'partitions' => array(array('treatment' => $treatment, 'size' => 100)),
                    'label' => 'default rule'
                )),
                'configurations' => array('off' => '{"a":1}')
            );
            if ($prerequisites !== null) {
                $split['prerequisites'] = $prerequisites;
            }
            return json_encode($split);
        };
        $names = array('prq_parent', 'prq_child_met', 'prq_child_unmet', 'prq_child_missing', 'prq_cyc_a', 'prq_cyc_b');
        $redis->set('SPLITIO.split.prq_cyc_a', $flag('prq_cyc_a', 'off', 'on', array(
            array('n' => 'prq_cyc_b', 'ts' => array('on'))
        )));
        $redis->set('SPLITIO.split.prq_cyc_b', $flag('prq_cyc_b', 'off', 'on', array(
            array('n' => 'prq_cyc_a', 'ts' => array('on', 'control'))
        )));
        $redis->set('SPLITIO.split.prq_parent', $flag('prq_parent', 'off', 'v1'));
        $redis->set('SPLITIO.split.prq_child_met', $flag('prq_child_met', 'off', 'on', array(
            array('n' => 'prq_parent', 'ts' => array('v1'))
        )));
        $redis->set('SPLITIO.split.prq_child_unmet', $flag('prq_child_unmet', 'off', 'on', array(
            array('n' => 'prq_parent', 'ts' => array('v2'))
        )));
        $redis->set('SPLITIO.split.prq_child_missing', $flag('prq_child_missing', 'off', 'on', array(
            array('n' => 'does_not_exist', 'ts' => array('on'))
        )));

        try {
            $client = $factory->client();
            $this->assertEquals('on', $client->getTreatment('k', 'prq_child_met'));
            $this->assertEquals('off', $client->getTreatment('k', 'prq_child_unmet'));
            $this->assertEquals('off', $client->getTreatment('k', 'prq_child_missing'));
            // circular prerequisites must not recurse forever
            $this->assertEquals('off', $client->getTreatment('k', 'prq_cyc_a'));
            $this->assertEquals('off', $client->getTreatment('k', 'prq_cyc_b'));
            $evaluator = new Evaluator();
            $unmet = $evaluator->evaluateFeature('k', null, 'prq_child_unmet');
            $this->assertEquals('off', $unmet['treatment']);
            $this->assertEquals(ImpressionLabel::PREREQUISITES_NOT_MET, $unmet['impression']['label']);
            $this->assertEquals('prerequisites not met', $unmet['impression']['label']);
            $this->assertEquals(5, $unmet['impression']['changeNumber']);
            $met = $evaluator->evaluateFeature('k', null, 'prq_child_met');
            $this->assertEquals('default rule', $met['impression']['label']);
            $cfg = $client->getTreatmentWithConfig('k', 'prq_child_unmet');
            $this->assertEquals('{"a":1}', $cfg['config']);

            $view = $factory->manager()->split('prq_child_met');
            $this->assertEquals(
                array(array('flagName' => 'prq_parent', 'treatments' => array('v1'))),
                $view->getPrerequisites()
            );
            $this->assertEquals(array(), $factory->manager()->split('prq_parent')->getPrerequisites());
        } finally {
            foreach ($names as $n) {
                $redis->del('SPLITIO.split.' . $n);
            }
        }
    }
}
