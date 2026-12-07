<?php

namespace app\controllers;

use Yii;
use app\components\Roles;
use app\components\CorsOriginPolicy;
use app\filters\RoleAccessFilter;
use app\models\CourseOfferings;
use app\models\PhysicalResourceReferences;
use app\services\PhysicalResourceReferenceMutationService;
use app\services\PhysicalReferenceCleanupService;
use app\services\PublicResourceFields;
use app\services\PublicationDestinationLock;
use yii\filters\Cors;
use yii\filters\auth\HttpBearerAuth;
use yii\rest\Controller;
use yii\web\BadRequestHttpException;
use yii\web\NotFoundHttpException;
use yii\web\Response;
use yii\web\ServerErrorHttpException;

class PhysicalResourceController extends Controller
{
    private $referenceFields = [
        'reference_id', 'external_resource_id', 'resource_type', 'display_name', 'offering_id',
        'folder_id', 'order', 'created_at', 'updated_at',
    ];

    public function behaviors()
    {
        $behaviors = parent::behaviors();
        $behaviors['authenticator'] = [
            'class' => HttpBearerAuth::class,
            'except' => ['options', 'get-references'],
        ];
        $behaviors['corsFilter'] = [
            'class' => Cors::class,
            'cors' => [
                'Origin' => CorsOriginPolicy::allowedOrigins(),
                'Access-Control-Request-Method' => ['GET', 'POST', 'PUT', 'PATCH', 'DELETE', 'OPTIONS'],
                'Access-Control-Allow-Credentials' => true,
                'Access-Control-Max-Age' => 3600,
                'Access-Control-Allow-Headers' => ['Content-Type', 'Authorization', 'X-Requested-With'],
            ],
        ];
        $behaviors['roleAccess'] = [
            'class' => RoleAccessFilter::class,
            'rules' => [
                'create-or-update-reference' => Roles::STAFF,
                'update-resource-order' => Roles::STAFF,
                'cleanup-references' => Roles::STAFF,
                'get-by-external-id' => Roles::STAFF,
            ],
        ];
        return CorsOriginPolicy::corsFirst($behaviors);
    }

    public function actionOptions()
    {
        Yii::info('OPTIONS request received for PhysicalResourceController');
        Yii::$app->response->headers->set('Allow', 'POST, GET, OPTIONS');
    }

    public function actionCreateOrUpdateReference()
    {
        $data = Yii::$app->request->post();
        if (!isset($data['external_resource_id'], $data['offering_id'])
            || !is_scalar($data['external_resource_id'])
            || trim((string)$data['external_resource_id']) === ''
        ) {
            throw new BadRequestHttpException('external_resource_id and offering_id are required.');
        }

        $data['external_resource_id'] = trim((string)$data['external_resource_id']);
        $offeringId = PublicationDestinationLock::positiveId($data['offering_id']);
        if ($offeringId !== null) {
            $data['offering_id'] = $offeringId;
        }
        $mutations = new PhysicalResourceReferenceMutationService();
        $updated = $offeringId === null ? null : $mutations->updateExisting(
            $data['external_resource_id'],
            $offeringId,
            $data
        );
        if ($updated !== null) {
            if ($updated['errors']) {
                Yii::$app->response->statusCode = 400;
                return ['errors' => $updated['errors']];
            }
            return $this->staffReference($updated['reference']);
        }
        $reference = new PhysicalResourceReferences();
        $mutations->setMetadata($reference, $data);
        $mutations->setIdentityForExternalId($reference, $data['external_resource_id']);

        if ($reference->save()) {
            return $this->staffReference($reference);
        }
        Yii::$app->response->statusCode = 400;
        return ['errors' => $reference->errors];
    }

    public function actionGetReferences($offering_id)
    {
        $references = PhysicalResourceReferences::find()
            ->where(['offering_id' => $offering_id])
            ->orderBy('order ASC')
            ->all();
        return array_map([$this, 'publicReference'], $references);
    }

    public function actionUpdateResourceOrder()
    {
        $body = json_decode(Yii::$app->request->getRawBody(), true);
        if (!is_array($body)) {
            $body = Yii::$app->request->post();
        }
        if (!isset($body['offering_id'], $body['resources']) || !is_array($body['resources'])) {
            throw new BadRequestHttpException('Missing offering_id or resources data.');
        }

        $offeringId = PublicationDestinationLock::positiveId($body['offering_id']);
        if ($offeringId === null || !CourseOfferings::findOne($offeringId)) {
            throw new NotFoundHttpException('Course offering not found.');
        }
        $resources = [];
        foreach ($body['resources'] as $resourceData) {
            if (!is_array($resourceData) || !isset($resourceData['external_resource_id'], $resourceData['order'])
                || !is_scalar($resourceData['external_resource_id'])
                || trim((string)$resourceData['external_resource_id']) === ''
            ) {
                continue;
            }
            $resourceData['external_resource_id'] = trim((string)$resourceData['external_resource_id']);
            $resources[] = $resourceData;
        }

        $mutations = new PhysicalResourceReferenceMutationService();
        $processed = array_fill_keys($mutations->reorderExisting($offeringId, $resources), true);
        foreach ($resources as $resourceData) {
            $externalId = $resourceData['external_resource_id'];
            if (isset($processed[$externalId])) {
                continue;
            }

            $updated = $mutations->updateExisting($externalId, $offeringId, [
                'order' => $resourceData['order'],
            ], false);
            if ($updated !== null) {
                if ($updated['errors']) {
                    throw new ServerErrorHttpException('Failed to update resource order.');
                }
                continue;
            }

            $reference = new PhysicalResourceReferences([
                'external_resource_id' => $externalId,
                'offering_id' => $offeringId,
                'display_name' => $resourceData['display_name'] ?? '',
            ]);
            $mutations->setIdentityForExternalId($reference, $externalId);
            $reference->order = $resourceData['order'];
            if (!$reference->save()) {
                Yii::error('Failed to save physical resource reference: ' . json_encode($reference->errors));
                throw new ServerErrorHttpException('Failed to update resource order.');
            }
        }
        return ['success' => true];
    }

    public function actionCleanupReferences()
    {
        Yii::$app->response->format = Response::FORMAT_JSON;
        $data = json_decode(Yii::$app->request->getRawBody(), true);
        if (!is_array($data) || !array_key_exists('offering_id', $data)
            || !array_key_exists('folio_resource_ids', $data)
        ) {
            throw new BadRequestHttpException('Missing required parameters: offering_id and folio_resource_ids');
        }
        if (!is_array($data['folio_resource_ids'])) {
            throw new BadRequestHttpException('folio_resource_ids must be an array');
        }

        try {
            $deletedCount = Yii::$container->get(PhysicalReferenceCleanupService::class)->cleanup(
                $data['offering_id'], $data['folio_resource_ids'],
                SubmissionWorkflowController::claimActor(Yii::$app->user->identity)
            );
            return [
                'success' => true,
                'message' => "Cleaned up {$deletedCount} orphaned physical resource references",
                'deleted_count' => $deletedCount,
            ];
        } catch (BadRequestHttpException $exception) {
            throw $exception;
        } catch (\Throwable $exception) {
            Yii::error('Failed to cleanup physical resource references: ' . $exception->getMessage());
            throw new ServerErrorHttpException('Failed to cleanup physical resource references');
        }
    }

    public function actionGetByExternalId($external_id, $offering_id = null)
    {
        $query = PhysicalResourceReferences::find()->where(['external_resource_id' => $external_id]);
        if ($offering_id !== null) {
            $query->andWhere(['offering_id' => $offering_id]);
        }
        $reference = $query->one();
        if ($reference) {
            return $this->staffReference($reference);
        }
        if ($offering_id !== null) {
            $matches = PhysicalResourceReferences::find()
                ->where([
                    'folio_instance_id' => $external_id,
                    'offering_id' => $offering_id,
                    'identity_status' => 'verified',
                ])
                ->limit(2)
                ->all();
            if (count($matches) === 1) {
                return $this->staffReference($matches[0]);
            }
        }
        throw new NotFoundHttpException('Physical resource reference not found.');
    }

    private function staffReference(PhysicalResourceReferences $reference)
    {
        return array_intersect_key(
            $reference->getAttributes(),
            array_flip(array_merge($this->referenceFields, [
                'folio_instance_id', 'legacy_identifier', 'legacy_identifier_type', 'identity_status',
            ]))
        );
    }

    private function publicReference(PhysicalResourceReferences $reference)
    {
        return PublicResourceFields::serializePhysical($reference->getAttributes());
    }

}
