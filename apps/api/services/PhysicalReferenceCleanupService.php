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
    private $probe;
    private $coordinator;

    public function __construct($locks = null, $registry = null, $reset = null, $probe = null)
    {
        $this->locks = $locks ?: new PublicationDestinationLock();
        $this->registry = $registry ?: new PublicationDestinationRegistry();
        $this->reset = $reset ?: new PublicationRemovalReset();
        $this->probe = $probe ?: new NullPublicationDestinationProbe();
        $this->coordinator = new PublicationRemovalCoordinator($this->registry, $this->reset);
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

        $attempt = 0;
        return Transactional::retrying(function () use ($offeringId, $ids, $actor, &$attempt) {
            $attempt++;
            $this->probe->checkpoint('attempt_started', $attempt);
            $matchingOfferings = $this->matchingOfferings($ids, false);
            if (!$this->eligibleOffering($matchingOfferings, $offeringId)) {
                return 0;
            }
            $this->probe->checkpoint('discovered', $attempt);
            $this->locks->lock(['offering_ids' => $matchingOfferings]);
            $this->probe->checkpoint('locked', $attempt);
            $matchingOfferings = $this->matchingOfferings($ids, true);
            if (!$this->eligibleOffering($matchingOfferings, $offeringId)) {
                return 0;
            }

            $referenceIds = $this->candidateReferences($offeringId, $ids);
            if (!$referenceIds) {
                return 0;
            }
            $protectedIds = $this->protectedReferences($referenceIds);
            $referenceIds = array_values(array_diff($referenceIds, $protectedIds));
            if (!$referenceIds) {
                return 0;
            }
            $params = [];
            $slots = SqlInList::placeholders($referenceIds, 'reference', $params);
            $destinationIds = Yii::$app->db->createCommand(
                'SELECT id FROM publication_destinations WHERE physical_reference_id IN (' . $slots . ') '
                . 'ORDER BY id FOR UPDATE',
                $params
            )->queryColumn();
            $this->coordinator->retireAndReset(
                $destinationIds, $actor, 'Could not retire physical publication destinations.'
            );
            return Yii::$app->db->createCommand()->delete(
                'physical_resource_references', ['reference_id' => $referenceIds]
            )->execute();
        });
    }

    private function matchingOfferings(array $ids, $forUpdate)
    {
        $params = [];
        $slots = SqlInList::placeholders($ids, 'folio', $params);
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

    private function candidateReferences($offeringId, array $ids)
    {
        $params = [];
        $slots = SqlInList::placeholders($ids, 'resource', $params);
        $params[':offering'] = (int)$offeringId;
        return Yii::$app->db->createCommand(
            'SELECT pr.reference_id FROM physical_resource_references pr '
            . 'WHERE pr.offering_id = :offering AND pr.identity_status = "verified" '
            . 'AND pr.external_resource_id NOT IN (' . $slots . ') '
            . 'ORDER BY pr.reference_id FOR UPDATE',
            $params
        )->queryColumn();
    }

    private function protectedReferences(array $referenceIds)
    {
        $protected = [];
        foreach ([
            ['published_destination_json', '$.physical_reference_id'],
            ['published_snapshot', '$.reference.reference_id'],
        ] as $path) {
            $params = [];
            $slots = SqlInList::placeholders(array_map('strval', $referenceIds), 'reference', $params);
            $rows = Yii::$app->db->createCommand(
                'SELECT JSON_UNQUOTE(JSON_EXTRACT(' . $path[0] . ', "' . $path[1] . '")) AS reference_id '
                . 'FROM submission_publication_state WHERE JSON_UNQUOTE(JSON_EXTRACT(' . $path[0] . ', "$.kind")) '
                . '= "physical" AND JSON_UNQUOTE(JSON_EXTRACT(' . $path[0] . ', "' . $path[1] . '")) '
                . 'IN (' . $slots . ') FOR UPDATE',
                $params
            )->queryAll();
            foreach ($rows as $row) {
                $protected[] = (int)$row['reference_id'];
            }
        }

        foreach (['submission_new_resources', 'submission_reuse_resources'] as $table) {
            $params = [];
            $slots = SqlInList::placeholders($referenceIds, 'reference', $params);
            $rows = Yii::$app->db->createCommand(
                'SELECT id, materialized_physical_reference_id FROM ' . $table
                . ' WHERE materialized_physical_reference_id IN (' . $slots . ') FOR UPDATE',
                $params
            )->queryAll();
            foreach ($rows as $row) {
                $protected[] = (int)$row['materialized_physical_reference_id'];
            }
        }
        return array_values(array_unique($protected));
    }

}
