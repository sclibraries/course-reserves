<?php

/** Removes course offerings and copied pairs created by copy-forward worker cases. */
class Api116B3c1b2CopyForwardFixtureCleanup
{
    public static function clean($db, $supervisor, array $extraOfferingIds, array $newTargetKeys, array $copiedPairs)
    {
        if ($supervisor !== null) {
            $supervisor->stopAll();
        }
        $targetIds = [];
        foreach ($newTargetKeys as $target) {
            $id = $db->createCommand(
                'SELECT offering_id FROM course_offerings WHERE course_id = :course_id AND term_id = :term_id',
                [':course_id' => $target['course_id'], ':term_id' => $target['term_id']]
            )->queryScalar();
            if ($id !== false && $id !== null) {
                $targetIds[] = (int)$id;
            }
        }
        foreach ($copiedPairs as $pair) {
            $db->createCommand()->delete('course_resources', [
                'offering_id' => $pair['offering_id'],
                'resource_id' => $pair['resource_id'],
            ])->execute();
        }
        $offeringIds = array_values(array_unique(array_merge($extraOfferingIds, $targetIds)));
        if ($offeringIds) {
            $db->createCommand()->delete('course_resources', ['offering_id' => $offeringIds])->execute();
            $db->createCommand()->delete('course_offerings', ['offering_id' => $offeringIds])->execute();
        }
    }
}
