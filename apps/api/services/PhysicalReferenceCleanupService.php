<?php

namespace app\services;

use Yii;
use yii\web\BadRequestHttpException;

/** Removes unprotected physical references and resets items published through their destinations. */
class PhysicalReferenceCleanupService
{
    private $locks;
    private $registry;
    private $reset;

    public function __construct($locks = null, $registry = null, $reset = null)
    {
        $this->locks = $locks ?: new PublicationDestinationLock();
        $this->registry = $registry ?: new PublicationDestinationRegistry();
        $this->reset = $reset ?: new PublicationRemovalReset();
    }

    public function cleanup($offeringId, array $folioResourceIds, array $actor)
    {
        $offeringId = filter_var($offeringId, FILTER_VALIDATE_INT);
        if ($offeringId === false || $offeringId < 1 || !$folioResourceIds) {
            return 0;
        }
        $ids = [];
        foreach ($folioResourceIds as $id) {
            if (!is_scalar($id) || trim((string)$id) === '') {
                throw new BadRequestHttpException('folio_resource_ids must contain non-empty identifiers.');
            }
            $ids[] = (string)$id;
        }
        $ids = array_values(array_unique($ids));
        if (!$ids) {
            return 0;
        }

        return Transactional::retrying(function () use ($offeringId, $ids, $actor) {
            $matchingOfferings = $this->matchingOfferings($ids, false);
            if (!$this->eligibleOffering($matchingOfferings, $offeringId)) {
                return 0;
            }
            $this->locks->lock(['offering_ids' => $matchingOfferings]);
            $matchingOfferings = $this->matchingOfferings($ids, true);
            if (!$this->eligibleOffering($matchingOfferings, $offeringId)) {
                return 0;
            }

            $referenceIds = $this->orphanedReferences($offeringId, $ids);
            if (!$referenceIds) {
                return 0;
            }
            list($slots, $params) = $this->inList($referenceIds, 'reference');
            $destinationIds = Yii::$app->db->createCommand(
                'SELECT id FROM publication_destinations WHERE physical_reference_id IN (' . $slots . ') '
                . 'ORDER BY id FOR UPDATE',
                $params
            )->queryColumn();
            $retired = $this->registry->retireMany($destinationIds);
            if (($retired['status'] ?? null) !== 200) {
                throw new \RuntimeException('Could not retire physical publication destinations.');
            }
            $this->reset->reset($retired['body']['items'], $actor);
            return Yii::$app->db->createCommand()->delete(
                'physical_resource_references', ['reference_id' => $referenceIds]
            )->execute();
        });
    }

    private function matchingOfferings(array $ids, $forUpdate)
    {
        list($slots, $params) = $this->inList($ids, 'folio');
        return Yii::$app->db->createCommand(
            'SELECT offering_id FROM physical_resource_references WHERE external_resource_id IN (' . $slots . ') '
            . 'ORDER BY offering_id' . ($forUpdate ? ' FOR UPDATE' : ''),
            $params
        )->queryColumn();
    }

    private function eligibleOffering(array $matchingOfferings, $offeringId)
    {
        if (!$matchingOfferings) {
            return false;
        }
        foreach ($matchingOfferings as $matchingOffering) {
            if ((int)$matchingOffering !== (int)$offeringId) {
                return false;
            }
        }
        return true;
    }

    private function orphanedReferences($offeringId, array $ids)
    {
        list($slots, $params) = $this->inList($ids, 'resource');
        $params[':offering'] = (int)$offeringId;
        $sql = 'SELECT pr.reference_id FROM physical_resource_references pr '
            . 'WHERE pr.offering_id = :offering AND pr.identity_status = "verified" '
            . 'AND pr.external_resource_id NOT IN (' . $slots . ') '
            . 'AND NOT EXISTS (SELECT 1 FROM submission_publication_state ps '
            . 'WHERE (JSON_UNQUOTE(JSON_EXTRACT(ps.published_destination_json, "$.kind")) = "physical" '
            . 'AND JSON_UNQUOTE(JSON_EXTRACT(ps.published_destination_json, "$.physical_reference_id")) '
            . '= CAST(pr.reference_id AS CHAR)) OR '
            . '(JSON_UNQUOTE(JSON_EXTRACT(ps.published_snapshot, "$.kind")) = "physical" '
            . 'AND JSON_UNQUOTE(JSON_EXTRACT(ps.published_snapshot, "$.reference.reference_id")) '
            . '= CAST(pr.reference_id AS CHAR))) '
            . 'AND NOT EXISTS (SELECT 1 FROM submission_new_resources n '
            . 'WHERE n.materialized_physical_reference_id = pr.reference_id) '
            . 'AND NOT EXISTS (SELECT 1 FROM submission_reuse_resources r '
            . 'WHERE r.materialized_physical_reference_id = pr.reference_id) '
            . 'ORDER BY pr.reference_id FOR UPDATE';
        return Yii::$app->db->createCommand($sql, $params)->queryColumn();
    }

    private function inList(array $values, $prefix)
    {
        $slots = [];
        $params = [];
        foreach (array_values($values) as $index => $value) {
            $slot = ':' . $prefix . $index;
            $slots[] = $slot;
            $params[$slot] = $value;
        }
        return [implode(', ', $slots), $params];
    }
}
