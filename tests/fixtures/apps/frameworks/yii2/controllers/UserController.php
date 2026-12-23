<?php

namespace app\controllers;

use app\models\LoginForm;
use Yii;
use yii\filters\AccessControl;
use yii\filters\VerbFilter;
use yii\web\Controller;
use yii\web\Response;

class UserController extends Controller
{
    public $layout = 'shop';

    public function init()
    {
        parent::init();
        Yii::$app->response->format = Response::FORMAT_HTML;
    }

    public function behaviors()
    {
        return [
            'access' => ['class' => AccessControl::class, 'only' => ['account', 'logout'], 'rules' => [['allow' => true, 'roles' => ['@']]], 'denyCallback' => function () {
                Yii::$app->session->setFlash('error', 'Log in first');
                return Yii::$app->user->loginRequired();
            }],
            'verbs' => ['class' => VerbFilter::class, 'actions' => ['logout' => ['post']]],
        ];
    }

    public function actionLogin()
    {
        $form = new LoginForm();
        if ($form->load(Yii::$app->request->post(), '')) {
            if ($form->login()) {
                Yii::$app->session->setFlash('success', 'Welcome, ' . Yii::$app->user->identity->name);
                return $this->goBack();
            }
            Yii::$app->session->addFlash('error', $form->getFirstError('password'));
            return $this->refresh();
        }
        return $this->render('login', ['form' => $form]);
    }

    public function actionLogout()
    {
        Yii::$app->user->logout();
        return $this->redirect(['user/login'], 303);
    }

    public function actionAccount()
    {
        return $this->render('account', ['user' => Yii::$app->user->identity]);
    }
}
