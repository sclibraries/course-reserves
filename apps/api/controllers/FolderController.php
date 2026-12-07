<?php

namespace app\controllers;

use app\components\Roles;
use app\filters\RoleAccessFilter;
use app\services\SnapshotFieldChangeService;
use Yii;
use yii\rest\ActiveController;
use yii\filters\auth\HttpBearerAuth;
use yii\filters\Cors;

class FolderController extends ActiveController
{
    public $modelClass = 'app\models\Folder';

    public function behaviors()
    {
        $behaviors = parent::behaviors();

        // JWT/Bearer authentication
        $behaviors['authenticator'] = [
            'class' => HttpBearerAuth::class,
            // Allow OPTIONS requests for CORS pre-flight
            'except' => ['options'],
        ];

        // CORS filter
        $behaviors['corsFilter'] = [
            'class' => Cors::class,
            'cors' => [
                'Origin' => \app\components\CorsOriginPolicy::allowedOrigins(),
                'Access-Control-Request-Method' => ['GET', 'POST', 'PUT', 'PATCH', 'DELETE', 'OPTIONS'],
                'Access-Control-Allow-Credentials' => true,
                'Access-Control-Max-Age' => 3600,
                'Access-Control-Allow-Headers' => ['Content-Type', 'Authorization', 'X-Requested-With'],
                'Access-Control-Expose-Headers' => [],
            ],
        ];

        $behaviors['roleAccess'] = [
            'class' => RoleAccessFilter::class,
            'rules' => [
                'create' => Roles::STAFF,
                'update' => Roles::STAFF,
                'delete' => Roles::STAFF,
            ],
        ];

        return \app\components\CorsOriginPolicy::corsFirst($behaviors);
    }

    public function actions()
    {
        $actions = parent::actions();
        unset($actions['update'], $actions['delete']);
        
        // Disable pagination to return all folders
        $actions['index']['prepareDataProvider'] = function () {
            return new \yii\data\ActiveDataProvider([
                'query' => $this->modelClass::find(),
                'pagination' => false,
            ]);
        };
        
        return $actions;
    }

    public function actionUpdate($id)
    {
        return (new SnapshotFieldChangeService())->updateFolder(
            $id,
            function () {
                return Yii::$app->getRequest()->getBodyParams();
            },
            $this->updateScenario
        );
    }

    public function actionDelete($id)
    {
        (new SnapshotFieldChangeService())->deleteFolder($id);
        Yii::$app->getResponse()->setStatusCode(204);
    }
    
    public function actionOptions() {
        // Provide OPTIONS response for CORS preflight
        \Yii::$app->response->headers->set('Allow', 'GET, POST, PUT, PATCH, DELETE, OPTIONS');
    }
}
