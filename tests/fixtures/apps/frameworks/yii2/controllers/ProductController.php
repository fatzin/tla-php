<?php

namespace app\controllers;

use app\models\Product;
use app\models\Sale;
use Yii;
use yii\web\ConflictHttpException;
use yii\web\Controller;
use yii\web\NotFoundHttpException;

class ProductController extends Controller
{
    public $enableCsrfValidation = false;

    public function actionIndex()
    {
        return Product::find()->orderBy('name')->all();
    }

    public function actionView($id)
    {
        return $this->find($id);
    }

    public function actionCreate()
    {
        $product = new Product();
        if (!$product->load(Yii::$app->request->post(), '') || !$product->save()) {
            Yii::$app->response->statusCode = 422;
            return ['errors' => $product->getErrors()];
        }
        Yii::$app->response->statusCode = 201;
        $product->refresh();
        return $product;
    }

    public function actionTake($id)
    {
        $product = $this->find($id);
        if ($product->stock < 1) {
            throw new ConflictHttpException('Sold out');
        }
        $product->stock--;
        $product->save(false);
        (new Sale(['product_id' => $id]))->save(false);
        return ['left' => $product->stock];
    }

    public function actionTakeSafely($id)
    {
        return Yii::$app->db->transaction(function () use ($id) {
            if (Product::updateAllCounters(['stock' => -1], ['and', ['id' => $id], ['>', 'stock', 0]]) === 0) {
                throw new ConflictHttpException('Sold out');
            }
            (new Sale(['product_id' => $id]))->save(false);
            return ['left' => $this->find($id)->stock];
        });
    }

    private function find($id): Product
    {
        return Product::findOne($id) ?? throw new NotFoundHttpException('No such product');
    }
}
