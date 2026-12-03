<?php
namespace SplitIO\Grammar\Condition\Matcher;

use SplitIO\Grammar\Condition\Partition\TreatmentEnum;
use SplitIO\Sdk\Evaluator;

/**
 * Validates the prerequisites of a feature flag. It is not part of the targeting
 * rules conditions; it's used by the Evaluator before evaluating them.
 */
class PrerequisitesMatcher
{
    /**
     * @var array list of array('n' => flagName, 'ts' => array of treatments)
     */
    private $prerequisites;

    public function __construct($prerequisites)
    {
        $this->prerequisites = is_array($prerequisites) ? $prerequisites : array();
    }

    /**
     * @param string $key
     * @param string|null $bucketingKey
     * @param array|null $attributes
     * @param Evaluator $evaluator
     * @return bool true if all the prerequisites are met
     */
    public function match($key, $bucketingKey, $attributes, $evaluator)
    {
        foreach ($this->prerequisites as $prerequisite) {
            $treatments = isset($prerequisite['ts']) && is_array($prerequisite['ts']) ? $prerequisite['ts'] : array();
            if (!isset($prerequisite['n'])) {
                return false;
            }
            $result = $evaluator->evaluateFeature($key, $bucketingKey, $prerequisite['n'], $attributes);
            // 'control' (flag not found, circular prerequisites, ...) never satisfies a prerequisite
            $treatment = $result['treatment'];
            if ($treatment === TreatmentEnum::CONTROL || !in_array($treatment, $treatments, true)) {
                return false;
            }
        }
        return true;
    }
}
