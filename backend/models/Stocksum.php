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

    /**
     * Directly adjust a product's reserved/loan quantity (both stock_sum.reserv_qty and journal_trans balance)
     * without altering on-hand stock_sum.qty or stock_trans history. Console-safe (no Yii::$app->user dependency).
     *
     * @param int $product_id
     * @param float $target_qty
     * @param int $user_id
     * @return array
     */
    public static function setReserveQty($product_id, $target_qty = 0, $user_id = 0)
    {
        $product_id = (int)$product_id;
        $target_qty = (float)$target_qty;
        $user_id = (int)$user_id;

        $product = \common\models\Product::findOne($product_id);
        if (!$product) {
            return ['success' => false, 'message' => "ไม่พบสินค้า ID: {$product_id}"];
        }
        if ($target_qty < 0) {
            return ['success' => false, 'message' => 'จำนวนยอดจอง/ยืมต้องไม่น้อยกว่า 0'];
        }

        $before_stock_sum_reserv = (float)(\common\models\StockSum::find()
            ->where(['product_id' => $product_id])
            ->sum('COALESCE(reserv_qty, 0)') ?: 0);
        $before_journal_res = (float)self::getResQty($product_id);
        $before_stock_qty = (float)$product->stock_qty;

        $transaction = \Yii::$app->db->beginTransaction();
        try {
            \Yii::$app->db->createCommand("SELECT 1 FROM stock_sum WHERE product_id = :pid FOR UPDATE", [':pid' => $product_id])->queryAll();
            $stockRows = \common\models\StockSum::find()
                ->where(['product_id' => $product_id])
                ->orderBy(['reserv_qty' => SORT_DESC, 'qty' => SORT_DESC, 'id' => SORT_ASC])
                ->all();

            // 1. Reset reserv_qty across all warehouses for this product, then set target on primary row if > 0
            \common\models\StockSum::updateAll(
                ['reserv_qty' => 0, 'updated_at' => date('Y-m-d H:i:s')],
                ['product_id' => $product_id]
            );
            if ($target_qty > 0 && !empty($stockRows)) {
                $stockRows[0]->reserv_qty = $target_qty;
                $stockRows[0]->updated_at = date('Y-m-d H:i:s');
                $stockRows[0]->save(false);
            }

            $new_total_stock = (float)(\common\models\StockSum::find()
                ->where(['product_id' => $product_id])
                ->sum('COALESCE(qty, 0) + COALESCE(reserv_qty, 0)') ?: 0);
            $new_total_stock = $new_total_stock > 0 ? $new_total_stock : 0;
            \common\models\Product::updateAll(['stock_qty' => $new_total_stock], ['id' => $product_id]);

            // 2. Reconcile journal_trans / journal_trans_line so product/index and Stocksum::getResQty() match target_qty
            $default_wh = !empty($stockRows) ? (int)$stockRows[0]->warehouse_id : 0;
            $current_journal_res = (float)self::getResQty($product_id);
            $diff = $current_journal_res - $target_qty;
            $created_docs = [];
            $remark_text = "ปรับยอดจอง/ยืมตรงเป็น {$target_qty}";

            if ($diff > 0) {
                $openLines = \common\models\JournalTransLine::find()
                    ->alias('l')
                    ->innerJoin('journal_trans t', 't.id = l.journal_trans_id')
                    ->select(['l.journal_trans_id', 't.trans_type_id', 'l.warehouse_id', 'l.qty'])
                    ->where(['l.product_id' => $product_id])
                    ->andWhere(['in', 't.trans_type_id', [5, 7]])
                    ->andWhere(['or', ['t.status' => null], ['!=', 't.status', \backend\models\JournalTrans::JOURNAL_TRANS_STATUS_CANCEL]])
                    ->andWhere(['or', ['l.status' => null], ['!=', 'l.status', 300]])
                    ->orderBy(['t.id' => SORT_ASC, 'l.id' => SORT_ASC])
                    ->asArray()
                    ->all();

                $openDocs = [];
                foreach ($openLines as $ol) {
                    $docId = (int)$ol['journal_trans_id'];
                    if (!isset($openDocs[$docId])) {
                        $openDocs[$docId] = [
                            'trans_type_id' => (int)$ol['trans_type_id'],
                            'warehouse_id' => (int)$ol['warehouse_id'],
                            'borrow_qty' => 0.0,
                        ];
                    }
                    $openDocs[$docId]['borrow_qty'] += (float)$ol['qty'];
                }

                $remaining_to_clear = $diff;
                foreach ($openDocs as $open_doc_id => $docInfo) {
                    if ($remaining_to_clear <= 0) {
                        break;
                    }
                    $doc_returned = (float)(\common\models\JournalTransLine::find()
                        ->alias('l')
                        ->innerJoin('journal_trans t', 't.id = l.journal_trans_id')
                        ->where(['l.journal_trans_ref_id' => $open_doc_id, 'l.product_id' => $product_id])
                        ->andWhere(['or', ['l.status' => null], ['!=', 'l.status', 300]])
                        ->andWhere(['or', ['t.status' => null], ['!=', 't.status', \backend\models\JournalTrans::JOURNAL_TRANS_STATUS_CANCEL]])
                        ->sum('l.qty') ?: 0);

                    $open_remain = max(0.0, $docInfo['borrow_qty'] - $doc_returned);
                    if ($open_remain <= 0) {
                        continue;
                    }

                    $take = min($remaining_to_clear, $open_remain);
                    $return_type = ($docInfo['trans_type_id'] == 7) ? 8 : 6;

                    $jt = new \common\models\JournalTrans();
                    $jt->journal_no = 'ADJRES' . date('YmdHis') . mt_rand(10, 99);
                    $jt->trans_date = date('Y-m-d H:i:s');
                    $jt->trans_type_id = $return_type;
                    $jt->stock_type_id = 1;
                    $jt->status = 3;
                    $jt->qty = $take;
                    $jt->trans_ref_id = $open_doc_id;
                    $jt->remark = $remark_text;
                    $jt->created_at = time();
                    $jt->created_by = $user_id;
                    $jt->save(false);

                    $jtl = new \common\models\JournalTransLine();
                    $jtl->journal_trans_id = $jt->id;
                    $jtl->product_id = $product_id;
                    $jtl->warehouse_id = $docInfo['warehouse_id'] ?: $default_wh;
                    $jtl->qty = $take;
                    $jtl->status = 1;
                    $jtl->journal_trans_ref_id = $open_doc_id;
                    $jtl->remark = $remark_text;
                    $jtl->balance = $new_total_stock;
                    $jtl->save(false);

                    $created_docs[] = $jt->journal_no;
                    $remaining_to_clear -= $take;

                    if (($doc_returned + $take) >= $docInfo['borrow_qty']) {
                        \common\models\JournalTransLine::updateAll(
                            ['status' => 1],
                            ['and', ['journal_trans_id' => $open_doc_id, 'product_id' => $product_id], ['or', ['status' => null], ['!=', 'status', 300]]]
                        );
                        $all_bor = (float)(\common\models\JournalTransLine::find()
                            ->where(['journal_trans_id' => $open_doc_id])
                            ->andWhere(['or', ['status' => null], ['!=', 'status', 300]])
                            ->sum('qty') ?: 0);
                        $all_ret = (float)(\common\models\JournalTransLine::find()
                            ->alias('l')
                            ->innerJoin('journal_trans t', 't.id = l.journal_trans_id')
                            ->where(['l.journal_trans_ref_id' => $open_doc_id])
                            ->andWhere(['or', ['l.status' => null], ['!=', 'l.status', 300]])
                            ->andWhere(['or', ['t.status' => null], ['!=', 't.status', \backend\models\JournalTrans::JOURNAL_TRANS_STATUS_CANCEL]])
                            ->sum('l.qty') ?: 0);
                        if ($all_bor > 0 && $all_ret >= $all_bor) {
                            \common\models\JournalTrans::updateAll(['status' => 3], ['id' => $open_doc_id]);
                        }
                    }
                }

                if ($remaining_to_clear > 0) {
                    $jt = new \common\models\JournalTrans();
                    $jt->journal_no = 'ADJRES' . date('YmdHis') . mt_rand(10, 99);
                    $jt->trans_date = date('Y-m-d H:i:s');
                    $jt->trans_type_id = 6;
                    $jt->stock_type_id = 1;
                    $jt->status = 3;
                    $jt->qty = $remaining_to_clear;
                    $jt->remark = $remark_text;
                    $jt->created_at = time();
                    $jt->created_by = $user_id;
                    $jt->save(false);

                    $jtl = new \common\models\JournalTransLine();
                    $jtl->journal_trans_id = $jt->id;
                    $jtl->product_id = $product_id;
                    $jtl->warehouse_id = $default_wh;
                    $jtl->qty = $remaining_to_clear;
                    $jtl->status = 1;
                    $jtl->remark = $remark_text;
                    $jtl->balance = $new_total_stock;
                    $jtl->save(false);

                    $created_docs[] = $jt->journal_no;
                }
            } elseif ($diff < 0) {
                $add_qty = abs($diff);
                $jt = new \common\models\JournalTrans();
                $jt->journal_no = 'ADJRES' . date('YmdHis') . mt_rand(10, 99);
                $jt->trans_date = date('Y-m-d H:i:s');
                $jt->trans_type_id = 5;
                $jt->stock_type_id = 2;
                $jt->status = 1;
                $jt->qty = $add_qty;
                $jt->remark = $remark_text;
                $jt->created_at = time();
                $jt->created_by = $user_id;
                $jt->save(false);

                $jtl = new \common\models\JournalTransLine();
                $jtl->journal_trans_id = $jt->id;
                $jtl->product_id = $product_id;
                $jtl->warehouse_id = $default_wh;
                $jtl->qty = $add_qty;
                $jtl->status = 0;
                $jtl->remark = $remark_text;
                $jtl->balance = $new_total_stock;
                $jtl->save(false);

                $created_docs[] = $jt->journal_no;
            }

            $transaction->commit();

            $after_stock_sum_reserv = (float)(\common\models\StockSum::find()
                ->where(['product_id' => $product_id])
                ->sum('COALESCE(reserv_qty, 0)') ?: 0);
            $after_journal_res = (float)self::getResQty($product_id);
            $after_product = \common\models\Product::findOne($product_id);
            $after_stock_qty = $after_product ? (float)$after_product->stock_qty : 0;

            return [
                'success' => true,
                'product_id' => $product_id,
                'product_name' => $product->name,
                'target_qty' => $target_qty,
                'before' => [
                    'stock_sum_reserv' => $before_stock_sum_reserv,
                    'journal_res_qty' => $before_journal_res,
                    'stock_qty' => $before_stock_qty,
                ],
                'after' => [
                    'stock_sum_reserv' => $after_stock_sum_reserv,
                    'journal_res_qty' => $after_journal_res,
                    'stock_qty' => $after_stock_qty,
                ],
                'created_docs' => $created_docs,
                'message' => "ปรับยอดจอง/ยืมสินค้า ID {$product_id} ({$product->name}) เป็น {$target_qty} สำเร็จ",
            ];
        } catch (\Throwable $e) {
            $transaction->rollBack();
            return ['success' => false, 'message' => $e->getMessage()];
        }
    }

}
