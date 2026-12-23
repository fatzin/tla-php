<?php

namespace app\controllers;

use app\models\User;
use Yii;
use yii\db\IntegrityException;
use yii\web\Controller;

class RegistrationController extends Controller
{
    public $enableCsrfValidation = false;

    public function actionRegister()
    {
        $user = new User(['scenario' => User::SCENARIO_REGISTER]);
        $user->load(Yii::$app->request->post(), '');
        if (!$user->save()) {
            Yii::$app->response->statusCode = 422;
            return ['errors' => $user->getFirstErrors()];
        }
        Yii::$app->response->statusCode = 201;
        return $user;
    }

    /** The validator asks before the insert, and only the index knows. */
    public function actionRegisterSafely()
    {
        try {
            return $this->actionRegister();
        } catch (IntegrityException $error) {
            if ($error->errorInfo[1] !== 1062) {
                throw $error;
            }
            Yii::$app->response->statusCode = 422;
            return ['errors' => ['email' => 'There is one already']];
        }
    }
}
