<?php

namespace app\controllers;

use Yii;
use yii\rest\ActiveController;
use yii\filters\auth\HttpBearerAuth;
use yii\filters\Cors;
use yii\web\NotFoundHttpException;
use yii\web\BadRequestHttpException;
use yii\web\ServerErrorHttpException;
use app\models\Courses;
use app\models\Resources;
use app\models\CourseResources;
use app\models\MaterialTypes;
use app\models\ResourceMetadata;
use app\models\CourseOfferings;
use app\models\ResourceLinks;
use app\services\SubmissionCourseScaffoldService;
use app\services\CourseOfferingLinkService;
use app\services\CourseResourceCreateService;
use app\services\CourseResourceRemovalService;
use app\components\Roles;
use app\filters\RoleAccessFilter;

class CourseController extends ActiveController
{
    public $modelClass = 'app\models\Courses';

    public function init()
    {
        parent::init();
        \Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;
    }

    /**
     * {@inheritdoc}
     */
    public function behaviors()
    {
        $behaviors = parent::behaviors();

        // JWT auth
        $behaviors['authenticator'] = [
            'class' => HttpBearerAuth::className(),
            'except' => ['options', 'exists', 'check-unique-id'],
            'optional' => ['search-resources', 'resources', 'get-resources', 'get-merged-resources'],
        ];

        // CORS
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
                'file-upload' => Roles::STAFF,
                'link-resource' => Roles::STAFF,
                'reuse-resource' => Roles::STAFF,
                'create-from-folio' => Roles::STAFF,
                'create-resource' => Roles::STAFF,
                'unlink-resource' => Roles::STAFF,
                'check-course-exists' => Roles::STAFF,
                'reactivate-course' => Roles::STAFF,
                'link-course-offering' => Roles::STAFF,
                'update-resource-order' => Roles::STAFF,
            ],
        ];

        return \app\components\CorsOriginPolicy::corsFirst($behaviors);
    }

    public function actionOptions() {
        Yii::info('OPTIONS request received'); // Log that the OPTIONS action is hit
        Yii::$app->response->headers->set('Allow', 'POST, GET, OPTIONS');
    }

    /**
     * Override the default index action provider if needed.
     */
    public function actions()
    {
        $actions = parent::actions();
        unset($actions['delete']);

        // Customize the data provider for the index action if you want to filter courses
        $actions['index']['prepareDataProvider'] = function () {
            $query = Courses::find();

            // Example custom filters
            if (Yii::$app->request->get('department')) {
                $query->andWhere(['department_name' => Yii::$app->request->get('department')]);
            }
            if (Yii::$app->request->get('term')) {
                $query->andWhere(['term_name' => Yii::$app->request->get('term')]);
            }
            if (Yii::$app->request->get('location')) {
                $query->andWhere(['location_name' => Yii::$app->request->get('location')]);
            }
            if (Yii::$app->request->get('search')) {
                $search = Yii::$app->request->get('search');
                $query->andWhere(['like', 'course_name', $search]);
            }

            return $query->all();
        };

        return $actions;
    }

    //OLD FUNCTIONS FOR COURSE CREATION, CHECKING, AND UPDATING

    // public function actionCheckCourseExists()
    // {
    //     $data = Yii::$app->request->post();
    
    //     if (!isset($data['course_number'], $data['department_id'], $data['course_name'], $data['term_id'])) {
    //         throw new BadRequestHttpException('Missing required fields.');
    //     }
    
    //     $course = Courses::findOne([
    //         'course_number' => $data['course_number'],
    //         'department_id' => $data['department_id'],
    //         'course_name' => $data['course_name'],
    //     ]);
    
    //     if ($course) {
    //         // Check if specific offering exists (current folio_course_id)
    //         $offeringExists = CourseOfferings::find()->where([
    //             'course_id' => $course->course_id,
    //             'term_id' => $data['term_id']
    //         ])->exists();

    //         $offeringId = CourseOfferings::find()->where([
    //             'course_id' => $course->course_id,
    //             'term_id' => $data['term_id']
    //         ])->one();

    //         $offerings = \app\models\CourseOfferings::find()
    //         ->where(['course_id' => $course->course_id])
    //         ->asArray()
    //         ->all();

    //         $latestOffering = CourseOfferings::find()
    //             ->where(['course_id' => $course->course_id])
    //             ->orderBy(['start_date' => SORT_DESC])
    //             ->one();
    
    //         return [
    //             'exists' => true,
    //             'course' => $course,
    //             'offeringExists' => $offeringExists,
    //             'latest_term_name' => $latestOffering ? $latestOffering->term_name : null,
    //             'current_offering_id' => $latestOffering ? $latestOffering->offering_id : null,  
    //             'offerings' => $offerings,
    //             'offeringId' => $offeringId ? $offeringId->offering_id : null
    //         ];
    //     } else {
    //         return [
    //             'exists' => false,
    //             'course' => null,
    //             'offeringExists' => false,
    //             'latestOffering' => null,
    //             'offerings' => null
    //         ];
    //     }
    // }

    // public function actionCreateFromFolio()
    // {
    //     $body = Yii::$app->request->post();

    //     // Expecting $body to include both "course" and "offering" keys.
    //     if (!isset($body['course']) || !isset($body['offering'])) {
    //         throw new \yii\web\BadRequestHttpException('Missing course or offering data.');
    //     }

    //     $courseData = $body['course'];
    //     $offeringData = $body['offering'];

    //     $transaction = Yii::$app->db->beginTransaction();
    //     try {
    //         // Check for existing permanent course
    //         $existingCourse = Courses::findOne([
    //             'course_number' => $body['course']['course_number'],
    //             'department_id' => $body['course']['department_id'],
    //             'course_name' => $body['course']['course_name'],
    //         ]);

    //         if (!$existingCourse) {
    //             // Create new permanent course
    //             $existingCourse = new Courses($courseData);
    //             if (!$existingCourse->save()) {
    //                 throw new ServerErrorHttpException('Course creation failed: ' . json_encode($existingCourse->errors));
    //             }
    //         }

    //     // Check if course offering already exists
    //         $existingOffering = \app\models\CourseOfferings::findOne([
    //             'folio_course_id' => $offeringData['folio_course_id']
    //         ]);

    //         if ($existingOffering) {
    //             // Return the existing offering instead of creating a new one
    //             $offering = $existingOffering;
    //         } else {
    //             // Create new course offering
    //             $offering = new \app\models\CourseOfferings();
    //             $offering->course_id = $existingCourse->course_id;
    //             $offering->folio_course_id = $offeringData['folio_course_id'];
    //             $offering->term_id = isset($offeringData['term_id']) ? $offeringData['term_id'] : '';
    //             $offering->term_name = isset($offeringData['term_name']) ? $offeringData['term_name'] : '';
    //             $offering->start_date = isset($offeringData['start_date']) 
    //             ? date('Y-m-d H:i:s', strtotime($offeringData['start_date'])) 
    //             : null;
            
    //             $offering->end_date = isset($offeringData['end_date']) 
    //             ? date('Y-m-d H:i:s', strtotime($offeringData['end_date'])) 
    //             : null;
            
    //             $offering->status = isset($offeringData['status']) ? $offeringData['status'] : 'active';

    //             if (!$offering->save()) {
    //                 throw new \yii\web\ServerErrorHttpException('Failed to create course offering: ' . json_encode($offering->getErrors()));
    //             }
    //         }

    //         $transaction->commit();

    //         return [
    //             'course' => $existingCourse,
    //             'offering' => $offering,
    //         ];
    //     } catch (\Exception $e) {
    //         $transaction->rollBack();
    //         throw $e;
    //     }
    // }

    // public function actionReactivateCourse()
    // {
    //     $data = Yii::$app->request->post();

    //     $course = Courses::findOne(['permanent_course_uuid' => $data["params"]['permanentCourseUUID']]);
    //     if (!$course) {
    //         throw new NotFoundHttpException('Course not found.');
    //     }

    //     $offeringData = $data["params"]['courseOfferings']["offering"];

    //     // Create new offering
    //     $offering = new \app\models\CourseOfferings();
    //     $offering->course_id = $course->course_id;
    //     $offering->folio_course_id = isset( $data["params"]['folioCourseId']) ?  $data["params"]['folioCourseId'] : '';
    //     $offering->term_id = isset($offeringData['term_id']) ? $offeringData['term_id'] : '';
    //     $offering->term_name = isset($offeringData['term_name']) ? $offeringData['term_name'] : '';
    //     $offering->start_date = isset($offeringData['start_date']) 
    //         ? date('Y-m-d H:i:s', strtotime($offeringData['start_date'])) 
    //         : null;
        
    //     $offering->end_date = isset($offeringData['end_date']) 
    //         ? date('Y-m-d H:i:s', strtotime($offeringData['end_date'])) 
    //         : null;
        
    //     $offering->status = isset($offeringData['status']) ? $offeringData['status'] : 'active';

    //     if (!$offering->save()) {
    //         throw new ServerErrorHttpException('Failed to create course offering.');
    //     }

    //     // Find the most recent previous offering for this course
    //     $previousOffering = \app\models\CourseOfferings::find()
    //         ->where(['course_id' => $course->course_id])
    //         ->andWhere(['<>', 'offering_id', $offering->offering_id])
    //         ->orderBy(['created_at' => SORT_DESC])
    //         ->one();

    //     if ($previousOffering) {
    //         // Get all resources from the previous offering
    //         $previousResources = (new \yii\db\Query())
    //             ->select('resource_id')
    //             ->from('course_resources')
    //             ->where(['offering_id' => $previousOffering->offering_id])
    //             ->all();

    //         // Create new course_resources entries for the new offering
    //         $connection = Yii::$app->db;
    //         $transaction = $connection->beginTransaction();
            
    //         try {
    //             foreach ($previousResources as $resource) {
    //                 $courseResource = new \app\models\CourseResources();
    //                 $courseResource->offering_id = $offering->offering_id;
    //                 $courseResource->resource_id = $resource['resource_id'];
                    
    //                 if (!$courseResource->save()) {
    //                     throw new \Exception('Failed to copy resource');
    //                 }
    //             }
                
    //             // Update visibility dates for the resources
    //             $resourceIds = array_column($previousResources, 'resource_id');
    //             if (!empty($resourceIds)) {
    //                 // Convert timestamps to DATE format for visibility columns
    //                 $startVisibility = $offering->start_date ? date('Y-m-d', strtotime($offering->start_date)) : null;
    //                 $endVisibility = $offering->end_date ? date('Y-m-d', strtotime($offering->end_date)) : null;
                    
    //                 Resources::updateAll(
    //                     [
    //                         'start_visibility' => $startVisibility,
    //                         'end_visibility' => $endVisibility
    //                     ],
    //                     ['resource_id' => $resourceIds]
    //                 );
    //             }
                
    //             $transaction->commit();
    //         } catch (\Exception $e) {
    //             $transaction->rollBack();
    //             throw new ServerErrorHttpException('Failed to copy resources: ' . $e->getMessage());
    //         }
    //     }

    //     return ['course' => $course, 'offering' => $offering];
    // }

    //NEW FUNCTIONS TO BULLET PROOF COURSE CHECKS, CREATION, AND REACTIVATION
    public function actionCheckCourseExists()
{
    $d = Yii::$app->request->post();

    if (empty($d['course_number'])) {
        throw new \yii\web\BadRequestHttpException('Missing course_number.');
    }
    if (empty($d['term_id'])) {
        throw new \yii\web\BadRequestHttpException('Missing term_id.');
    }

    $courseNumber  = trim((string)$d['course_number']);
    $termId        = (string)$d['term_id'];
    $locationId    = isset($d['location_id'])     ? trim((string)$d['location_id'])     : null;
    $departmentId  = isset($d['department_id'])   ? trim((string)$d['department_id'])   : null;
    $courseName    = isset($d['course_name'])     ? trim((string)$d['course_name'])     : null;
    $folioCourseId = isset($d['folio_course_id']) ? trim((string)$d['folio_course_id']) : null;
    $sectionName   = isset($d['section_name'])    ? trim((string)$d['section_name'])    : '';
    
    // 0) Short-circuit by folio_course_id - only if found
    // If not found, fall through to check by course_number (for new offerings of existing courses)
    if ($folioCourseId !== null && $folioCourseId !== '') {
        $byFolio = \app\models\CourseOfferings::find()
            ->select(array(
                'offering_id','course_id','term_id','term_name','folio_course_id',
                'status','start_date','end_date','created_at',
                // *** [CHANGE] include new columns:
                'offering_uuid','section_name'
            ))
            ->where(array('folio_course_id' => $folioCourseId))
            ->asArray()
            ->one();

        if ($byFolio) {
            if ($sectionName !== '' && (!isset($byFolio['section_name']) || (string)$byFolio['section_name'] !== $sectionName)) {
                \app\models\CourseOfferings::updateAll(
                    array('section_name' => $sectionName),
                    'offering_id = :oid',
                    array(':oid' => $byFolio['offering_id'])
                );
                $byFolio['section_name'] = $sectionName; // reflect in response
            }
            $course = \app\models\Courses::find()
                ->select(array(
                    'course_id','course_name','course_number',
                    'department_id','department_name',
                    'location_id','location_name',
                    'permanent_course_uuid','created_at'
                ))
                ->where(array('course_id' => $byFolio['course_id']))
                ->asArray()
                ->one();

            $latestStartDate = $byFolio['start_date'] ? date('c', strtotime($byFolio['start_date'])) : null;
            // Check both term_id AND section_name match
            $offeringForTerm = ((string)$byFolio['term_id'] === $termId && 
                                (string)$byFolio['section_name'] === $sectionName) ? $byFolio : null;

            if ($offeringForTerm && $sectionName !== '' &&
                (!isset($offeringForTerm['section_name']) || (string)$offeringForTerm['section_name'] !== $sectionName)) {
                \app\models\CourseOfferings::updateAll(
                    array('section_name' => $sectionName),
                    'offering_id = :oid',
                    array(':oid' => $offeringForTerm['offering_id'])
                );
                $offeringForTerm['section_name'] = $sectionName; // reflect in response
            }

            return array(
                'exists'                  => true,
                'course'                  => $course,                // FE builds course permalink from permanent_course_uuid
                'offerings'               => array($byFolio),        // has offering_uuid + section_name now
                'offeringExists'          => $offeringForTerm !== null,
                'offeringId'              => $offeringForTerm ? $offeringForTerm['offering_id'] : null,
                'current_offering_id'     => $offeringForTerm ? $offeringForTerm['offering_id'] : null,
                'latest_term_name'        => $offeringForTerm ? $offeringForTerm['term_name'] : null,
                'latestOfferingStartDate' => $offeringForTerm ? date('c', strtotime($offeringForTerm['start_date'])) : null,
            );
        }

        // folio_course_id not found - fall through to check by course_number
        // (This handles new offerings for existing courses)
    }

    // 1) Find candidate course by stable key
    $courseQuery = \app\models\Courses::find()
        ->select(array(
            'course_id','course_name','course_number',
            'department_id','department_name',
            'location_id','location_name',
            'permanent_course_uuid','created_at'
        ))
        ->where(array('course_number' => $courseNumber));
    if ($locationId) $courseQuery->andWhere(array('location_id' => $locationId));

    $courses = $courseQuery->orderBy(array('created_at' => SORT_ASC))->asArray()->all();
    if (!$courses) {
        return array(
            'exists'                  => false,
            'reason'                  => 'noCourseForNumber',
            'course'                  => null,
            'offeringExists'          => false,
            'offeringId'              => null,
            'current_offering_id'     => null,
            'latest_term_name'        => null,
            'latestOfferingStartDate' => null,
            'offerings'               => array(),
        );
    }

    if (count($courses) > 1) {
        if ($departmentId) {
            $filtered = array();
            foreach ($courses as $c) {
                if ((string)$c['department_id'] === $departmentId) $filtered[] = $c;
            }
            if (count($filtered) === 1) $courses = $filtered;
        }
        if (count($courses) > 1 && $courseName) {
            $exact = array();
            foreach ($courses as $c) {
                if ((string)$c['course_name'] === $courseName) $exact[] = $c;
            }
            if (count($exact) === 1) $courses = $exact;
        }
        if (count($courses) > 1) {
            return array(
                'exists'                  => false,
                'reason'                  => 'multipleCoursesForNumber',
                'course'                  => null,
                'offeringExists'          => false,
                'offeringId'              => null,
                'current_offering_id'     => null,
                'latest_term_name'        => null,
                'latestOfferingStartDate' => null,
                'offerings'               => array(),
            );
        }
    }

    // 2) Exactly one course
    $course = $courses[0];

    // Fetch offerings (now including offering_uuid + section_name)
    $offerings = \app\models\CourseOfferings::find()
        ->select(array(
            'offering_id','course_id','term_id','term_name','folio_course_id',
            'status','start_date','end_date','created_at',
            // *** [CHANGE] include new columns:
            'offering_uuid','section_name'
        ))
        ->where(array('course_id' => $course['course_id']))
        ->orderBy(array('start_date' => SORT_DESC, 'created_at' => SORT_DESC))
        ->asArray()
        ->all();

    // Offering for this specific term AND section?
    $offeringForTerm = null;
    foreach ($offerings as $o) {
        if ((string)$o['term_id'] === $termId && (string)$o['section_name'] === $sectionName) { 
            $offeringForTerm = $o; 
            break; 
        }
    }

    $latest = isset($offerings[0]) ? $offerings[0] : null;
    $latestStartDate = ($latest && !empty($latest['start_date'])) ? date('c', strtotime($latest['start_date'])) : null;

    return array(
        'exists'                  => true,
        'course'                  => $course,   // contains permanent_course_uuid
        'offerings'               => $offerings, // now includes offering_uuid + section_name
        'offeringExists'          => $offeringForTerm !== null,
        'offeringId'              => $offeringForTerm ? $offeringForTerm['offering_id'] : null,
        'current_offering_id'     => $offeringForTerm ? $offeringForTerm['offering_id'] : null,
        'latest_term_name'        => $latest ? $latest['term_name'] : null,
        'latestOfferingStartDate' => $latestStartDate,
    );
}
    
    /**
     * Compute offering status from start/end (UTC). Defaults to 'active' if dates are missing.
     * @param string|null $start 'Y-m-d H:i:s' or null
     * @param string|null $end   'Y-m-d H:i:s' or null
     * @return string 'active'|'inactive'
     */
    private function computeOfferingStatus($start, $end)
    {
        $now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        $s   = $start ? new \DateTimeImmutable($start, new \DateTimeZone('UTC')) : null;
        $e   = $end   ? new \DateTimeImmutable($end,   new \DateTimeZone('UTC')) : null;

        // If either bound missing, prefer 'active' so staff aren't blocked.
        if (!$s || !$e) return 'active';
        return ($now >= $s && $now <= $e) ? 'active' : 'inactive';
    }

    /** Convert ISO8601 (e.g. 2024-01-16T05:00:00.000Z) to 'Y-m-d H:i:s' (UTC). */
    private function isoToMysql($iso)
    {
        if (!$iso) return null;
        $dt = new \DateTimeImmutable($iso);
        return $dt->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    }

   public function actionCreateFromFolio()
    {
        $body = Yii::$app->request->post();
        if (empty($body['course']) || empty($body['offering'])) {
            throw new \yii\web\BadRequestHttpException('Missing course or offering data.');
        }

        $transaction = Yii::$app->db->beginTransaction();
        try {
            $result = (new CourseOfferingLinkService())->findOrCreate($body['course'], $body['offering']);
            $transaction->commit();
            $offering = $result['offering'];
            return [
                'course' => $result['course']->toArray(),
                'offering' => $offering->toArray(),
                'current_offering_id' => $offering->offering_id,
                'offering_id' => $offering->offering_id,
                'latestOfferingStartDate' => $offering->start_date ? date('c', strtotime($offering->start_date)) : null,
            ];
        } catch (\Throwable $exception) {
            if ($transaction->isActive) $transaction->rollBack();
            Yii::error($exception->getMessage(), __METHOD__);
            throw $exception;
        }
    }

   public function actionReactivateCourse()
    {
        $data = Yii::$app->request->post();
        if (empty($data['params'])) {
            throw new \yii\web\BadRequestHttpException('Missing params.');
        }
        $p = $data['params'];

        // 1) Identify course FIRST
        /** @var \app\models\Courses|null $course */
        $course = null;
        if (!empty($p['permanentCourseUUID'])) {
            $course = \app\models\Courses::findOne(['permanent_course_uuid' => (string)$p['permanentCourseUUID']]);
        } elseif (!empty($p['course_id'])) {
            $course = \app\models\Courses::findOne((int)$p['course_id']);
        }
        if (!$course) {
            throw new \yii\web\NotFoundHttpException('Course not found.');
        }

        // 2) Shim: accept course metadata at params.course OR params.courseOfferings.course
        $payloadCourse = null;
        if (!empty($p['course']) && is_array($p['course'])) {
            $payloadCourse = $p['course'];
        } elseif (!empty($p['courseOfferings']['course']) && is_array($p['courseOfferings']['course'])) {
            $payloadCourse = $p['courseOfferings']['course']; // fallback for current FE payload
        }

        // 3) Offering payload required
        if (empty($p['courseOfferings']['offering'])) {
            throw new \yii\web\BadRequestHttpException('Missing offering data.');
        }
        $o = $p['courseOfferings']['offering'];

        $folioCourseId = !empty($p['folioCourseId']) ? (string)$p['folioCourseId'] : '';

        // Normalize offering fields
        $termId   = isset($o['term_id'])   ? (string)$o['term_id']   : '';
        $termName = isset($o['term_name']) ? (string)$o['term_name'] : '';
        $section =  isset($o['section_name']) ? (string)$o['section_name'] : '';

        if ($termId === '') {
            throw new \yii\web\BadRequestHttpException('Missing offering term_id.');
        }

        $startMysql = !empty($o['start_date']) ? $this->isoToMysql($o['start_date']) : null;
        $endMysql   = !empty($o['end_date'])   ? $this->isoToMysql($o['end_date'])   : null;

        $tx = Yii::$app->db->beginTransaction();
        try {
            // 4) Refresh parent course descriptors (inside TX so rename is atomic with offering/resource copy)
            if ($payloadCourse) {
                $c = $payloadCourse;
                if (!empty($c['course_name']))     $course->course_name   = trim((string)$c['course_name']);
                if (!empty($c['department_id']))   $course->department_id = (string)$c['department_id'];
                if (array_key_exists('department_name', $c)) $course->department_name = (string)$c['department_name'];
                if (array_key_exists('location_id',   $c))   $course->location_id     = (string)$c['location_id'];
                if (array_key_exists('location_name', $c))   $course->location_name   = (string)$c['location_name'];
                if (!$course->save()) {
                    throw new \yii\web\ServerErrorHttpException('Course update failed: ' . json_encode($course->getErrors()));
                }
            }

            /* -------------------------
            CONFLICT GUARDS
            ------------------------- */

            // Guard A: folioCourseId already linked to a different course
            if ($folioCourseId !== '') {
                $existingByFolio = \app\models\CourseOfferings::findOne(['folio_course_id' => $folioCourseId]);
                if ($existingByFolio && (int)$existingByFolio->course_id !== (int)$course->course_id) {
                    throw new \yii\web\ConflictHttpException(sprintf(
                        'FOLIO course %s is already linked to course_id=%d. ' .
                        'Please correct the listing in FOLIO or use Reactivate on that course.',
                        $folioCourseId, $existingByFolio->course_id
                    ));
                }
            } else {
                $existingByFolio = null;
            }

            // Guard B: same (course,term) but different folio id
            $existingPair = \app\models\CourseOfferings::findOne([
                'course_id' => $course->course_id,
                'term_id'   => $termId,
                'section_name' => $section,
            ]);
            if ($existingPair && $existingPair->folio_course_id && $folioCourseId !== '' &&
                $existingPair->folio_course_id !== $folioCourseId) {
                throw new \yii\web\ConflictHttpException(sprintf(
                    'This course already has an offering for term_id=%s (folio=%s). ' .
                    'Incoming folio=%s does not match. Please verify in FOLIO.',
                    $termId, $existingPair->folio_course_id, $folioCourseId
                ));
            }

            /* -------------------------
            OFFERING: reuse or create
            ------------------------- */

            /** @var \app\models\CourseOfferings|null $offering */
            $offering = $existingByFolio ?: $existingPair;
            if (!$offering) {
                $offering = new \app\models\CourseOfferings();
                $offering->course_id = $course->course_id;
                $offering->term_id   = $termId;
                $offering->term_name = $termName;
                $offering->section_name = $section;
                if ($folioCourseId !== '') $offering->folio_course_id = $folioCourseId;
            } else {
                if ($folioCourseId !== '') $offering->folio_course_id = $folioCourseId; // no-op if same
                if ($termName !== '')      $offering->term_name       = $termName;
                $offering->section_name = $section; // normalize

            }

            if ($startMysql !== null) $offering->start_date = $startMysql;
            if ($endMysql   !== null) $offering->end_date   = $endMysql;

            $offering->status = $this->computeOfferingStatus($offering->start_date, $offering->end_date);

            if (!$offering->save()) {
                // Unique/race fallback
                $winner = \app\models\CourseOfferings::findOne(array(
                    'course_id'    => $course->course_id,
                    'term_id'      => $termId,
                    'section_name' => $section,
                ));
                if (!$winner && $folioCourseId !== '') {
                    $winner = \app\models\CourseOfferings::findOne(array('folio_course_id' => $folioCourseId));
                }

                if (!$winner) {
                    throw new \yii\web\ServerErrorHttpException('Failed to save offering: ' . json_encode($offering->getErrors()));
                }
                $offering = $winner;
            }

            /* ----------------------------------------------------
            COPY RESOURCES (conditional, term-aligned visibility)
            only from most recent offering not newer than target
            ---------------------------------------------------- */
            $targetStart = $offering->start_date;

            // 1) Try to find the most recent previous offering in the SAME section
            $query = \app\models\CourseOfferings::find()
                ->where(array('course_id' => $course->course_id))
                ->andWhere(array('<>', 'offering_id', $offering->offering_id))
                ->andWhere(array('section_name' => $section));

            if ($targetStart) {
                // copy-forward-only: only from offerings that start on/before target
                $query->andWhere(array('<=', 'start_date', $targetStart));
            }

            $prev = $query
                ->orderBy(array('start_date' => SORT_DESC, 'created_at' => SORT_DESC))
                ->one();

            // 2) If none found for same section, fallback to ANY previous offering
            if (!$prev) {
                $query2 = \app\models\CourseOfferings::find()
                    ->where(array('course_id' => $course->course_id))
                    ->andWhere(array('<>', 'offering_id', $offering->offering_id));

                if ($targetStart) {
                    $query2->andWhere(array('<=', 'start_date', $targetStart));
                }

                $prev = $query2
                    ->orderBy(array('start_date' => SORT_DESC, 'created_at' => SORT_DESC))
                    ->one();
            }

            if ($prev) {
                $startVis = $offering->start_date ? date('Y-m-d', strtotime($offering->start_date)) : null;
                $endVis   = $offering->end_date   ? date('Y-m-d', strtotime($offering->end_date))   : null;

                $sql = "
                    INSERT IGNORE INTO course_resources
                        (offering_id,
                        resource_id,
                        `order`,
                        start_visibility,
                        end_visibility,
                        use_resource_visibility,
                        primary_link_start_visibility,
                        primary_link_end_visibility,
                        use_primary_link_visibility)
                    SELECT
                        :newOfferingId,
                        cr.resource_id,
                        COALESCE(cr.`order`, 999),
                        CASE
                        WHEN (cr.use_resource_visibility = 1
                                OR cr.start_visibility IS NOT NULL
                                OR cr.end_visibility IS NOT NULL)
                        THEN :startVis ELSE NULL
                        END,
                        CASE
                        WHEN (cr.use_resource_visibility = 1
                                OR cr.start_visibility IS NOT NULL
                                OR cr.end_visibility IS NOT NULL)
                        THEN :endVis ELSE NULL
                        END,
                        CASE
                        WHEN (cr.use_resource_visibility = 1
                                OR cr.start_visibility IS NOT NULL
                                OR cr.end_visibility IS NOT NULL)
                        THEN 1 ELSE 0
                        END,
                        CASE
                        WHEN (cr.use_primary_link_visibility = 1
                                OR cr.primary_link_start_visibility IS NOT NULL
                                OR cr.primary_link_end_visibility IS NOT NULL)
                        THEN :startVis ELSE NULL
                        END,
                        CASE
                        WHEN (cr.use_primary_link_visibility = 1
                                OR cr.primary_link_start_visibility IS NOT NULL
                                OR cr.primary_link_end_visibility IS NOT NULL)
                        THEN :endVis ELSE NULL
                        END,
                        CASE
                        WHEN (cr.use_primary_link_visibility = 1
                                OR cr.primary_link_start_visibility IS NOT NULL
                                OR cr.primary_link_end_visibility IS NOT NULL)
                        THEN 1 ELSE 0
                        END
                    FROM course_resources cr
                    WHERE cr.offering_id = :prevOfferingId
                    AND NOT EXISTS (
                            SELECT 1 FROM course_resources x
                            WHERE x.offering_id = :newOfferingId AND x.resource_id = cr.resource_id
                    )
                ";
                Yii::$app->db->createCommand($sql, [
                    ':newOfferingId'  => $offering->offering_id,
                    ':prevOfferingId' => $prev->offering_id,
                    ':startVis'       => $startVis,
                    ':endVis'         => $endVis,
                ])->execute();
            }

            $tx->commit();

            return [
                'course'               => $course->toArray(),
                'offering'             => $offering->toArray(),
                'current_offering_id'  => $offering->offering_id,
                'offering_id'          => $offering->offering_id,
            ];

        } catch (\Throwable $e) {
            if ($tx->isActive) $tx->rollBack();
            Yii::error($e->getMessage(), __METHOD__);
            throw new \yii\web\ServerErrorHttpException('Reactivate failed: ' . $e->getMessage());
        }
    }

    //END NEW 

    /** Links a staff-selected FOLIO listing to a faculty submission. */
    public function actionLinkCourseOffering()
    {
        $body = Yii::$app->request->post();
        if (empty($body['submission_id'])) {
            throw new \yii\web\BadRequestHttpException('Missing submission_id.');
        }
        if (empty($body['selectedCourse']['courseListingId'])) {
            throw new \yii\web\BadRequestHttpException('Missing courseListingId in selectedCourse.');
        }

        $submission = \app\models\FacultySubmission::findOne((int)$body['submission_id']);
        if (!$submission) {
            throw new NotFoundHttpException('Faculty submission not found.');
        }
        $linkService = new CourseOfferingLinkService();
        try {
            $listing = $linkService->fetchListing(
                (string)$body['selectedCourse']['courseListingId'],
                $submission->course_code
            );
        } catch (\app\services\FolioListingLookupException $exception) {
            $result = $exception->getResult();
            Yii::$app->response->statusCode = $result['status'];
            return $result['body'];
        }
        $match = (new \app\services\SubmissionLinkMatchRule())->evaluate($submission->attributes, $listing);
        if ($match['match'] !== 'exact') {
            Yii::$app->response->statusCode = 409;
            return ['error_code' => 'not_exact_match', 'fields' => $match['fields']];
        }
        $transaction = Yii::$app->db->beginTransaction();
        try {
            $identity = Yii::$app->user->identity;
            $before = $this->submissionLinkSnapshot($submission);
            $result = $linkService->findOrCreateFromListing($listing);
            $submission->offering_id = $result['offering']->offering_id;
            $submission->folio_course_listing_id = $result['offering']->folio_course_id;
            $submission->link_state = 'linked';
            $submission->link_flag = null;
            $submission->linked_at = date('Y-m-d H:i:s');
            $submission->linked_by = $identity->username ?? (string)$identity->id;
            if (!$submission->save()) {
                throw new ServerErrorHttpException('Failed to update submission: ' . json_encode($submission->getErrors()));
            }

            $folderScaffold = (new SubmissionCourseScaffoldService())->ensureSubmissionCourseScaffold($submission);
            (new \app\services\WorkflowEventLog())->record(
                $submission->submission_id,
                null,
                [
                    'username' => $submission->linked_by,
                    'role' => $identity->role,
                ],
                'linked',
                null,
                $before,
                $this->submissionLinkSnapshot($submission)
            );
            $transaction->commit();

            return [
                'success' => true,
                'course' => $result['course']->toArray(),
                'offering' => $result['offering']->toArray(),
                'submission' => [
                    'submission_id' => $submission->submission_id,
                    'submission_uuid' => $submission->submission_uuid,
                    'offering_id' => $submission->offering_id,
                    'folio_course_listing_id' => $submission->folio_course_listing_id,
                ],
                'folder_scaffold' => $folderScaffold,
            ];
        } catch (\Throwable $exception) {
            if ($transaction->isActive) $transaction->rollBack();
            Yii::error($exception->getMessage(), __METHOD__);
            throw $exception;
        }
    }

    private function submissionLinkSnapshot($submission)
    {
        return [
            'link_state' => $submission->link_state,
            'link_flag' => $submission->link_flag,
            'offering_id' => $submission->offering_id,
            'folio_course_listing_id' => $submission->folio_course_listing_id,
            'linked_at' => $submission->linked_at,
            'linked_by' => $submission->linked_by,
        ];
    }

    // Stable url for public view of a course
    public function actionPublicView($uuid)
    {
        $course = Courses::findOne(['permanent_course_uuid' => $uuid]);
        if (!$course) {
            throw new NotFoundHttpException('Course not found.');
        }

        $currentOffering = CourseOfferings::find()
            ->where(['course_id' => $course->course_id])
            ->andWhere(['>=', 'end_date', date('Y-m-d')])
            ->orderBy(['start_date' => SORT_ASC])
            ->one();

        if (!$currentOffering) {
            throw new NotFoundHttpException('No active course offering found.');
        }

        $resources = Resources::find()
            ->innerJoin('course_resources cr', 'cr.resource_id = resources.resource_id')
            ->where(['cr.course_id' => $course->course_id])
            ->all();

        return [
            'course' => $course,
            'offering' => $currentOffering,
            'resources' => $resources,
        ];
    }

    public function actionUpdateResourceOrder()
    {
        $body = json_decode(Yii::$app->request->getRawBody(), true);

        // Validate payload
        if (!isset($body['courseId']) || !isset($body['resources'])) {
            throw new BadRequestHttpException('Missing courseId or resources data.');
        }

        $offeringId = $body['courseId'];
        $resources = $body['resources'];

        //It looks like the course offering is sent so we need to find the course id from the offering
        $courseId = CourseOfferings::findOne($offeringId)->course_id;

        // Ensure the course exists
        $course = Courses::findOne($courseId);
        if (!$course) {
            throw new NotFoundHttpException('Course not found.');
        }

        // Loop through each resource and update its order
        foreach ($resources as $resourceData) {
            $courseResourceId = $resourceData['course_resource_id'] ?? null;
            $order = $resourceData['order'] ?? null;

            if (!$courseResourceId || $order === null) {
                continue; // Skip invalid entries
            }

            $courseResource = CourseResources::findOne(['course_resource_id' => $courseResourceId]);
            if ($courseResource) {
                $courseResource->order = $order;
                if (!$courseResource->save()) {
                    throw new ServerErrorHttpException('Failed to update order for course resource: ' . $courseResourceId);
                }
            }
        }

        return ['success' => true];
    }


    public function actionExists()
    {
        $folioCourseId = Yii::$app->request->get('folioCourseId');
        if (!$folioCourseId) {
            throw new \yii\web\BadRequestHttpException('Missing folioCourseId.');
        }
    
        $courseOffering = CourseOfferings::findOne(['folio_course_id' => $folioCourseId]);
        if($courseOffering){
            $course = Courses::findOne(['course_id' => $courseOffering->course_id]);
            if ($course) {
                // Find all offerings for this course. You might want to filter on active offerings.
                $offerings = \app\models\CourseOfferings::find()
                    ->where(['course_id' => $course->course_id])
                    ->asArray()
                    ->all();
                
                return [
                    'exists' => true,
                    'course' => $course,
                    'offerings' => $offerings,
                ];
            }
        }
        return ['exists' => false];
    }

    public function actionCheckUniqueId()
    {
        $uuid = (string)Yii::$app->request->get('uuid', '');
        if ($uuid === '') {
            // Keep the contract small and predictable
            return ['exists' => false, 'folio_course_id' => null];
        }

        $section = (string)Yii::$app->request->get('section', '');
        if ($section === '' && Yii::$app->request->get('section_name', '') !== '') {
            $section = (string)Yii::$app->request->get('section_name', '');
        }

        /** @var \app\models\Courses|null $course */
        $course = \app\models\Courses::findOne(['permanent_course_uuid' => $uuid]);
        if (!$course) {
            return ['exists' => false, 'folio_course_id' => null];
        }

        $now   = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        $nowSql = $now->format('Y-m-d H:i:s');

        // Helper to build a query with optional section filter
        $q = \app\models\CourseOfferings::find()->where(array('course_id' => $course->course_id));
        // We’ll reuse this pattern below for each bucket (active / upcoming / past)

        // -------- 1) Prefer currently active term (optionally in this section) --------
        $activeQ = \app\models\CourseOfferings::find()
            ->where(array('course_id' => $course->course_id))
            ->andWhere(array('<=', 'start_date', $nowSql))
            ->andWhere(array('>=', 'end_date',   $nowSql));

        // *** [CHANGE] prefer a specific section if requested
        if ($section !== '') {
            $activeQ->andWhere(array('section_name' => $section));
        }

        // 1) Prefer currently active term
        $active = $activeQ
            ->orderBy(['start_date' => SORT_DESC, 'created_at' => SORT_DESC])
            ->one();

        // 2) Else the soonest upcoming
        $upcoming = null;
        if (!$active) {
            $upcomingQ = \app\models\CourseOfferings::find()
                ->where(array('course_id' => $course->course_id))
                ->andWhere(array('>', 'start_date', $nowSql));

            // *** [CHANGE]
            if ($section !== '') {
                $upcomingQ->andWhere(array('section_name' => $section));
            }
            // *** [CHANGE-END]

            $upcoming = $upcomingQ->orderBy(array('start_date' => SORT_ASC, 'created_at' => SORT_ASC))->one();
        }

        // 3) Else the most recent past
        $recentPast = null;
        if (!$active && !$upcoming) {
            $recentQ = \app\models\CourseOfferings::find()
                ->where(array('course_id' => $course->course_id))
                ->andWhere(array('<', 'start_date', $nowSql));

            // *** [CHANGE]
            if ($section !== '') {
                $recentQ->andWhere(array('section_name' => $section));
            }
            // *** [CHANGE-END]

            $recentPast = $recentQ->orderBy(array('start_date' => SORT_DESC, 'created_at' => SORT_DESC))->one();
        }

        $chosen = $active ? $active : ($upcoming ? $upcoming : $recentPast);
        if (!$chosen && $section !== '') {
            // Re-run your original logic WITHOUT section filter
            $activeAny = \app\models\CourseOfferings::find()
                ->where(array('course_id' => $course->course_id))
                ->andWhere(array('<=', 'start_date', $nowSql))
                ->andWhere(array('>=', 'end_date',   $nowSql))
                ->orderBy(array('start_date' => SORT_DESC, 'created_at' => SORT_DESC))
                ->one();

            $upcomingAny = null;
            if (!$activeAny) {
                $upcomingAny = \app\models\CourseOfferings::find()
                    ->where(array('course_id' => $course->course_id))
                    ->andWhere(array('>', 'start_date', $nowSql))
                    ->orderBy(array('start_date' => SORT_ASC, 'created_at' => SORT_ASC))
                    ->one();
            }

            $recentAny = null;
            if (!$activeAny && !$upcomingAny) {
                $recentAny = \app\models\CourseOfferings::find()
                    ->where(array('course_id' => $course->course_id))
                    ->andWhere(array('<', 'start_date', $nowSql))
                    ->orderBy(array('start_date' => SORT_DESC, 'created_at' => SORT_DESC))
                    ->one();
            }

            $chosen = $activeAny ? $activeAny : ($upcomingAny ? $upcomingAny : $recentAny);
        }

        if (!$chosen || empty($chosen->folio_course_id)) {
            return ['exists' => false, 'folio_course_id' => null];
        }

        return ['exists' => true, 'folio_course_id' => $chosen->folio_course_id];
    }

    public function actionResolveOffering()
    {
        $uuid = (string)Yii::$app->request->get('offering_uuid', '');
        if ($uuid === '') {
            return array('exists' => false, 'folio_course_id' => null);
        }

        $o = \app\models\CourseOfferings::find()
            ->select(array('offering_id','course_id','folio_course_id'))
            ->where(array('offering_uuid' => $uuid))
            ->asArray()
            ->one();

        if (!$o || empty($o['folio_course_id'])) {
            return array('exists' => false, 'folio_course_id' => null);
        }

        return array(
            'exists'          => true,
            'folio_course_id' => $o['folio_course_id'],
            'offering_id'     => $o['offering_id'],
            'course_id'       => $o['course_id'],
        );
    }


    public function actionResources($offeringId)
    {
        Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;
        return (new \app\services\PublicCourseResourcesReader())->resources(
            $offeringId,
            Yii::$app->user->identity
        );
    }

    public function actionMaterialTypeFields($materialTypeId)
    {
        return MaterialTypeFields::find()
            ->where(['material_type_id' => $materialTypeId])
            ->orderBy(['sort_order' => SORT_ASC])
            ->asArray()
            ->all();
    }

    public function actionGetResources()
    {
        Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;
        return (new \app\services\PublicCourseResourcesReader())->getResources(
            Yii::$app->request->get('courseListingId'),
            Yii::$app->user->identity
        );
    }

    public function actionGetMergedResources($courseListingId)
    {
        Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;
        return (new \app\services\PublicCourseResourcesReader())->getMergedResources(
            $courseListingId,
            Yii::$app->user->identity
        );
    }

    public function actionCreateResource()
    {
        $request = Yii::$app->request;
        return (new CourseResourceCreateService())->create(
            $request->post('courseId'),
            $request->post('folioData'),
            json_decode($request->getRawBody(), true)
        );
    }


    /**
     * 5) POST /course/link-resource?courseId=X&resourceId=Y
     *    Already exists in your code as actionLinkResource()—unchanged for clarity
     */
    public function actionLinkResource()
    {
        $body = Yii::$app->request->getRawBody();
        $body = json_decode($body, true);
        $courseId = $body['courseId'] ?? null;
        $resourceId = $body['resourceId'] ?? null;
        $course = Courses::findOne($courseId);
        if (!$course) {
            throw new NotFoundHttpException('Course not found.');
        }

        $resource = Resources::findOne($resourceId);
        if (!$resource) {
            throw new NotFoundHttpException('Resource not found.');
        }

        // Check if the resource is already linked
        $existingLink = CourseResources::find()
            ->where(['course_id' => $courseId, 'resource_id' => $resourceId])
            ->exists();

        if ($existingLink) {
            throw new BadRequestHttpException('Resource is already linked to the course.');
        }

        $courseResource = new CourseResources();
        $courseResource->course_id = $courseId;
        $courseResource->resource_id = $resourceId;

        if ($courseResource->save()) {
            return [
                'success' => true,
                'message' => 'Resource linked to course successfully.',
            ];
        } else {
            throw new ServerErrorHttpException('Failed to link resource to course.');
        }
    }

    public function actionUnlinkResource()
    {
        $identity = Yii::$app->user->identity;
        return Yii::$container->get(CourseResourceRemovalService::class)->unlink(
            Yii::$app->request->post('courseResourceId'), [
                'username' => (string)($identity->username ?? $identity->id ?? ''),
                'role' => (string)($identity->role ?? 'staff'),
            ]
        );
    }

    public function actionDelete($id)
    {
        if (!Yii::$container->get(CourseResourceRemovalService::class)->deleteCourse($id)) {
            Yii::$app->response->statusCode = 409;
            return ['error_code' => 'items_published'];
        }
        Yii::$app->response->statusCode = 204;
        return null;
    }

    /**
     * 6) GET /course/search-resources?search=...
     *    For reusing existing resources. Simple example searching by title.
     */
    public function actionSearchResources()
    {
        $searchTerm = Yii::$app->request->get('search');
        if (!$searchTerm) {
            $all = \app\services\PublicResourceFields::serializeMany(Resources::find()->limit(100)->all(), Yii::$app->user->identity);
            return ['resources' => $all];
        }

        // Case-insensitive search using LOWER()
        $query = Resources::find()
            ->where(['like', 'LOWER(name)', strtolower($searchTerm)])
            ->limit(100); // limit to avoid huge results

        $resources = \app\services\PublicResourceFields::serializeMany($query->all(), Yii::$app->user->identity);
        return ['resources' => $resources];
    }
}
