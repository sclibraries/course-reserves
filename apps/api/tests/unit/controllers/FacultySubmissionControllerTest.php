<?php

namespace tests\unit\controllers;

use app\controllers\FacultySubmissionController;
use yii\web\ConflictHttpException;
use yii\web\BadRequestHttpException;
use yii\web\ForbiddenHttpException;

class FacultySubmissionControllerTest extends \Codeception\Test\Unit
{
    public function testMaterialTypesActionUsesExistingMaterialTypesModel()
    {
        $source = file_get_contents(codecept_root_dir('controllers/FacultySubmissionController.php'));

        $this->assertStringContainsString('use app\\models\\MaterialTypes;', $source);
        $this->assertStringContainsString('MaterialTypes::find()', $source);
        $this->assertStringNotContainsString('MaterialType::find()', $source);
    }

    public function testStaffLockContextRequiresStaffOrAdminUserId()
    {
        $controller = new FacultySubmissionController('faculty-submission', \Yii::$app);

        $this->expectException(ForbiddenHttpException::class);

        $this->invokeMethod($controller, 'getStaffLockContext', [
            ['role' => 'staff'],
        ]);
    }

    public function testSubmissionLockConflictRaisesConflict()
    {
        $controller = new FacultySubmissionController('faculty-submission', \Yii::$app);
        $submission = new class {
            public function isLocked()
            {
                return true;
            }
        };

        $this->expectException(ConflictHttpException::class);

        $this->invokeMethod($controller, 'assertSubmissionCanBeLocked', [$submission]);
    }

    public function testSubmissionUnlockConflictRaisesConflict()
    {
        $controller = new FacultySubmissionController('faculty-submission', \Yii::$app);
        $submission = new class {
            public function isLocked()
            {
                return false;
            }
        };

        $this->expectException(ConflictHttpException::class);

        $this->invokeMethod($controller, 'assertSubmissionCanBeUnlocked', [$submission]);
    }

    public function testCompleteSubmissionValidationRejectsMissingCourseFields()
    {
        $controller = new FacultySubmissionController('faculty-submission', \Yii::$app);

        $this->expectException(BadRequestHttpException::class);

        $this->invokeMethod($controller, 'validateCompleteSubmissionPayload', [
            [
                'courseCode' => 'ENG 101',
                'courseTitle' => '',
                'term' => '2026SP',
            ],
            [],
        ]);
    }

    public function testCompleteSubmissionValidationRejectsResourceWithoutTitle()
    {
        $controller = new FacultySubmissionController('faculty-submission', \Yii::$app);

        $this->expectException(BadRequestHttpException::class);

        $this->invokeMethod($controller, 'validateCompleteSubmissionPayload', [
            $this->validCourseInfo(),
            [
                [
                    'resource_data' => [
                        'materialType' => 'book',
                    ],
                ],
            ],
        ]);
    }

    public function testCompleteSubmissionValidationRejectsInvalidResourceUrl()
    {
        $controller = new FacultySubmissionController('faculty-submission', \Yii::$app);

        $this->expectException(BadRequestHttpException::class);

        $this->invokeMethod($controller, 'validateCompleteSubmissionPayload', [
            $this->validCourseInfo(),
            [
                [
                    'resource_data' => [
                        'title' => 'Example article',
                        'materialType' => 'article',
                        'url' => 'not a url',
                    ],
                ],
            ],
        ]);
    }

    public function testCompleteSubmissionValidationAllowsValidCourseAndResources()
    {
        $controller = new FacultySubmissionController('faculty-submission', \Yii::$app);

        $this->assertNull($this->invokeMethod($controller, 'validateCompleteSubmissionPayload', [
            $this->validCourseInfo(),
            [
                [
                    'resource_data' => [
                        'title' => 'Example article',
                        'materialType' => 'article',
                        'url' => 'https://example.test/article',
                        'doi' => '10.1000/example',
                    ],
                ],
            ],
        ]));
    }

    private function validCourseInfo()
    {
        return [
            'courseCode' => 'ENG 101',
            'courseTitle' => 'Intro to Literature',
            'term' => '2026SP',
        ];
    }

    private function invokeMethod($object, $methodName, array $arguments = [])
    {
        $reflection = new \ReflectionMethod($object, $methodName);
        $reflection->setAccessible(true);

        return $reflection->invokeArgs($object, $arguments);
    }
}
