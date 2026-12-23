<?php

namespace app\controllers;

use app\models\Order;
use app\models\OrderLine;
use app\models\Product;
use Yii;
use yii\base\Model;
use yii\data\ActiveDataProvider;
use yii\db\StaleObjectException;
use yii\web\ConflictHttpException;
use yii\web\Controller;
use yii\web\NotFoundHttpException;

class OrderController extends Controller
{
    public $enableCsrfValidation = false;

    public function actionIndex($state = null)
    {
        $found = new ActiveDataProvider([
            'query' => Order::find()->with(['customer', 'lines.product'])->andFilterWhere(['state' => $state]),
            'pagination' => ['pageSize' => 2, 'validatePage' => false],
            'sort' => ['defaultOrder' => ['id' => SORT_DESC], 'attributes' => ['id', 'total']],
        ]);
        return [
            'orders' => array_map(fn (Order $order) => $order->toArray([], ['customer', 'lines']), $found->getModels()),
            'total' => $found->getTotalCount(),
            'pages' => $found->getPagination()->getPageCount(),
            'links' => $found->getPagination()->getLinks(),
        ];
    }

    public function actionView($id)
    {
        return $this->find($id)->toArray([], ['lines']);
    }

    public function actionCreate()
    {
        $data = Yii::$app->request->getBodyParams();
        $order = new Order();
        $order->load($data, '');
        $lines = array_map(fn () => new OrderLine(), $data['lines'] ?? []);
        Model::loadMultiple($lines, $data, 'lines');
        if (!$order->validate() || !Model::validateMultiple($lines)) {
            Yii::$app->response->statusCode = 422;
            return ['errors' => $order->getErrors() + array_map(fn (OrderLine $line) => $line->getErrors(), $lines)];
        }
        if (!$order->place($data['lines'])) {
            Yii::$app->response->statusCode = 409;
            return ['errors' => $order->getErrors()];
        }
        Yii::$app->response->statusCode = 201;
        return $this->actionView($order->id);
    }

    public function actionUpdate($id)
    {
        $order = $this->find($id);
        ['version' => $version, 'state' => $state] = Yii::$app->request->getBodyParams();
        if ((int) $order->version !== $version) {
            throw new ConflictHttpException('Somebody changed it');
        }
        $order->state = $state;
        if (!$order->validate(['state'])) {
            Yii::$app->response->statusCode = 422;
            return ['errors' => $order->getErrors()];
        }
        $order->updateAttributes(['state', 'version' => $version + 1]);
        return ['version' => $order->version];
    }

    /** The version is in the WHERE of the UPDATE. */
    public function actionUpdateSafely($id)
    {
        $order = $this->find($id);
        $order->setAttributes(Yii::$app->request->getBodyParams());
        $order->version = Yii::$app->request->getBodyParam('version');
        try {
            $order->save();
        } catch (StaleObjectException) {
            throw new ConflictHttpException('Somebody changed it');
        }
        return ['version' => $order->version];
    }

    public function actionDelete($id)
    {
        $this->find($id)->delete();
        Yii::$app->response->statusCode = 204;
    }

    public function actionCancelSafely($id)
    {
        Yii::$app->db->transaction(function () use ($id) {
            Yii::$app->db->createCommand('SELECT id FROM orders WHERE id = :id FOR UPDATE', [':id' => $id])->queryScalar();
            $this->find($id)->delete();
        });
        Yii::$app->response->statusCode = 204;
    }

    public function actionReport()
    {
        return Yii::$app->cache->getOrSet('report', fn () => [
            'paid' => (float) Order::find()->andWhere(['state' => 'paid'])->sum('total'),
            'in_stock' => (int) Product::find()->sum('stock'),
        ], 300);
    }

    public function actionBroken()
    {
        throw new \RuntimeException('This page is broken');
    }

    private function find($id): Order
    {
        return Order::find()->andWhere(['id' => $id])->one() ?? throw new NotFoundHttpException('No such order');
    }
}
