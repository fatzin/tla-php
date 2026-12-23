<?php

namespace app\models;

use Yii;
use yii\behaviors\TimestampBehavior;
use yii\db\ActiveRecord;
use yii\db\Expression;
use yii\web\IdentityInterface;

class User extends ActiveRecord implements IdentityInterface
{
    const SCENARIO_REGISTER = 'register';

    public static function tableName()
    {
        return '{{%users}}';
    }

    public function behaviors()
    {
        return [['class' => TimestampBehavior::class, 'createdAtAttribute' => 'created_at', 'updatedAtAttribute' => false, 'value' => new Expression('NOW()')]];
    }

    public function rules()
    {
        return [
            [['name', 'email', 'password'], 'required'],
            [['name'], 'trim'],
            [['name'], 'string', 'max' => 60],
            [['email'], 'email'],
            [['email'], 'unique'],
            [['password'], 'string', 'min' => 8, 'on' => self::SCENARIO_REGISTER],
        ];
    }

    public function fields()
    {
        return ['id', 'name', 'email'];
    }

    public function beforeSave($insert)
    {
        if ($this->isAttributeChanged('password')) {
            $this->password = Yii::$app->security->generatePasswordHash($this->password, 4);
        }
        return parent::beforeSave($insert);
    }

    public function isPassword($password): bool
    {
        return Yii::$app->security->validatePassword($password, $this->password);
    }

    public static function findIdentity($id)
    {
        return static::findOne($id);
    }

    public static function findIdentityByAccessToken($token, $type = null)
    {
        return null;
    }

    public function getId()
    {
        return $this->id;
    }

    public function getAuthKey()
    {
        return null;
    }

    public function validateAuthKey($authKey)
    {
        return false;
    }
}
