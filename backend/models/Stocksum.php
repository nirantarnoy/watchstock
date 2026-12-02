<?php

namespace backend\models;

use Yii;
use yii\db\ActiveRecord;

date_default_timezone_set('Asia/Bangkok');

class Stocksum extends \common\models\StockSum
{
//    public function behaviors()
//    {
//        return [
//            'timestampcdate' => [
//                'class' => \yii\behaviors\AttributeBehavior::className(),
//                'attributes' => [
//                    ActiveRecord::EVENT_BEFORE_INSERT => 'created_at',
//                ],
//                'value' => time(),
//            ],
//            'timestampudate' => [
//                'class' => \yii\behaviors\AttributeBehavior::className(),
//                'attributes' => [
//                    ActiveRecord::EVENT_BEFORE_INSERT => 'updated_at',
//                ],
//                'value' => time(),
//            ],
//            'timestampcby' => [
//                'class' => \yii\behaviors\AttributeBehavior::className(),
//                'attributes' => [
//                    ActiveRecord::EVENT_BEFORE_INSERT => 'created_by',
//                ],
//                'value' => Yii::$app->user->id,
//            ],
//            'timestamuby' => [
//                'class' => \yii\behaviors\AttributeBehavior::className(),
//                'attributes' => [
//                    ActiveRecord::EVENT_BEFORE_UPDATE => 'updated_by',
//                ],
//                'value' => Yii::$app->user->id,
//            ],
////            'timestampcompany' => [
////                'class' => \yii\behaviors\AttributeBehavior::className(),
////                'attributes' => [
////                    ActiveRecord::EVENT_BEFORE_INSERT => 'company_id',
////                ],
////                'value' => isset($_SESSION['user_company_id']) ? $_SESSION['user_company_id'] : 1,
////            ],
////            'timestampbranch' => [
////                'class' => \yii\behaviors\AttributeBehavior::className(),
////                'attributes' => [
////                    ActiveRecord::EVENT_BEFORE_INSERT => 'branch_id',
////                ],
////                'value' => isset($_SESSION['user_branch_id']) ? $_SESSION['user_branch_id'] : 1,
////            ],
//            'timestampupdate' => [
//                'class' => \yii\behaviors\AttributeBehavior::className(),
//                'attributes' => [
//                    ActiveRecord::EVENT_BEFORE_UPDATE => 'updated_at',
//                ],
//                'value' => time(),
//            ],
//        ];
//    }

    public function findName($id){
        $model = Warehouse::find()->where(['id'=>$id])->one();
        return $model != null ?$model->name:'';
    }
    public function findDesc($id){
        $model = Warehouse::find()->where(['id'=>$id])->one();
        return $model != null ?$model->description:'';
    }

    static function findExpDate($id){
        $model = Stocksum::find()->where(['id'=>$id])->one();
        return $model != null ?date('d/m/Y',strtotime($model->expired_date)):'';
    }

    static function getResQty($product_id)
    {
        // Total borrowed/sent (NULL-safe)
        $borrow_qty = \common\models\JournalTransLine::find()
            ->joinWith('journalTrans')
            ->where(['journal_trans_line.product_id' => $product_id])
            ->andWhere(['in', 'journal_trans.trans_type_id', [5, 7]])
            ->andWhere(['or', ['journal_trans.status' => null], ['!=', 'journal_trans.status', \backend\models\JournalTrans::JOURNAL_TRANS_STATUS_CANCEL]])
            ->andWhere(['or', ['journal_trans_line.status' => null], ['!=', 'journal_trans_line.status', 300]])
            ->sum('journal_trans_line.qty');
            
        // Total returned (NULL-safe)
        $return_qty = \common\models\JournalTransLine::find()
            ->joinWith('journalTrans')
            ->where(['journal_trans_line.product_id' => $product_id])
            ->andWhere(['in', 'journal_trans.trans_type_id', [6, 8]])
            ->andWhere(['or', ['journal_trans.status' => null], ['!=', 'journal_trans.status', \backend\models\JournalTrans::JOURNAL_TRANS_STATUS_CANCEL]])
            ->andWhere(['or', ['journal_trans_line.status' => null], ['!=', 'journal_trans_line.status', 300]])
            ->sum('journal_trans_line.qty');
            
        $qty = ($borrow_qty ? $borrow_qty : 0) - ($return_qty ? $return_qty : 0);
        return $qty > 0 ? $qty : 0;
    }

    static function getAvailableQty($product_id, $warehouse_id)
    {
        $model = Stocksum::find()
            ->where(['product_id' => $product_id, 'warehouse_id' => $warehouse_id])
            ->one();
        if (!$model) {
            return 0;
        }
        $qty = (float)$model->qty;
        return $qty > 0 ? $qty : 0;
    }

//    public static function findName($id){
//        $model = \common\models\RoutePlan::find()->where(['id'=>$id])->one();
//        return $model!= null?$model->name:'';
//    }
//    public function findUnitid($code){
//        $model = Unit::find()->where(['name'=>$code])->one();
//        return count($model)>0?$model->id:0;
//    }
    public function getWarehouse(){
        return $this->hasOne(Warehouse::className(), ['id' => 'warehouse_id']);
    }


}
