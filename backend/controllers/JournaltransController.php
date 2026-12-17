<?php

namespace backend\controllers;

use Exception;
use Yii;
use backend\models\JournalTrans;
use backend\models\journalTransSearch;
use common\models\JournalTransLine;
use yii\db\Expression;
use yii\web\Controller;
use yii\web\NotFoundHttpException;
use yii\filters\VerbFilter;
use yii\helpers\ArrayHelper;
use yii\web\Response;
use yii\web\UploadedFile;
use yii\widgets\ActiveForm;

date_default_timezone_set('Asia/Bangkok');

/**
 * JournaltransController implements the CRUD actions for JournalTrans model.
 */
class JournaltransController extends Controller
{
    public $enableCsrfValidation = false;

    /**
     * {@inheritdoc}
     */
    public function behaviors()
    {
        return [
            'verbs' => [
                'class' => VerbFilter::className(),
                'actions' => [
                    'delete' => ['POST', 'GET'],
                    'delete-line' => ['POST', 'GET'],
                    'cancel' => ['POST', 'GET']
                ],
            ],
        ];
    }

    /**
     * Lists all JournalTrans models.
     * @return mixed
     */
    public function actionIndex()
    {
        $pageSize = \Yii::$app->request->post("perpage");
        $searchModel = new \backend\models\JournalTransSearch();
        $dataProvider = $searchModel->search(Yii::$app->request->queryParams);
        $dataProvider->query->andFilterWhere(['>','journal_trans_line.product_id',0]);
        $dataProvider->setSort(['defaultOrder' => ['id' => SORT_DESC]]);
        $dataProvider->pagination->pageSize = $pageSize;

        return $this->render('index', [
            'searchModel' => $searchModel,
            'dataProvider' => $dataProvider,
            'perpage' => $pageSize,
        ]);
    }

    /**
     * Displays a single JournalTrans model.
     * @param integer $id
     * @return mixed
     * @throws NotFoundHttpException if the model cannot be found
     */
    public function actionView($id)
    {
        $model = $this->findModel($id);
        $lines = $model->journalTransLines;

        $logs = \backend\models\ActionLog::find()
            ->where(['controller' => 'journaltrans'])
            ->andWhere(['or',
                ['like', 'query_string', 'id=' . $id],
                ['like', 'data', '"id":"' . $id . '"'],
                ['like', 'data', '"journal_trans_id":"' . $id . '"'],
            ])
            ->orderBy(['created_at' => SORT_DESC])
            ->limit(100)
            ->all();

        return $this->render('view', [
            'model' => $model,
            'lines' => $lines,
            'logs' => $logs,
        ]);
    }

    public function actionCreate($type = null)
    {
        $model = new JournalTrans();
        $modelLines = [new JournalTransLine()];

        if ($model->load(\Yii::$app->request->post())) {
            $submit_token = \Yii::$app->request->post('submit_token');
            $effectiveType = $type ?: $model->trans_type_id;
            $userId = (int)\Yii::$app->user->id;

            $modelLines = $this->createMultiple(JournalTransLine::class);
            JournalTransLine::loadMultiple($modelLines, \Yii::$app->request->post());

            if (empty($modelLines)) {
                Yii::$app->session->setFlash('error', 'กรุณาระบุสินค้าและที่จัดเก็บอย่างน้อย 1 รายการ เพื่อป้องกันสินค้าไม่มีที่เก็บในระบบ');
                return $this->refresh();
            }

            if($modelLines != null && $type !=9){
                foreach ($modelLines as $i => $wid) {
                    if ($wid->warehouse_id == -1 || empty($wid->warehouse_id)) {
                        Yii::$app->session->setFlash('error', 'กรุณาเลือกที่จัดเก็บในแถวที่ ' . ($i + 1));
                        return $this->refresh();
                    }
                }
            }

            // Ajax validation
            if (\Yii::$app->request->isAjax) {
                \Yii::$app->response->format = Response::FORMAT_JSON;
                return ArrayHelper::merge(
                    ActiveForm::validateMultiple($modelLines),
                    ActiveForm::validate($model)
                );
            }

            //custom model data
            if ($type == 10) {
                $model->stock_type_id = 1; // 1 เข้า 2 ออก
            } else {
                $model->stock_type_id = 2; // 1 เข้า 2 ออก
            }
            if ($model->trans_type_id == JournalTrans::TYPE_SEND || $model->trans_type_id == JournalTrans::TYPE_LOAN) { // ยืม และ ส่งช่าง
                $model->status = JournalTrans::JOURNAL_TRANS_STATUS_ACTIVE;
            } else {
                $model->status = 3;
            }

            $model->trans_date = \Yii::$app->formatter->asDatetime(time(), 'php:Y-m-d H:i:s');

            // Validate all models
            $valid = $model->validate();
            $valid = JournalTransLine::validateMultiple($modelLines) && $valid;


            if ($valid) {
                $lockKey = "watchstock_create_u{$userId}_t{$effectiveType}";
                if (!$this->acquireActionLock($lockKey, 10)) {
                    \Yii::$app->session->setFlash('error', 'ระบบกำลังบันทึกข้อมูล กรุณารอสักครู่ (ระบบป้องกันการบันทึกซ้ำ)');
                    return $this->redirect(['index']);
                }

                $dedupKey = null;
                try {
                    if (!$this->consumeSubmitToken($submit_token)) {
                        \Yii::$app->session->setFlash('warning', 'รายการนี้ถูกบันทึกไปแล้ว (ระบบป้องกันการบันทึกซ้ำ)');
                        return $this->redirect(['index']);
                    }

                    $lineTuples = [];
                    foreach ($modelLines as $line) {
                        $lineTuples[] = [
                            (int)$line->product_id,
                            (int)$line->warehouse_id,
                            (float)$line->qty,
                            (float)$line->sale_price,
                            (float)$line->cost_price,
                        ];
                    }
                    usort($lineTuples, function ($a, $b) {
                        return $a <=> $b;
                    });
                    $payloadHash = md5(json_encode([
                        'u' => $userId,
                        't' => (int)$effectiveType,
                        'c' => (string)$model->customer_name,
                        'p' => (int)$model->party_id,
                        'l' => $lineTuples,
                    ]));
                    $dedupKey = 'jt_create_dedup_' . $payloadHash;
                    if (!\Yii::$app->cache->add($dedupKey, 1, 5)) {
                        \Yii::$app->session->setFlash('warning', 'ตรวจพบการบันทึกรายการซ้ำในช่วงเวลาใกล้เคียงกัน ระบบได้ป้องกันการบันทึกเบิ้ลให้แล้ว');
                        return $this->redirect(['index']);
                    }

                    $transaction = \Yii::$app->db->beginTransaction();
                    try {
                        // Lock StockSum rows early to prevent concurrent stock depletion
                        $lock_product_ids = [];
                        foreach ($modelLines as $line) {
                            if ($line->product_id > 0) {
                                $lock_product_ids[] = $line->product_id;
                            }
                        }
                        if (!empty($lock_product_ids)) {
                            $inList = implode(',', $lock_product_ids);
                            \Yii::$app->db->createCommand("SELECT 1 FROM stock_sum WHERE product_id IN ($inList) FOR UPDATE")->queryAll();
                        }

                        // Stock Availability Check
                        if ($model->stock_type_id == 2) { // เฉพาะรายการจ่ายออก
                            foreach ($modelLines as $i => $line) {
                                if ($line->product_id > 0 && $line->warehouse_id > 0) {
                                    if ($line->qty <= 0) {
                                        throw new Exception("จำนวนสินค้าต้องมากกว่า 0");
                                    }
                                    $onhand = $this->getStockOnHand($line->product_id, $line->warehouse_id);
                                    $product_name = \backend\models\Product::findName($line->product_id);
                                    $model_stock_sum = \common\models\StockSum::find()->where(['product_id' => $line->product_id, 'warehouse_id' => $line->warehouse_id])->one();
                                    $reserv_qty = $model_stock_sum ? (float)($model_stock_sum->reserv_qty ?? 0) : 0;
                                    $res_qty = \backend\models\Stocksum::getResQty($line->product_id);

                                    if ($onhand <= 0) {
                                        if ($reserv_qty > 0 || $res_qty > 0) {
                                            throw new Exception("สินค้า $product_name ในคลังติดยืม/เบิกส่งช่างอยู่ ต้องทำรายการคืนยืม/คืนส่งช่างก่อนทำรายการขายหรือนำของออก");
                                        } else {
                                            throw new Exception("สินค้า $product_name ในคลังไม่มีหรือสต๊อกเป็น 0 (คงเหลือ $onhand)");
                                        }
                                    }
                                    if ($onhand < $line->qty) {
                                        if ($reserv_qty > 0 || $res_qty > 0) {
                                            throw new Exception("สินค้า $product_name ในคลังมีไม่พอสำหรับขาย/นำออก เนื่องจากติดยืม/เบิกส่งช่างอยู่ (คงเหลือพร้อมใช้ " . (int)$onhand . " ชิ้น)");
                                        } else {
                                            throw new Exception("สินค้า $product_name ในคลังมีไม่พอ (คงเหลือ $onhand)");
                                        }
                                    }
                                }
                            }
                        }

                        $model->journal_no = $model::generateJournalNoNew($type);
                        if ($flag = $model->save(false)) {
                            $total_qty = 0;
                            $processed_products = [];
                            foreach ($modelLines as $modelLine) {
                                if (in_array($type, [1, 10, 9])) {
                                    if ($modelLine->cost_price !== null && (float)$modelLine->cost_price > 0) {
                                        $modelLine->line_price = (float)$modelLine->cost_price;
                                    } elseif ($modelLine->line_price !== null && (float)$modelLine->line_price > 0) {
                                        $modelLine->cost_price = (float)$modelLine->line_price;
                                    } else {
                                        $cost = \backend\models\Product::findCostAvgPrice($modelLine->product_id);
                                        $modelLine->cost_price = $cost;
                                        $modelLine->line_price = $cost;
                                    }
                                } else {
                                    $cost = \backend\models\Product::findCostAvgPrice($modelLine->product_id);
                                    $modelLine->line_price = $cost;
                                    $modelLine->cost_price = $cost;
                                }
                                $modelLine->journal_trans_id = $model->id;
                                if($type == 5 || $type == 7){
                                    $modelLine->status = 0; // ยังไม่คืน
                                }
                                if (!($modelLine->save(false))) {
                                    throw new Exception("Error saving journal line");
                                }

                                $total_qty += (int)$modelLine->qty;

                                $model_stock_trans = new \common\models\StockTrans();
                                $model_stock_trans->trans_date = date('Y-m-d H:i:s');
                                $model_stock_trans->journal_trans_id = $model->id;
                                $model_stock_trans->trans_type_id = $model->trans_type_id;
                                $model_stock_trans->product_id = $modelLine->product_id;
                                $model_stock_trans->qty = (int)$modelLine->qty;
                                $model_stock_trans->warehouse_id = $modelLine->warehouse_id;
                                $model_stock_trans->stock_type_id = $model->stock_type_id;
                                $model_stock_trans->line_price = $modelLine->line_price;
                                $model_stock_trans->remark = $modelLine->remark;
                                $model_stock_trans->created_by = \Yii::$app->user->id;

                                if ($model_stock_trans->save(false)) {
                                    if (!$this->calStock($modelLine->product_id, $model->stock_type_id, $modelLine->warehouse_id, $modelLine->qty, $model->trans_type_id)) {
                                        throw new Exception("Error updating stock balance");
                                    }
                                } else {
                                    throw new Exception("Error saving stock transaction");
                                }

                                if (in_array($type, [1, 10])) {
                                    $processed_products[$modelLine->product_id] = [
                                        'sale_price' => (float)$modelLine->sale_price,
                                        'cost_price' => (float)$modelLine->cost_price,
                                    ];
                                } else {
                                    if (!isset($processed_products[$modelLine->product_id])) {
                                        $processed_products[$modelLine->product_id] = [
                                            'sale_price' => 0,
                                            'cost_price' => 0,
                                        ];
                                    }
                                }

                                // Calculate and save balance to journal_trans_line
                                $balance = $this->getStockBalance($modelLine->product_id);
                                $modelLine->balance = $balance;
                                $modelLine->save(false);
                            }

                            // Batch update products
                            foreach($processed_products as $pid => $info) {
                                $this->updateProductPrice($pid, $info['sale_price'], $info['cost_price']);
                            }

                            \backend\models\JournalTrans::updateAll(['qty' => $total_qty], ['id' => $model->id]);
                            $transaction->commit();

                            $warn_msgs = [];
                            foreach ($modelLines as $mline) {
                                if ($mline->product_id > 0) {
                                    $res_qty = \backend\models\Stocksum::getResQty($mline->product_id);
                                    $stock_sum = \common\models\StockSum::find()->where(['product_id' => $mline->product_id, 'warehouse_id' => $mline->warehouse_id])->one();
                                    $reserv = $stock_sum ? (float)($stock_sum->reserv_qty ?? 0) : 0;
                                    $max_res = max($res_qty, $reserv);
                                    if ($max_res > 0) {
                                        $pname = \backend\models\Product::findName($mline->product_id);
                                        $warn_msgs[] = "แจ้งเตือน: สินค้า '$pname' มีรายการติดยืม/เบิกส่งช่างค้างอยู่ " . (int)$max_res . " เรือน (สต๊อกพร้อมขาย = ยอดรวม - จำนวนติดยืม). หากเป็นการรับคืนจากการยืม/ส่งช่าง โปรดใช้เมนู 'คืนยืม' หรือ 'คืนส่งช่าง' เพื่อให้สถานะสต๊อกถูกต้อง";
                                    }
                                }
                            }
                            if (!empty($warn_msgs)) {
                                \Yii::$app->session->setFlash('warning', implode('<br>', $warn_msgs));
                            }
                            \Yii::$app->session->setFlash('success', 'บันทึกข้อมูลสำเร็จ');
                            return $this->redirect(['view', 'id' => $model->id]);
                        }
                    } catch (Exception $e) {
                        $transaction->rollBack();
                        $this->releaseSubmitToken($submit_token);
                        if ($dedupKey !== null) {
                            \Yii::$app->cache->delete($dedupKey);
                        }
                        Yii::$app->session->setFlash('error', 'เกิดข้อผิดพลาด: ' . $e->getMessage());
                        return $this->render('create', [
                            'model' => $model,
                            'modelLines' => $modelLines,
                            'create_type' => $type,
                        ]);
                    }
                } finally {
                    $this->releaseActionLock($lockKey);
                }
            } else {
                 Yii::$app->session->setFlash(
                    'error',
                    'เกิดข้อผิดพลาด: ' . implode('; ', array_map(function ($e) {
                        return implode(', ', $e);
                    }, $model->getErrors()))
                );
                return $this->refresh();
            }
        }

        return $this->render('create', [
            'model' => $model,
            'modelLines' => (empty($modelLines)) ? [new JournalTransLine()] : $modelLines,
            'create_type' => $type,
        ]);
    }

    /**
     * Updates an existing JournalTrans model.
     * If update is successful, the browser will be redirected to the 'view' page.
     * @param integer $id
     * @return mixed
     * @throws NotFoundHttpException if the model cannot be found
     */
    public function actionUpdate($id)
    {
        $model = $this->findModel($id);
        $modelLines = $model->journalTransLines;

        if ($model->load(\Yii::$app->request->post())) {
            $submit_token = \Yii::$app->request->post('submit_token');
            $oldIDs = ArrayHelper::map($modelLines, 'id', 'id');
            $modelLines = $this->createMultiple(JournalTransLine::class, $modelLines);
            JournalTransLine::loadMultiple($modelLines, \Yii::$app->request->post());
            $deletedIDs = array_diff($oldIDs, array_filter(ArrayHelper::map($modelLines, 'id', 'id')));

            if (empty($modelLines)) {
                Yii::$app->session->setFlash('error', 'กรุณาระบุสินค้าและที่จัดเก็บอย่างน้อย 1 รายการ เพื่อป้องกันสินค้าไม่มีที่เก็บในระบบ');
                return $this->refresh();
            }

            if($modelLines != null && $model->trans_type_id != 9){
                foreach ($modelLines as $i => $wid) {
                    if ($wid->warehouse_id == -1 || empty($wid->warehouse_id)) {
                        Yii::$app->session->setFlash('error', 'กรุณาเลือกที่จัดเก็บในแถวที่ ' . ($i + 1));
                        return $this->refresh();
                    }
                }
            }

            // Ajax validation
            if (\Yii::$app->request->isAjax) {
                \Yii::$app->response->format = Response::FORMAT_JSON;
                return ArrayHelper::merge(
                    ActiveForm::validateMultiple($modelLines),
                    ActiveForm::validate($model)
                );
            }

            // Validate all models
            $valid = $model->validate();
            $valid = JournalTransLine::validateMultiple($modelLines) && $valid;

            if ($valid) {
                $lockKey = 'watchstock_update_' . (int)$id;
                if (!$this->acquireActionLock($lockKey, 10)) {
                    \Yii::$app->session->setFlash('error', 'ระบบกำลังบันทึกการแก้ไขรายการนี้อยู่ กรุณารอสักครู่');
                    return $this->redirect(['view', 'id' => $id]);
                }

                try {
                    if (!$this->consumeSubmitToken($submit_token)) {
                        \Yii::$app->session->setFlash('warning', 'รายการนี้ถูกบันทึกการแก้ไขไปแล้ว (ระบบป้องกันการบันทึกซ้ำ)');
                        return $this->redirect(['view', 'id' => $id]);
                    }

                    $transaction = \Yii::$app->db->beginTransaction();
                    try {
                        // Lock the transaction to prevent concurrent updates
                        \Yii::$app->db->createCommand("SELECT 1 FROM journal_trans WHERE id = :id FOR UPDATE", [':id' => $id])->queryAll();
                        $lock_model = \backend\models\JournalTrans::find()->where(['id' => $id])->limit(1)->one();
                        if (!$lock_model) {
                            throw new Exception("ไม่พบเอกสารอ้างอิง");
                        }
                        if ((int)$lock_model->status === JournalTrans::JOURNAL_TRANS_STATUS_CANCEL) {
                            throw new Exception("ไม่สามารถแก้ไขรายการที่ถูกยกเลิกไปแล้วได้");
                        }
                        
                        // Lock StockSum rows early to prevent concurrent stock depletion
                        $lock_product_ids = [];
                        foreach ($modelLines as $line) {
                            if ($line->product_id > 0) {
                                $lock_product_ids[] = $line->product_id;
                            }
                        }
                        if (!empty($lock_product_ids)) {
                            $inList = implode(',', $lock_product_ids);
                            \Yii::$app->db->createCommand("SELECT 1 FROM stock_sum WHERE product_id IN ($inList) FOR UPDATE")->queryAll();
                        }
                        
                        // Stock Availability Check for Update
                        if ($model->stock_type_id == 2) {
                            foreach ($modelLines as $line) {
                                if ($line->product_id > 0 && $line->warehouse_id > 0) {
                                    if ($line->qty <= 0) {
                                        throw new Exception("จำนวนสินค้าต้องมากกว่า 0");
                                    }
                                    $onhand = $this->getStockOnHand($line->product_id, $line->warehouse_id);
                                    
                                    // Virtual add-back of old qty for existing lines
                                    if (!$line->isNewRecord) {
                                        $old_line = \common\models\JournalTransLine::findOne($line->id);
                                        if ($old_line && $old_line->product_id == $line->product_id && $old_line->warehouse_id == $line->warehouse_id) {
                                            $onhand += (float)$old_line->qty;
                                        }
                                    }

                                    $product_name = \backend\models\Product::findName($line->product_id);
                                    $model_stock_sum = \common\models\StockSum::find()->where(['product_id' => $line->product_id, 'warehouse_id' => $line->warehouse_id])->one();
                                    $reserv_qty = $model_stock_sum ? (float)($model_stock_sum->reserv_qty ?? 0) : 0;
                                    $res_qty = \backend\models\Stocksum::getResQty($line->product_id);

                                    if ($onhand <= 0) {
                                        if ($reserv_qty > 0 || $res_qty > 0) {
                                            throw new Exception("สินค้า $product_name ในคลังติดยืม/เบิกส่งช่างอยู่ ต้องทำรายการคืนยืม/คืนส่งช่างก่อนทำรายการขายหรือนำของออก");
                                        } else {
                                            throw new Exception("สินค้า $product_name ในคลังไม่มีหรือสต๊อกเป็น 0");
                                        }
                                    }

                                    if ($onhand < $line->qty) {
                                        if ($reserv_qty > 0 || $res_qty > 0) {
                                            throw new Exception("สินค้า $product_name ในคลังมีไม่พอสำหรับขาย/นำออก เนื่องจากติดยืม/เบิกส่งช่างอยู่ (คงเหลือพร้อมใช้ " . (int)$onhand . " ชิ้น)");
                                        } else {
                                            throw new Exception("สินค้า $product_name ในคลังมีไม่พอ");
                                        }
                                    }
                                }
                            }
                        }

                        if ($flag = $model->save(false)) {
                            if (!empty($deletedIDs)) {
                                foreach ($deletedIDs as $del_id) {
                                    $this->updateCancelTrans($del_id);
                                    JournalTransLine::findOne($del_id)->delete();
                                }
                            }

                            $processed_products = [];
                            foreach ($modelLines as $modelLine) {
                                // Reverse old stock before updating
                                if (!$modelLine->isNewRecord) {
                                    $this->updateCancelTrans($modelLine->id);
                                }

                                if (in_array($model->trans_type_id, [1, 10, 9])) {
                                    if ($modelLine->cost_price !== null && (float)$modelLine->cost_price > 0) {
                                        $modelLine->line_price = (float)$modelLine->cost_price;
                                    } elseif ($modelLine->line_price !== null && (float)$modelLine->line_price > 0) {
                                        $modelLine->cost_price = (float)$modelLine->line_price;
                                    } else {
                                        $cost = \backend\models\Product::findCostAvgPrice($modelLine->product_id);
                                        $modelLine->cost_price = $cost;
                                        $modelLine->line_price = $cost;
                                    }
                                } else {
                                    $cost = \backend\models\Product::findCostAvgPrice($modelLine->product_id);
                                    $modelLine->line_price = $cost;
                                    $modelLine->cost_price = $cost;
                                }
                                $modelLine->journal_trans_id = $model->id;
                                if($model->trans_type_id == 5 || $model->trans_type_id == 7){
                                    $modelLine->status = 0; // ยังไม่คืน
                                }
                                if (($modelLine->save(false))) {
                                    // Apply new stock
                                    $this->calStock($modelLine->product_id, $model->stock_type_id, $modelLine->warehouse_id, $modelLine->qty, $model->trans_type_id);

                                    // RECORD STOCKTRANS FOR UPDATE
                                    $model_stock_trans = new \common\models\StockTrans();
                                    $model_stock_trans->trans_date = date('Y-m-d H:i:s');
                                    $model_stock_trans->journal_trans_id = $model->id;
                                    $model_stock_trans->trans_type_id = $model->trans_type_id;
                                    $model_stock_trans->product_id = $modelLine->product_id;
                                    $model_stock_trans->qty = (int)$modelLine->qty;
                                    $model_stock_trans->warehouse_id = $modelLine->warehouse_id;
                                    $model_stock_trans->stock_type_id = $model->stock_type_id;
                                    $model_stock_trans->line_price = $modelLine->line_price;
                                    $model_stock_trans->remark = $modelLine->remark;
                                    $model_stock_trans->created_by = \Yii::$app->user->id;
                                    $model_stock_trans->save(false);

                                // Update balance 
                                $balance = $this->getStockBalance($modelLine->product_id);
                                $modelLine->balance = $balance;
                                $modelLine->save(false);

                                // Save for later production price update
                                if (in_array($model->trans_type_id, [1, 10])) {
                                    $processed_products[$modelLine->product_id] = [
                                        'sale_price' => (float)$modelLine->sale_price,
                                        'cost_price' => (float)$modelLine->cost_price,
                                    ];
                                } else {
                                    if (!isset($processed_products[$modelLine->product_id])) {
                                        $processed_products[$modelLine->product_id] = [
                                            'sale_price' => 0,
                                            'cost_price' => 0,
                                        ];
                                    }
                                }
                                }
                            }

                            foreach($processed_products as $pid => $info) {
                                $this->updateProductPrice($pid, $info['sale_price'], $info['cost_price']);
                            }

                            $total_qty = 0;
                            foreach ($modelLines as $modelLine) {
                                $total_qty += (int)$modelLine->qty;
                            }
                            \backend\models\JournalTrans::updateAll(['qty' => $total_qty], ['id' => $model->id]);

                            $transaction->commit();

                            $warn_msgs = [];
                            foreach ($modelLines as $mline) {
                                if ($mline->product_id > 0) {
                                    $res_qty = \backend\models\Stocksum::getResQty($mline->product_id);
                                    $stock_sum = \common\models\StockSum::find()->where(['product_id' => $mline->product_id, 'warehouse_id' => $mline->warehouse_id])->one();
                                    $reserv = $stock_sum ? (float)($stock_sum->reserv_qty ?? 0) : 0;
                                    $max_res = max($res_qty, $reserv);
                                    if ($max_res > 0) {
                                        $pname = \backend\models\Product::findName($mline->product_id);
                                        $warn_msgs[] = "แจ้งเตือน: สินค้า '$pname' มีรายการติดยืม/เบิกส่งช่างค้างอยู่ " . (int)$max_res . " เรือน (สต๊อกพร้อมขาย = ยอดรวม - จำนวนติดยืม). หากเป็นการรับคืนจากการยืม/ส่งช่าง โปรดใช้เมนู 'คืนยืม' หรือ 'คืนส่งช่าง' เพื่อให้สถานะสต๊อกถูกต้อง";
                                    }
                                }
                            }
                            if (!empty($warn_msgs)) {
                                \Yii::$app->session->setFlash('warning', implode('<br>', $warn_msgs));
                            }
                            \Yii::$app->session->setFlash('success', 'บันทึกข้อมูลสำเร็จ');
                            return $this->redirect(['view', 'id' => $model->id]);
                        }
                    } catch (Exception $e) {
                        $transaction->rollBack();
                        $this->releaseSubmitToken($submit_token);
                        Yii::$app->session->setFlash('error', 'เกิดข้อผิดพลาด: ' . $e->getMessage());
                        return $this->render('update', [
                            'model' => $model,
                            'modelLines' => $modelLines,
                        ]);
                    }
                } finally {
                    $this->releaseActionLock($lockKey);
                }
            }
        }

        return $this->render('update', [
            'model' => $model,
            'modelLines' => (empty($modelLines)) ? [new JournalTransLine()] : $modelLines,
        ]);
    }

    /**
     * Deletes an existing JournalTrans model.
     * If deletion is successful, the browser will be redirected to the 'index' page.
     * @param integer $id
     * @return mixed
     * @throws NotFoundHttpException if the model cannot be found
     */
    public function actionDelete($id)
    {
        $lockKey = 'watchstock_delete_' . (int)$id;
        if (!$this->acquireActionLock($lockKey, 10)) {
            \Yii::$app->session->setFlash('error', 'ระบบกำลังดำเนินการลบรายการนี้อยู่ กรุณารอสักครู่');
            return $this->redirect(['index']);
        }

        try {
            $transaction = \Yii::$app->db->beginTransaction();
            try {
                // Lock transaction to prevent multiple deletes
                \Yii::$app->db->createCommand("SELECT 1 FROM journal_trans WHERE id = :id FOR UPDATE", [':id' => $id])->queryAll();
                $lock_model = \backend\models\JournalTrans::find()->where(['id' => $id])->limit(1)->one();
                if (!$lock_model) {
                    throw new \Exception("ไม่พบข้อมูล หรือถูกลบไปแล้ว");
                }

                $model = $this->findModel($id);
                $lines = $model->journalTransLines;
                $affected_product_ids = [];
                if ($lines) {
                    foreach ($lines as $line) {
                        if ($line->product_id > 0) {
                            $affected_product_ids[$line->product_id] = true;
                        }
                        $this->updateCancelTrans($line->id);
                    }
                }
                $model->delete();
                foreach (array_keys($affected_product_ids) as $pid) {
                    \backend\models\Product::recalculateCostAvg($pid);
                }
                
                $transaction->commit();
                \Yii::$app->session->setFlash('success', 'ลบข้อมูลสำเร็จ');
            } catch (\Exception $e) {
                $transaction->rollBack();
                \Yii::$app->session->setFlash('error', $e->getMessage());
            }
        } finally {
            $this->releaseActionLock($lockKey);
        }

        return $this->redirect(['index']);
    }
    
    public function updateCancelTrans($id){
        $model = JournalTransLine::findOne($id);
        if($model){
            $journal = JournalTrans::findOne($model->journal_trans_id);
            if($journal && $journal->status != JournalTrans::JOURNAL_TRANS_STATUS_CANCEL){
                $stock_type = 0;
                if($journal->stock_type_id == 1){
                    $stock_type = 2; // In -> Reverse with Out
                }else if($journal->stock_type_id == 2){
                    $stock_type = 1; // Out -> Reverse with In
                }
                
                // FORCE reversal even if stock is low for adjusting-in corrections
                $this->calStock($model->product_id, $stock_type, $model->warehouse_id, $model->qty, $journal->trans_type_id, true);
                
                // Record Reversal instead of deleting
                $model_stock_trans = new \common\models\StockTrans();
                $model_stock_trans->trans_date = date('Y-m-d H:i:s');
                $model_stock_trans->journal_trans_id = $journal->id;
                
                $new_trans_type_id = $journal->trans_type_id;
                if($journal->trans_type_id == 3 || $journal->trans_type_id == 4){
                    $new_trans_type_id = \common\models\JournalTrans::TYPE_SALE_CANCELED;
                }else if($journal->trans_type_id == 5 || $journal->trans_type_id == 6){
                    $new_trans_type_id = \common\models\JournalTrans::TYPE_LOAN_CANCELED;
                }else if($journal->trans_type_id == 7 || $journal->trans_type_id == 8){
                    $new_trans_type_id = \common\models\JournalTrans::TYPE_SEND_CANCELED;
                }else if($journal->trans_type_id == 9){
                    $new_trans_type_id = \common\models\JournalTrans::TYPE_DROP_CANCELED;
                }else if($journal->trans_type_id == 10){
                    $new_trans_type_id = \common\models\JournalTrans::TYPE_ADJUST_IN_CANCELED;
                }
                
                $model_stock_trans->trans_type_id = $new_trans_type_id;
                $model_stock_trans->product_id = $model->product_id;
                $model_stock_trans->qty = (int)$model->qty;
                $model_stock_trans->warehouse_id = $model->warehouse_id;
                $model_stock_trans->stock_type_id = $stock_type;
                $model_stock_trans->line_price = $model->line_price;
                $model_stock_trans->remark = 'Reversal/Delete/Update';
                $model_stock_trans->created_by = \Yii::$app->user->id;
                $model_stock_trans->save(false);
            }
        }
    }

    /**
     * Finds the JournalTrans model based on its primary key value.
     * If the model is not found, a 404 HTTP exception will be thrown.
     * @param integer $id
     * @return JournalTrans the loaded model
     * @throws NotFoundHttpException if the model cannot be found
     */
    protected function findModel($id)
    {
        if (($model = JournalTrans::findOne($id)) !== null) {
            return $model;
        }

        throw new NotFoundHttpException('The requested page does not exist.');
    }

    public function calStock($product_id, $stock_type_id, $warehouse_id, $qty, $activity_type, $force = false)
    {
        if ($activity_type == JournalTrans::TYPE_DROP) {
            return true;
        }
        $qty = (float)$qty;
        if (!$product_id || !$stock_type_id || $qty <= 0) {
            return false;
        }

        // === Stock Out (2) ===
        if ($stock_type_id == 2) {
            \Yii::$app->db->createCommand("SELECT 1 FROM stock_sum WHERE product_id = :pid AND warehouse_id = :wid FOR UPDATE", [':pid' => $product_id, ':wid' => $warehouse_id])->queryAll();
            $model = \common\models\StockSum::find()
                ->where(['product_id' => $product_id, 'warehouse_id' => $warehouse_id])
                ->one();

            // Allow negative stock on FORCE (reversals)
            if ($model && ($force || $model->qty >= $qty)) {
                $old_qty = clone $model;
                $model->qty -= $qty;
                if (in_array($activity_type, [5, 6, 7, 8])) { // ยืม (5), คืนยืม (6), ส่งช่าง (7), คืนช่าง (8)
                    $model->reserv_qty += $qty;
                }
                $model->updated_at = date('Y-m-d H:i:s');
                if ($model->save(false)) {
                    \Yii::info("StockOut(Act:{$activity_type}): PID:{$product_id} WH:{$warehouse_id} | Qty: {$old_qty->qty} -> {$model->qty} | Resv: {$old_qty->reserv_qty} -> {$model->reserv_qty} | User:" . \Yii::$app->user->id, 'stock-calc');
                    $this->updateProductStock($product_id);
                }
                return true;
            }
            return false;
        }

        // === Stock In (1) ===
        if ($stock_type_id == 1) {
            // 1. เพิ่ม qty ในคลังที่ระบุ
            \Yii::$app->db->createCommand("SELECT 1 FROM stock_sum WHERE product_id = :pid AND warehouse_id = :wid FOR UPDATE", [':pid' => $product_id, ':wid' => $warehouse_id])->queryAll();
            $model = \common\models\StockSum::find()
                ->where(['product_id' => $product_id, 'warehouse_id' => $warehouse_id])
                ->one();

            if (!$model) {
                $model = new \common\models\StockSum();
                $model->product_id = $product_id;
                $model->warehouse_id = $warehouse_id;
                $model->qty = 0;
                $model->reserv_qty = 0;
            }
            $old_qty = clone $model;
            $model->qty += $qty;
            $model->updated_at = date('Y-m-d H:i:s');
            
            if ($model->save(false)) {
                \Yii::info("StockIn(Act:{$activity_type}): PID:{$product_id} WH:{$warehouse_id} | Qty: {$old_qty->qty} -> {$model->qty} | Resv: {$old_qty->reserv_qty} (Before drain) | User:" . \Yii::$app->user->id, 'stock-calc');
                // 2. จัดการ reserv_qty สำหรับกิจกรรมที่เกี่ยวข้องกับการคืนหรือยกเลิก (5, 6, 7, 8)
                if (in_array($activity_type, [5, 6, 7, 8])) {
                    $remaining_to_reduce = $qty;
                    
                    // ลดจากคลังปัจจุบันก่อน (ถ้ามี)
                    if ($model->reserv_qty > 0) {
                        $take = min($remaining_to_reduce, $model->reserv_qty);
                        $model->reserv_qty -= $take;
                        $remaining_to_reduce -= $take;
                        $model->save(false);
                    }
                    
                    // ถ้ายังเหลือยอดที่ต้องลด ให้หาจากคลังอื่นของสินค้านี้
                    if ($remaining_to_reduce > 0) {
                        \Yii::$app->db->createCommand("SELECT 1 FROM stock_sum WHERE product_id = :pid AND reserv_qty > 0 FOR UPDATE", [':pid' => $product_id])->queryAll();
                        $other_models = \common\models\StockSum::find()
                            ->where(['product_id' => $product_id])
                            ->andWhere(['>', 'reserv_qty', 0])
                            ->all();
                        foreach ($other_models as $om) {
                            if ($remaining_to_reduce <= 0) break;
                            $take = min($remaining_to_reduce, $om->reserv_qty);
                            $om->reserv_qty -= $take;
                            $remaining_to_reduce -= $take;
                            $om->updated_at = date('Y-m-d H:i:s');
                            $om->save(false);
                        }
                    }
                }
                
                $this->updateProductStock($product_id);
                return true;
            }
        }

        return false;
    }

    public function updateProductPrice($product_id, $new_price = 0, $new_cost = 0){
        if($product_id){
            $cost_avg = \backend\models\Product::recalculateCostAvg($product_id);

            $model = \backend\models\Product::find()->where(['id'=>$product_id])->one();
            if($model){
                if ($new_price > 0) {
                    $model->sale_price = $new_price;
                }
                if ($new_cost > 0) {
                    $model->cost_price = $new_cost;
                } elseif ((float)$model->cost_price <= 0 && $cost_avg > 0) {
                    $model->cost_price = $cost_avg;
                }
                $model->cost_avg = $cost_avg;
                $model->save(false);
            }
        }
        return true;
    }


    public function calStockReturnFixProduct($product_id, $stock_type_id, $warehouse_id, $qty, $activity_type, $original_product_id, $original_warehouse_id, $journal_trans_id = null)
    {
        if ($product_id && $stock_type_id && $qty) {
            if ($stock_type_id == 1) { // stock in
                if ($activity_type == 8) { // คืนช่าง
                    if ((int)$original_product_id == (int)$product_id) { // same product
                        // StockTrans is already recorded by the caller (actionAddreturnproduct)
                        \Yii::$app->db->createCommand("SELECT 1 FROM stock_sum WHERE product_id = :pid AND warehouse_id = :wid FOR UPDATE", [':pid' => $product_id, ':wid' => $warehouse_id])->queryAll();
                        $model = \common\models\StockSum::find()->where(['product_id' => $product_id, 'warehouse_id' => $warehouse_id])->one();
                        if ($model) {
                            $model->qty += $qty;
                            if ($model->reserv_qty >= ($qty)) { // remove reserve qty
                                $model->reserv_qty = ($model->reserv_qty - $qty);
                            }
                            if ($model->save(false)) {
                                $this->updateProductStock($product_id);
                            }
                        } else {
                            $model = new \common\models\StockSum();
                            $model->product_id = $product_id;
                            $model->warehouse_id = $warehouse_id;
                            $model->qty = $qty;
                            $model->reserv_qty = 0;
                            $model->updated_at = date('Y-m-d H:i:s');
                            if ($model->save(false)) {
                                \Yii::$app->db->createCommand("SELECT 1 FROM stock_sum WHERE product_id = :pid AND reserv_qty > 0 FOR UPDATE", [':pid' => $product_id])->queryAll();
                                $model_update_reserve = \common\models\StockSum::find()->where(['product_id' => $product_id])->andWhere(['>', 'reserv_qty', 0])->all();
                                if ($model_update_reserve) {
                                    $remaining_to_reduce = $qty;
                                    foreach ($model_update_reserve as $model_reserve) {
                                        if ($remaining_to_reduce <= 0) break;
                                        $take = min($remaining_to_reduce, $model_reserve->reserv_qty);
                                        $model_reserve->reserv_qty -= $take;
                                        $remaining_to_reduce -= $take;
                                        $model_reserve->save(false);
                                    }
                                }
                                $this->updateProductStock($product_id);
                            }
                        }
                    } else {
                        // For different product, we record the NEW product stock here
                        $model_trans = new \backend\models\Stocktrans();
                        $model_trans->product_id = $product_id;
                        $model_trans->trans_date = date('Y-m-d H:i:s');
                        $model_trans->trans_type_id = 8; // Return/Fix
                        $model_trans->qty = $qty;
                        $model_trans->warehouse_id = $warehouse_id;
                        $model_trans->status = 1;
                        $model_trans->stock_type_id = 1; // IN
                        if ($journal_trans_id) {
                            $model_trans->journal_trans_id = $journal_trans_id;
                        }
                        $cost = \backend\models\Product::findCostAvgPrice($product_id);
                        $model_trans->line_price = $cost;
                        if ($model_trans->save(false)) {
                            // Drain reserv_qty from original product
                            $remaining_to_reduce = $qty;
                            \Yii::$app->db->createCommand("SELECT 1 FROM stock_sum WHERE product_id = :pid AND warehouse_id = :wid FOR UPDATE", [':pid' => $original_product_id, ':wid' => $original_warehouse_id])->queryAll();
                            $model = \common\models\StockSum::find()->where(['product_id' => $original_product_id, 'warehouse_id' => $original_warehouse_id])->one(); // หักยอดจองสินค้าต้นฉบับ
                            if ($model && $model->reserv_qty > 0) {
                                $take = min($remaining_to_reduce, $model->reserv_qty);
                                $model->reserv_qty -= $take;
                                $remaining_to_reduce -= $take;
                                $model->save(false);
                            }
                            if ($remaining_to_reduce > 0) {
                                \Yii::$app->db->createCommand("SELECT 1 FROM stock_sum WHERE product_id = :pid AND reserv_qty > 0 FOR UPDATE", [':pid' => $original_product_id])->queryAll();
                                $other_models = \common\models\StockSum::find()->where(['product_id' => $original_product_id])->andWhere(['>', 'reserv_qty', 0])->all();
                                foreach ($other_models as $om) {
                                    if ($remaining_to_reduce <= 0) break;
                                    $take = min($remaining_to_reduce, $om->reserv_qty);
                                    $om->reserv_qty -= $take;
                                    $remaining_to_reduce -= $take;
                                    $om->save(false);
                                }
                            }
                            if (true) {
                                    $this->updateProductStock($original_product_id); // update stock qty

                                    \Yii::$app->db->createCommand("SELECT 1 FROM stock_sum WHERE product_id = :pid AND warehouse_id = :wid FOR UPDATE", [':pid' => $product_id, ':wid' => $warehouse_id])->queryAll();
                                    $modelx = \common\models\StockSum::find()->where(['product_id' => $product_id, 'warehouse_id' => $warehouse_id])->one(); // ตรวจสอบสต๊อกสินค้าใหม่
                                    if ($modelx) { // ถ้ามีเพิ่มยอด
                                        $modelx->qty += $qty;
                                        if ($modelx->save(false)) {
                                            $this->updateProductStock($product_id);
                                        }
                                    } else { //ไม่มีก็เพิ่มสต๊อกใน warehouse ใหม่
                                        $modelx = new \common\models\StockSum();
                                        $modelx->product_id = $product_id;
                                        $modelx->warehouse_id = $warehouse_id;
                                        $modelx->qty = $qty;
                                        $modelx->reserv_qty = 0;
                                        $modelx->updated_at = date('Y-m-d H:i:s');
                                        if ($modelx->save(false)) {
                                            $this->updateProductStock($product_id);
                                        }
                                    }
                                }
                            }
                        }
                    }
                }
            }
        }

    function updateProductStock($product_id)
    {
        if ($product_id) {
            $total_stock = \backend\models\Stocksum::find()
                ->where(['product_id' => $product_id])
                ->sum('qty + COALESCE(reserv_qty, 0)');

            \backend\models\Product::updateAll(
                ['stock_qty' => $total_stock > 0 ? $total_stock : 0],
                ['id' => $product_id]
            );
        }
    }

    /**
     * Function to create multiple models
     */
    protected function createMultiple($modelClass, $multipleModels = [])
    {
        $model = new $modelClass;
        $formName = $model->formName();
        $post = Yii::$app->request->post($formName);
        $models = [];

        if (!empty($multipleModels)) {
            $keys = array_keys(ArrayHelper::map($multipleModels, 'id', 'id'));
            $multipleModels = array_combine($keys, $multipleModels);
        }

        if ($post && is_array($post)) {
            foreach ($post as $i => $item) {
                if (isset($item['id']) && !empty($item['id']) && isset($multipleModels[$item['id']])) {
                    $models[] = $multipleModels[$item['id']];
                } else {
                    $models[] = new $modelClass;
                }
            }
        }

        unset($model, $formName, $post);

        return $models;
    }

    public function actionAddreturnproduct()
    {
        $request = \Yii::$app->request;
        $product_id = $request->post('product_id', []);
        $journal_trans_id = $request->post('journal_trans_id');
        $qty = $request->post('return_qty', []);
        $remark = $request->post('return_remark', []);
        $return_to_type = $request->post('return_to_type', []);
        $trans_type_id = $request->post('trans_type_id');
        $return_to_warehouse = $request->post('return_to_warehouse', []);
        $original_warehouse = $request->post('warehouse_id', []);
        $return_to_product = $request->post('return_to_product', []);
        $has_return_selector = (int)$request->post('has_return_selector', 0);
        $return_selected = $request->post('return_selected', []);
        $submit_token = $request->post('submit_token');

        if ($journal_trans_id && $qty && $trans_type_id && $return_to_warehouse != null) {
            if ($product_id != null && $qty != null) {
                if ($has_return_selector === 1 && (!is_array($return_selected) || empty($return_selected))) {
                    \Yii::$app->session->setFlash('error', 'กรุณาเลือกรายการที่ต้องการคืนอย่างน้อย 1 รายการ');
                    return $this->redirect(['journaltrans/view', 'id' => $journal_trans_id]);
                }

                $check_has_warehouse = 0;
                foreach ($product_id as $i => $pid) {
                    if ($has_return_selector === 1 && empty($return_selected[$i])) {
                        continue;
                    }
                    $qtyVal = isset($qty[$i]) ? (float)$qty[$i] : 0;
                    $whVal = $return_to_warehouse[$i] ?? null;
                    if ($qtyVal > 0 && !empty($whVal) && (int)$whVal > 0) {
                        $check_has_warehouse += 1;
                    }
                }
                if ($check_has_warehouse > 0) {
                    $lockKey = 'watchstock_return_' . (int)$journal_trans_id;
                    if (!$this->acquireActionLock($lockKey, 10)) {
                        \Yii::$app->session->setFlash('error', 'ระบบกำลังประมวลผลรายการคืนของเอกสารนี้อยู่ กรุณารอสักครู่');
                        return $this->redirect(['journaltrans/view', 'id' => $journal_trans_id]);
                    }

                    try {
                        if (!$this->consumeSubmitToken($submit_token)) {
                            \Yii::$app->session->setFlash('warning', 'รายการคืนนี้ถูกบันทึกไปแล้ว (ระบบป้องกันการทำรายการซ้ำ)');
                            return $this->redirect(['journaltrans/view', 'id' => $journal_trans_id]);
                        }

                        $transaction = \Yii::$app->db->beginTransaction();
                        try {
                            // Lock the original journal_trans to prevent concurrent returns
                            \Yii::$app->db->createCommand("SELECT 1 FROM journal_trans WHERE id = :id FOR UPDATE", [':id' => $journal_trans_id])->queryAll();
                            $original_trans = \backend\models\JournalTrans::find()->where(['id' => $journal_trans_id])->limit(1)->one();
                            if (!$original_trans) {
                                throw new \Exception("ไม่พบเอกสารอ้างอิง");
                            }
                            if ((int)$original_trans->status === 3) {
                                throw new \Exception("เอกสารนี้รับคืนสินค้าครบแล้ว ไม่สามารถทำรายการคืนซ้ำได้");
                            }
                            if ((int)$original_trans->status === \backend\models\JournalTrans::JOURNAL_TRANS_STATUS_CANCEL) {
                                throw new \Exception("เอกสารนี้ถูกยกเลิกไปแล้ว ไม่สามารถทำรายการคืนได้");
                            }

                            // Aggregate quantities per product to handle duplicate rows in the same request
                            $validating_qtys = [];
                            foreach ($product_id as $i => $pid) {
                                if ($has_return_selector === 1 && empty($return_selected[$i])) {
                                    continue;
                                }
                                $qtyVal = isset($qty[$i]) ? (float)$qty[$i] : 0;
                                if ($qtyVal <= 0) {
                                    continue;
                                }
                                $whVal = $return_to_warehouse[$i] ?? null;
                                if (empty($whVal) || (int)$whVal <= 0) {
                                    throw new \Exception("กรุณาเลือกคลังสินค้าที่ต้องการรับคืนให้ครบถ้วน");
                                }
                                if (!isset($validating_qtys[$pid])) {
                                    $validating_qtys[$pid] = 0;
                                }
                                $validating_qtys[$pid] += $qtyVal;
                            }

                            if (empty($validating_qtys)) {
                                throw new \Exception("กรุณาระบุจำนวนสินค้าที่ต้องการคืน");
                            }

                            // Validate quantities before processing
                            foreach ($validating_qtys as $pid => $total_qty_to_return) {
                                $borrowed_qty = \common\models\JournalTransLine::find()
                                    ->where(['journal_trans_id' => $journal_trans_id, 'product_id' => $pid])
                                    ->andWhere(['or', ['status' => null], ['!=', 'status', 300]])
                                    ->sum('qty') ?: 0;

                                // EXCLUDE CANCELLED RETURNS (NULL-safe)
                                $already_returned_qty = \common\models\JournalTransLine::find()
                                    ->alias('l')
                                    ->innerJoin('journal_trans t', 't.id = l.journal_trans_id')
                                    ->where(['l.journal_trans_ref_id' => $journal_trans_id, 'l.product_id' => $pid])
                                    ->andWhere(['or', ['l.status' => null], ['!=', 'l.status', 300]])
                                    ->andWhere(['or', ['t.status' => null], ['!=', 't.status', \backend\models\JournalTrans::JOURNAL_TRANS_STATUS_CANCEL]])
                                    ->sum('l.qty') ?: 0;

                                if (($already_returned_qty + $total_qty_to_return) > $borrowed_qty) {
                                    throw new \Exception("จำนวนคืนเกินกว่าจำนวนที่ยืม/ส่งช่าง (คืนแล้ว: $already_returned_qty, กำลังคืน: $total_qty_to_return, ยืม/ส่งช่าง: $borrowed_qty)");
                                }
                            }

                            $model = new \backend\models\JournalTrans();
                            $model->trans_date = date('Y-m-d H:i:s');
                            $model->journal_no = $model::generateJournalNoNew($trans_type_id);
                            $model->remark = '';
                            $model->trans_type_id = $trans_type_id; // 8 = คืนสินค้าช่าง, 6 = คืนยืม
                            $model->status = 3;
                            $model->stock_type_id = 1; // 1 เข้า, 2 ออก
                            $model->trans_ref_id = $journal_trans_id;

                            $returned_total_qty = 0;
                            if ($model->save(false)) {
                                foreach ($product_id as $i => $pid) {
                                    if ($has_return_selector === 1 && empty($return_selected[$i])) {
                                        continue;
                                    }
                                    $qtyVal = isset($qty[$i]) ? (float)$qty[$i] : 0;
                                    $whVal = $return_to_warehouse[$i] ?? null;
                                    $remarkVal = $remark[$i] ?? '';
                                    $returnToTypeVal = $return_to_type[$i] ?? null;
                                    $returnToProductVal = $return_to_product[$i] ?? null;
                                    $originalWhVal = $original_warehouse[$i] ?? null;

                                    // ข้ามถ้าไม่มี qty หรือ warehouse
                                    if ($qtyVal <= 0 || empty($whVal) || (int)$whVal <= 0) {
                                        continue;
                                    }

                                    // JournalTransLine
                                    $model_line = new \common\models\JournalTransLine();
                                    $model_line->journal_trans_id = $model->id;
                                    $model_line->product_id = $pid;
                                    $model_line->qty = $qtyVal;
                                    $model_line->remark = $remarkVal;
                                    $model_line->warehouse_id = $whVal;
                                    $model_line->return_to_type = $returnToTypeVal;
                                    $model_line->journal_trans_ref_id = $journal_trans_id;
                                    $model_line->status = \common\models\JournalTransLine::STATUS_ACTIVE;

                                    $cost = \backend\models\Product::findCostAvgPrice($pid);
                                    $model_line->line_price = $cost;
                                    $model_line->cost_price = $cost;

                                    if ($model_line->save(false)) {
                                        $returned_total_qty += $qtyVal;

                                        $is_transform = ($trans_type_id == 8 && (!empty($returnToProductVal) || (!empty($remarkVal) && empty($returnToProductVal))));

                                        $save_stock_trans = true;
                                        if ($is_transform) {
                                            $save_stock_trans = false; // Do not save IN trans for original product if transforming to new product
                                        }

                                        if ($save_stock_trans) {
                                            // StockTrans for original product
                                            $model_stock_trans = new \common\models\StockTrans();
                                            $model_stock_trans->trans_date = date('Y-m-d H:i:s');
                                            $model_stock_trans->trans_type_id = $trans_type_id;
                                            $model_stock_trans->product_id = $pid;
                                            $model_stock_trans->journal_trans_id = $model->id;
                                            $model_stock_trans->qty = $qtyVal;
                                            $model_stock_trans->remark = $remarkVal;
                                            $model_stock_trans->stock_type_id = 1;
                                            $model_stock_trans->warehouse_id = $whVal;
                                            $model_stock_trans->line_price = $cost;
                                            $model_stock_trans->created_by = \Yii::$app->user->id;
                                            $model_stock_trans->save(false);
                                        }

                                        if ($trans_type_id == 6) {
                                            // คืนจากยืม
                                            $this->calStock($pid, 1, $whVal, $qtyVal, $trans_type_id);
                                            $this->calForupdateTransLine($journal_trans_id, $pid);
                                        }

                                        if ($trans_type_id == 8) {
                                            // คืนส่งช่าง
                                            if (empty($returnToProductVal) && !empty($remarkVal)) {
                                                // คืนแล้วสร้าง product ใหม่
                                                $this->crateNewProductFromWatchMaker($pid, $remarkVal, $whVal, $qtyVal, $originalWhVal, $model->id);
                                                $this->calForupdateTransLine($journal_trans_id, $pid);
                                            } elseif (!empty($returnToProductVal)) {
                                                // คืนเข้าของที่ระบุ
                                                $this->calStockReturnFixProduct($returnToProductVal, 1, $whVal, $qtyVal, $trans_type_id, $pid, $originalWhVal, $model->id);
                                                $this->calForupdateTransLineFixProduct($journal_trans_id, $returnToProductVal, $pid);
                                            } else {
                                                // คืนตาม product เดิม
                                                $this->calStock($pid, 1, $whVal, $qtyVal, $trans_type_id, $model->id);
                                                $this->calForupdateTransLine($journal_trans_id, $pid);
                                            }
                                        }

                                        // Update balance for this line
                                        $balance = $this->getStockBalance($pid);
                                        $model_line->balance = $balance;
                                        $model_line->save(false);
                                    }
                                }
                                \backend\models\JournalTrans::updateAll(['qty' => $returned_total_qty], ['id' => $model->id]);
                                $this->calForcomplete($journal_trans_id, $model->id);
                            }

                            $total_borrowed = (float)(\common\models\JournalTransLine::find()
                                ->where(['journal_trans_id' => $journal_trans_id])
                                ->andWhere(['or', ['status' => null], ['!=', 'status', 300]])
                                ->sum('qty') ?: 0);
                            $total_returned = (float)(\common\models\JournalTransLine::find()
                                ->alias('l')
                                ->innerJoin('journal_trans t', 't.id = l.journal_trans_id')
                                ->where(['l.journal_trans_ref_id' => $journal_trans_id])
                                ->andWhere(['or', ['l.status' => null], ['!=', 'l.status', 300]])
                                ->andWhere(['or', ['t.status' => null], ['!=', 't.status', \backend\models\JournalTrans::JOURNAL_TRANS_STATUS_CANCEL]])
                                ->sum('l.qty') ?: 0);
                            $remaining_doc_qty = max(0, $total_borrowed - $total_returned);

                            $transaction->commit();
                            if ($remaining_doc_qty <= 0) {
                                $returnMsg = "ดำเนินการคืนสินค้าและปรับปรุงสต๊อกเรียบร้อยแล้ว (เลขที่เอกสารรับคืน: {$model->journal_no}, จำนวนคืน " . number_format($returned_total_qty, 0) . " ชิ้น) — รับคืนครบทุกรายการแล้ว";
                            } else {
                                $returnMsg = "ดำเนินการคืนสินค้าและปรับปรุงสต๊อกเรียบร้อยแล้ว (เลขที่เอกสารรับคืน: {$model->journal_no}, จำนวนคืน " . number_format($returned_total_qty, 0) . " ชิ้น) — คงเหลือค้างคืนอีก " . number_format($remaining_doc_qty, 0) . " ชิ้น";
                            }
                            \Yii::$app->session->setFlash('success', $returnMsg);
                            \Yii::$app->session->setFlash('return-success', $returnMsg);
                        } catch (\Exception $e) {
                            $transaction->rollBack();
                            $this->releaseSubmitToken($submit_token);
                            \Yii::$app->session->setFlash('error', $e->getMessage());
                        }
                    } finally {
                        $this->releaseActionLock($lockKey);
                    }
                } else {
                    \Yii::$app->session->setFlash('error', 'กรุณาระบุจำนวนและเลือกคลังสินค้าที่ต้องการรับคืนให้ครบถ้วน');
                }
            }
        }
        return $this->redirect(['journaltrans/view', 'id' => $journal_trans_id]);
    }

    function calForupdateTransLine($journal_trans_id, $product_id)
    {
        // qty ที่ถูกยืม
        $borrow_qty = \common\models\JournalTransLine::find()
            ->where(['journal_trans_id' => $journal_trans_id, 'product_id' => $product_id])
            ->andWhere(['or', ['status' => null], ['!=', 'status', 300]])
            ->sum('qty');

        if ($borrow_qty === null) {
            return; // ถ้าไม่มี line ยืม ไม่ต้องทำอะไร
        }

        // qty ที่คืนมาแล้ว (ไม่รวมรายการที่ยกเลิก, NULL-safe)
        $return_qty = \common\models\JournalTransLine::find()
            ->alias('l')
            ->innerJoin('journal_trans t', 't.id = l.journal_trans_id')
            ->where(['l.journal_trans_ref_id' => $journal_trans_id, 'l.product_id' => $product_id])
            ->andWhere(['or', ['l.status' => null], ['!=', 'l.status', 300]])
            ->andWhere(['or', ['t.status' => null], ['!=', 't.status', \backend\models\JournalTrans::JOURNAL_TRANS_STATUS_CANCEL]])
            ->sum('l.qty');

        if ($return_qty === null) {
            $return_qty = 0;
        }

        // ถ้าคืนครบแล้ว → ปรับสถานะ complete
        if ($return_qty >= $borrow_qty) {
            $trans_lines = \common\models\JournalTransLine::find()
                ->where(['journal_trans_id' => $journal_trans_id, 'product_id' => $product_id])
                ->andWhere(['or', ['status' => null], ['!=', 'status', 300]])
                ->all();

            foreach ($trans_lines as $trans_line) {
                $trans_line->status = 1; // complete
                $trans_line->save(false);
            }
        }
    }

    function calForupdateTransLineFixProduct($journal_trans_id, $product_id, $original_product_id)
    {
        // qty ที่ถูกยืม (จาก original product)
        $borrow_qty = \common\models\JournalTransLine::find()
            ->where(['journal_trans_id' => $journal_trans_id, 'product_id' => $original_product_id])
            ->andWhere(['or', ['status' => null], ['!=', 'status', 300]])
            ->sum('qty');

        if ($borrow_qty === null) {
            return;
        }

        // qty ที่คืน (นับตาม original product เช่นกัน และไม่รวมรายการที่ยกเลิก, NULL-safe)
        $return_qty = \common\models\JournalTransLine::find()
            ->alias('l')
            ->innerJoin('journal_trans t', 't.id = l.journal_trans_id')
            ->where(['l.journal_trans_ref_id' => $journal_trans_id, 'l.product_id' => $original_product_id])
            ->andWhere(['or', ['l.status' => null], ['!=', 'l.status', 300]])
            ->andWhere(['or', ['t.status' => null], ['!=', 't.status', \backend\models\JournalTrans::JOURNAL_TRANS_STATUS_CANCEL]])
            ->sum('l.qty');

        if ($return_qty === null) {
            $return_qty = 0;
        }

        if ($return_qty >= $borrow_qty) {
            $trans_lines = \common\models\JournalTransLine::find()
                ->where(['journal_trans_id' => $journal_trans_id, 'product_id' => $original_product_id])
                ->andWhere(['or', ['status' => null], ['!=', 'status', 300]])
                ->all();

            foreach ($trans_lines as $trans_line) {
                $trans_line->status = 1; // complete
                $trans_line->save(false);
            }
        }
    }



    function calForcomplete($journal_trans_origin_id, $journal_return_id)
    {
        if ($journal_trans_origin_id && $journal_return_id) {
            $return_sum = \common\models\JournalTransLine::find()
                ->alias('l')
                ->innerJoin('journal_trans t', 't.id = l.journal_trans_id')
                ->where(['l.journal_trans_ref_id' => $journal_trans_origin_id])
                ->andWhere(['or', ['l.status' => null], ['!=', 'l.status', 300]])
                ->andWhere(['or', ['t.status' => null], ['!=', 't.status', \backend\models\JournalTrans::JOURNAL_TRANS_STATUS_CANCEL]])
                ->sum('l.qty') ?: 0; // จำนวนคืนทั้งหมด (ไม่รวมที่ยกเลิก)
            $trans_sum = \common\models\JournalTransLine::find()
                ->where(['journal_trans_id' => $journal_trans_origin_id])
                ->andWhere(['or', ['status' => null], ['!=', 'status', 300]])
                ->sum('qty') ?: 0; // จำนวนยืมทั้งหมด
            if ($trans_sum > 0 && $return_sum >= $trans_sum) {
                $model = \backend\models\JournalTrans::findOne($journal_trans_origin_id);
                if ($model) {
                    $model->status = 3; // trans complete
                    $model->save(false);
                }
            }
        }
    }

    function actionGetwarehouseproduct()
    {
        $html = '';
        $id = \Yii::$app->request->post('id');
        if ($id) {
            $model_stock_sum = \common\models\StockSum::find()->where(['product_id' => $id])->all();
            if ($model_stock_sum) {
                $html .= '<option value="-1">--เลือกคลัง--</option>';
                foreach ($model_stock_sum as $model) {
                    if($model->qty <=0)continue;
                    $html .= '<option value="' . $model->warehouse_id . '">' . \backend\models\Warehouse::findName($model->warehouse_id) . '</option>';
                }
            }
        }
        echo $html;
    }

    function actionGetproductonhand()
    {
        $onhand = [];
        $product_id = \Yii::$app->request->post('product_id');
        $warehouse_id = \Yii::$app->request->post('warehouse_id');
        if ($product_id && $warehouse_id) {
            $qty = $this->getStockOnHand($product_id, $warehouse_id);
            $product_sale_price = \backend\models\Product::findSalePrice($product_id);
            $product_cost_avg_price = \backend\models\Product::findCostAvgPrice($product_id);
            array_push($onhand, ['stock_qty' => $qty, 'sale_price' => $product_sale_price, 'cost_avg_price' => $product_cost_avg_price]);
        }
        return json_encode($onhand);
    }

    private function getStockOnHand($product_id, $warehouse_id)
    {
        $model_stock_sum = \common\models\StockSum::find()->where(['product_id' => $product_id, 'warehouse_id' => $warehouse_id])->one();
        if ($model_stock_sum) {
            $qty = (float)$model_stock_sum->qty;
            return $qty > 0 ? $qty : 0;
        }
        return 0;
    }

    public function crateNewProductFromWatchMaker($product_id, $new_description, $warehouse_id, $qty, $original_warehouse, $journal_trans_id = null)
    {

        $model = \backend\models\Product::findOne($product_id);
        if ($model) {
            $model_new = new \backend\models\Product();
            $model_new->name = $model->name;
            $model_new->description = $new_description; // new description for new product
            $model_new->cost_price = $model->cost_price;
            $model_new->product_group_id = $model->product_group_id;
            $model_new->brand_id = $model->brand_id;
            $model_new->unit_id = $model->unit_id;
            $model_new->status = $model->status;
            $model_new->product_type_id = $model->product_type_id;
            $model_new->type_id = $model->type_id;
            if ($model_new->save()) {

                if ($warehouse_id != null) {

                    $model_trans = new \backend\models\Stocktrans();
                    $model_trans->product_id = $model_new->id;
                    $model_trans->trans_date = date('Y-m-d H:i:s');
                    $model_trans->trans_type_id = 8; // Change to 8 to match return fix
                    $model_trans->qty = $qty;
                    $model_trans->warehouse_id = $warehouse_id;
                    $model_trans->stock_type_id = 1; // Explicitly set to IN
                    $model_trans->status = 1;
                    if ($journal_trans_id) {
                        $model_trans->journal_trans_id = $journal_trans_id;
                    }
                    if ($model_trans->save(false)) {
                        $model_trans->line_price = $model_new->cost_price > 0 ? $model_new->cost_price : $model_new->cost_avg;
                        $model_trans->save(false);
                        $model_sum = \backend\models\Stocksum::find()->where(['product_id' => $model_new->id, 'warehouse_id' => $warehouse_id])->one();
                        if ($model_sum) { // กลับเข้าคลังเดิม
                            $model_sum->qty = $qty;
                            $model_sum->reserv_qty = 0;
                            if ($model_sum->save(false)) {
                                $model_delete_reserve = \backend\models\Stocksum::find()->where(['product_id' => $product_id, 'warehouse_id' => $original_warehouse])->andWhere(['>=', 'reserv_qty', '0'])->one();
                                if ($model_delete_reserve) {
                                    $model_delete_reserve->reserv_qty -= $qty; // reduce reserve instead of clearing to 0 to handle partial returns
                                    if ($model_delete_reserve->reserv_qty < 0) $model_delete_reserve->reserv_qty = 0;
                                    $model_delete_reserve->save(false);
                                }
                            }
                        } else { // กลับเข้าคลังใหม่ และเคลียร์ยอดจองคลังเดิม
                            $model_sum = new \backend\models\Stocksum();
                            $model_sum->product_id = $model_new->id;
                            $model_sum->warehouse_id = $warehouse_id;
                            $model_sum->qty = $qty;
                            $model_sum->reserv_qty = 0;
                            if ($model_sum->save(false)) {
                                $model_delete_reserve = \backend\models\Stocksum::find()->where(['product_id' => $product_id, 'warehouse_id' => $original_warehouse])->andWhere(['>=', 'reserv_qty', '0'])->one();
                                if ($model_delete_reserve) {
                                    $model_delete_reserve->reserv_qty -= $qty; // reduce reserve instead of clearing to 0 to handle partial returns
                                    if ($model_delete_reserve->reserv_qty < 0) $model_delete_reserve->reserv_qty = 0;
                                    $model_delete_reserve->save(false);
                                }
                            }
                        }
                    }

                    $this->updateProductStock($model_new->id); // update new product stock

                    $this->updateProductStock($product_id); // update old product stock

                }
            }
        }
    }

    public function actionGetProductInfo()
    {
        \Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;

        $request = \Yii::$app->request;

        // ถ้าขอข้อมูลสินค้าทั้งหมดสำหรับ autocomplete
        if ($request->get('action') === 'get-all-products') {
            $products = \backend\models\Product::find()
                ->where(['status' => 1])
         //       ->andFilterWhere(['>', 'stock_qty', 0])
                ->all();

            $result = [];
            foreach ($products as $product) {
                $result[] = [
                    'id' => $product->id,
                    'name' => $product->description,
                    'code' => $product->name ?? '',
                    'price' => $product->sale_price ?? 0,
                    'display' => $product->name . ($product->description ? ' (' . $product->description . ')' : ''),
                    'unit_id' => $product->unit_id,
                    'unit_name' => \backend\models\Unit::findName($product->unit_id),
                ];
            }

            return $result;
        }

        // ถ้าขอข้อมูลสินค้าเฉพาะ ID (สำหรับการเลือกสินค้า)
        $id = $request->get('id');
        if ($id) {
            $product = \backend\models\Product::find()->where(['id' => $id])->andFilterWhere(['>', 'stock_qty', 0])->one();
            if ($product) {
                return [
                    'id' => $product->id,
                    'product_name' => $product->name,
                    'name' => $product->name,
                    'code' => $product->code ?? '',
                    'price' => $product->sale_price ?? 0,
                    'display' => $product->code . ($product->name ? ' (' . $product->name . ')' : '')
                ];
            }
        }

        return ['error' => 'Product not found'];
    }

    public function actionCancel($id)
    {
        $res = 0;
        if ($id) {
            $lockKey = 'watchstock_cancel_' . (int)$id;
            if (!$this->acquireActionLock($lockKey, 10)) {
                \Yii::$app->session->setFlash('msg-error', 'ระบบกำลังดำเนินการยกเลิกรายการนี้อยู่ กรุณารอสักครู่');
                return $this->redirect(['view', 'id' => $id]);
            }

            try {
                $transaction = \Yii::$app->db->beginTransaction();
                try {
                    \Yii::$app->db->createCommand("SELECT 1 FROM journal_trans WHERE id = :id FOR UPDATE", [':id' => $id])->queryAll();
                    $model = \backend\models\JournalTrans::find()->where(['id' => $id])->limit(1)->one();
                    if ($model) {
                        if ($model->status == JournalTrans::JOURNAL_TRANS_STATUS_CANCEL) {
                            $transaction->rollBack();
                            \Yii::$app->session->setFlash('msg-error', 'รายการนี้ถูกยกเลิกไปแล้ว');
                            return $this->redirect(['view', 'id' => $id]);
                        }

                        $model->status = JournalTrans::JOURNAL_TRANS_STATUS_CANCEL;
                        if ($model->save(false)) {
                            $model_line = JournalTransLine::find()->where(['journal_trans_id' => $id])
                                ->andWhere(['or', ['status' => null], ['!=', 'status', 300]])
                                ->all();
                            if ($model_line) {
                                foreach ($model_line as $value) {
                                    $model_sum = \backend\models\Stocksum::find()->where(['product_id' => $value->product_id, 'warehouse_id' => $value->warehouse_id])->one();
                                    if ($model_sum) {
                                        // Force stock type for Adjust In to prevent issues from bad legacy data
                                        $effective_stock_type = $model->stock_type_id;
                                        if ($model->trans_type_id == 10) $effective_stock_type = 1;

                                        if ($model->trans_type_id == 9) {
                                            // Dropship ไม่คืนสต๊อก
                                        } else if ($effective_stock_type == 2) { // stock out
                                            $old_qty_log = clone $model_sum;
                                            if ($model->trans_type_id == 5 || $model->trans_type_id == 7) {
                                                $model_sum->qty = (float)$model_sum->qty + (float)$value->qty;
                                                $model_sum->reserv_qty = (float)$model_sum->reserv_qty - (float)$value->qty;
                                            } else {
                                                $model_sum->qty = (float)$model_sum->qty + (float)$value->qty;
                                            }
                                            if ($model_sum->save(false)) {
                                                \Yii::info("CancelDoc(Act:{$model->trans_type_id}): PID:{$value->product_id} WH:{$value->warehouse_id} | Qty: {$old_qty_log->qty} -> {$model_sum->qty} | Resv: {$old_qty_log->reserv_qty} -> {$model_sum->reserv_qty} | User:" . \Yii::$app->user->id, 'stock-calc');
                                            }

                                        } else if ($effective_stock_type == 1) { // stock in
                                            $old_qty_log = clone $model_sum;
                                            if ($model->trans_type_id == 8 || $model->trans_type_id == 6) { // Return to mechanic or Return loan
                                                // Find original warehouse from original trans line
                                                $orig_line = \common\models\JournalTransLine::find()
                                                    ->where(['journal_trans_id' => $value->journal_trans_ref_id, 'product_id' => $value->product_id])
                                                    ->one();
                                                $orig_wh = $orig_line ? $orig_line->warehouse_id : $value->warehouse_id;
                                                
                                                // Check if there's a new product generated
                                                $new_prod_trans = \common\models\StockTrans::find()
                                                    ->where(['journal_trans_id' => $model->id, 'trans_type_id' => 8])
                                                    ->andWhere(['!=', 'product_id', $value->product_id])
                                                    ->andWhere(['qty' => $value->qty])
                                                    ->one();
                                                    
                                                if ($new_prod_trans) {
                                                    // Deduct from NEW product
                                                    $new_model_sum = \backend\models\Stocksum::find()
                                                        ->where(['product_id' => $new_prod_trans->product_id, 'warehouse_id' => $new_prod_trans->warehouse_id])->one();
                                                    if ($new_model_sum) {
                                                        $new_model_sum->qty -= (float)$value->qty;
                                                        $new_model_sum->save(false);
                                                        $this->updateProductStock($new_prod_trans->product_id);
                                                    }
                                                } else {
                                                    // Deduct from ORIGINAL product in RETURN warehouse
                                                    $model_sum->qty -= (float)$value->qty;
                                                    $model_sum->save(false);
                                                }
                                                
                                                // Add back reserv_qty to ORIGINAL product in ORIGINAL warehouse
                                                $orig_sum = \backend\models\Stocksum::find()
                                                    ->where(['product_id' => $value->product_id, 'warehouse_id' => $orig_wh])->one();
                                                if ($orig_sum) {
                                                    $orig_sum->reserv_qty += (float)$value->qty;
                                                    $orig_sum->save(false);
                                                }
                                            } else {
                                                $model_sum->qty = (float)$model_sum->qty - (float)$value->qty;
                                                $model_sum->save(false);
                                            }
                                        }

                                        // Skip standard save if it was already handled by the custom logic above
                                        if ($model->trans_type_id != 9) {
                                            if (!($effective_stock_type == 1 && ($model->trans_type_id == 8 || $model->trans_type_id == 6))) {
                                                if ($model_sum->save(false)) {
                                                    \Yii::info("CancelDoc(Act:{$model->trans_type_id}): PID:{$value->product_id} WH:{$value->warehouse_id} | Qty: {$old_qty_log->qty} -> {$model_sum->qty} | Resv: {$old_qty_log->reserv_qty} -> {$model_sum->reserv_qty} | User:" . \Yii::$app->user->id, 'stock-calc');
                                                }
                                            }
                                        }
                                        $res += 1;

                                            // --------------------------------
                                            //  RECORD STOCKTRANS FOR CANCEL
                                            // --------------------------------
                                            $model_stock_trans = new \common\models\StockTrans();
                                            $model_stock_trans->trans_date = date('Y-m-d H:i:s');
                                            $model_stock_trans->journal_trans_id = $model->id;
                                            $new_trans_type_id = $model->trans_type_id;
                                            if($model->trans_type_id == 3 || $model->trans_type_id == 4){
                                                $new_trans_type_id = \common\models\JournalTrans::TYPE_SALE_CANCELED;
                                            }else if($model->trans_type_id == 5 || $model->trans_type_id == 6){
                                                $new_trans_type_id = \common\models\JournalTrans::TYPE_LOAN_CANCELED;
                                            }else if($model->trans_type_id == 7 || $model->trans_type_id == 8){
                                                $new_trans_type_id = \common\models\JournalTrans::TYPE_SEND_CANCELED;
                                            }else if($model->trans_type_id == 9){
                                                $new_trans_type_id = \common\models\JournalTrans::TYPE_DROP_CANCELED;
                                            }else if($model->trans_type_id == 10){
                                                $new_trans_type_id = \common\models\JournalTrans::TYPE_ADJUST_IN_CANCELED;
                                            }
                                            $model_stock_trans->trans_type_id = $new_trans_type_id;
                                            $model_stock_trans->product_id = $value->product_id;
                                            $model_stock_trans->qty = (int)$value->qty;
                                            $model_stock_trans->warehouse_id = $value->warehouse_id;
                                            $model_stock_trans->stock_type_id = ($effective_stock_type == 1 ? 2 : 1); // Reverse type
                                            $model_stock_trans->line_price = $value->line_price;
                                            $model_stock_trans->remark = 'Cancel Transaction';
                                            $model_stock_trans->created_by = \Yii::$app->user->id;
                                            $model_stock_trans->save(false);
                                        }
                                    $this->updateProductStock($value->product_id);
                                    \backend\models\Product::recalculateCostAvg($value->product_id);
                                }
                            }
                        }
                        if ($res > 0) {
                            \Yii::$app->session->setFlash('msg-success', 'บันทึกรายการสำเร็จ');
                        }
                        $transaction->commit();
                    } else {
                        $transaction->rollBack();
                    }
                } catch (\Exception $e) {
                    $transaction->rollBack();
                    \Yii::$app->session->setFlash('msg-error', 'เกิดข้อผิดพลาด: ' . $e->getMessage());
                }
            } finally {
                $this->releaseActionLock($lockKey);
            }
        }
        return $this->redirect(['view', 'id' => $id]);
    }

    public function actionCancelbyline()
    {
        $res = 0;
        $id = \Yii::$app->request->post('cancel_id');
        $cancel_qty = \Yii::$app->request->post('cancel_qty');
        $submit_token = \Yii::$app->request->post('submit_token');

        $journal_id = 0;

        if ($id) {
            $lockKey = 'watchstock_cancelline_' . (int)$id;
            if (!$this->acquireActionLock($lockKey, 10)) {
                \Yii::$app->session->setFlash('msg-error', 'ระบบกำลังดำเนินการยกเลิกรายการนี้อยู่ กรุณารอสักครู่');
                return $this->redirect(\Yii::$app->request->referrer ?: ['index']);
            }

            try {
                if (!$this->consumeSubmitToken($submit_token)) {
                    \Yii::$app->session->setFlash('msg-error', 'รายการนี้ถูกส่งคำขอยกเลิกไปแล้ว (ระบบป้องกันการทำรายการซ้ำ)');
                    return $this->redirect(\Yii::$app->request->referrer ?: ['index']);
                }

                $transaction = \Yii::$app->db->beginTransaction();
                try {
                    \Yii::$app->db->createCommand("SELECT 1 FROM journal_trans_line WHERE id = :id FOR UPDATE", [':id' => $id])->queryAll();
                    $model_line = JournalTransLine::find()->where(['id' => $id])->limit(1)->one();

                    if ($model_line) {
                        if ($model_line->status == 300) {
                            $transaction->rollBack();
                            Yii::$app->session->setFlash('msg-error', 'รายการนี้ถูกยกเลิกไปแล้ว');
                            return $this->redirect(Yii::$app->request->referrer);
                        }

                    if ((float)$cancel_qty <= 0) {
                        $transaction->rollBack();
                        $this->releaseSubmitToken($submit_token);
                        Yii::$app->session->setFlash('msg-error', 'จำนวนยกเลิกต้องมากกว่า 0');
                        return $this->redirect(Yii::$app->request->referrer);
                    }

                    // ❗ ป้องกัน cancel_qty มากกว่า qty จริง
                    if ($cancel_qty > $model_line->qty) {
                        $transaction->rollBack();
                        $this->releaseSubmitToken($submit_token);
                        Yii::$app->session->setFlash('msg-error', 'จำนวนยกเลิกมากกว่ายอดขายจริง');
                        return $this->redirect(Yii::$app->request->referrer);
                    }

                    $model = \backend\models\JournalTrans::find()
                        ->where(['id' => $model_line->journal_trans_id])->one();

                    $model_sum = \backend\models\Stocksum::find()
                        ->where(['product_id' => $model_line->product_id, 'warehouse_id' => $model_line->warehouse_id])
                        ->one();

                    $journal_id = $model->id;
                    $origin_trans_type_id = $model->trans_type_id;
                    
                    $effective_stock_type = $model->stock_type_id;
                    if ($model->trans_type_id == 10) $effective_stock_type = 1;

                    if ($model_sum && $model->trans_type_id != 9) {

                        // --------------------------------
                        //  ปรับยอดสต๊อกตามจำนวนยกเลิกจริง
                        // --------------------------------


                        $old_qty_log = clone $model_sum;
                        if ($effective_stock_type == 2) { // stock out (ขาย/ยืม/ส่งช่าง)
                            if ($model->trans_type_id == 5 || $model->trans_type_id == 7) {

                                $model_sum->qty += (float)$cancel_qty;
                                $model_sum->reserv_qty -= (float)$cancel_qty;

                            } else {

                                $model_sum->qty += (float)$cancel_qty;

                            }
                            if ($model_sum->save(false)) {
                                \Yii::info("CancelLineOut(Act:{$model->trans_type_id}): PID:{$model_line->product_id} WH:{$model_line->warehouse_id} | Qty: {$old_qty_log->qty} -> {$model_sum->qty} | Resv: {$old_qty_log->reserv_qty} -> {$model_sum->reserv_qty} | User:" . \Yii::$app->user->id, 'stock-calc');
                            }

                        } else if ($effective_stock_type == 1) { // stock in (คืนยืม/คืนส่งช่าง)
                            if ($model->trans_type_id == 6 || $model->trans_type_id == 8) {
                                // Find original warehouse
                                $orig_line = \common\models\JournalTransLine::find()
                                    ->where(['journal_trans_id' => $model_line->journal_trans_ref_id, 'product_id' => $model_line->product_id])
                                    ->one();
                                $orig_wh = $orig_line ? $orig_line->warehouse_id : $model_line->warehouse_id;
                                
                                // Check if there's a new product generated
                                $new_prod_trans = \common\models\StockTrans::find()
                                    ->where(['journal_trans_id' => $model->id, 'trans_type_id' => 8])
                                    ->andWhere(['!=', 'product_id', $model_line->product_id])
                                    ->andWhere(['qty' => $model_line->qty])
                                    ->one();
                                    
                                if ($new_prod_trans) {
                                    // Deduct from NEW product
                                    $new_model_sum = \backend\models\Stocksum::find()
                                        ->where(['product_id' => $new_prod_trans->product_id, 'warehouse_id' => $new_prod_trans->warehouse_id])->one();
                                    if ($new_model_sum) {
                                        $new_model_sum->qty -= (float)$cancel_qty;
                                        $new_model_sum->save(false);
                                        $this->updateProductStock($new_prod_trans->product_id);
                                    }
                                    // Original product doesn't lose qty here because it was transformed
                                } else {
                                    // Standard return, deduct qty from original product in RETURN warehouse
                                    $model_sum->qty -= (float)$cancel_qty;
                                    $model_sum->save(false);
                                }
                                
                                // Add back reserv_qty to ORIGINAL product in ORIGINAL warehouse
                                $orig_sum = \backend\models\Stocksum::find()
                                    ->where(['product_id' => $model_line->product_id, 'warehouse_id' => $orig_wh])->one();
                                if ($orig_sum) {
                                    $orig_sum->reserv_qty += (float)$cancel_qty;
                                    $orig_sum->save(false);
                                    $this->updateProductStock($model_line->product_id);
                                }
                            } else {
                                $model_sum->qty -= (float)$cancel_qty;
                                if ($model_sum->save(false)) {
                                    \Yii::info("CancelLineIn(Act:{$model->trans_type_id}): PID:{$model_line->product_id} WH:{$model_line->warehouse_id} | Qty: {$old_qty_log->qty} -> {$model_sum->qty} | Resv: {$old_qty_log->reserv_qty} -> {$model_sum->reserv_qty} | User:" . \Yii::$app->user->id, 'stock-calc');
                                }
                            }
                        }

                        if (true) { // Already saved above
                            $res += 1;
                            $new_trans_type_id = 0;
                            if($origin_trans_type_id == 3 || $origin_trans_type_id == 4){
                                $new_trans_type_id = \common\models\JournalTrans::TYPE_SALE_CANCELED;
                            }else if($origin_trans_type_id == 5 || $origin_trans_type_id == 6){
                                $new_trans_type_id = \common\models\JournalTrans::TYPE_LOAN_CANCELED;
                            }
                            else if($origin_trans_type_id == 7 || $origin_trans_type_id == 8){
                                $new_trans_type_id = \common\models\JournalTrans::TYPE_SEND_CANCELED;
                            }else if($origin_trans_type_id == 9){
                                $new_trans_type_id = \common\models\JournalTrans::TYPE_DROP_CANCELED;
                            }else if($origin_trans_type_id == 10){
                                $new_trans_type_id = \common\models\JournalTrans::TYPE_ADJUST_IN_CANCELED;
                            }

                            $model_trans = new \backend\models\JournalTrans();
                            $model_trans->trans_type_id = $new_trans_type_id;
                            $model_trans->stock_type_id = ($effective_stock_type == 1 ? 2 : 1);
                            $model_trans->created_by = Yii::$app->user->id;
                            $model_trans->trans_date = date('Y-m-d H:i:s');
                            $model_trans->status=3; //3 completed
                            if($model_trans->save(false)){
                                $model_trans_line = new \common\models\JournalTransLine();
                                $model_trans_line->journal_trans_id = $model_trans->id;
                                $model_trans_line->product_id = $model_line->product_id;
                                $model_trans_line->warehouse_id = $model_line->warehouse_id;
                                $model_trans_line->qty = (float)$cancel_qty;
                                $model_trans_line->line_price = $model_line->line_price;
                                $model_trans_line->remark = 'ยกเลิกจากรายการ' . $model->getTransactionTypeName();
                                if($model_trans_line->save(false)){
                                    // Update balance for this line
                                    $balance = $this->getStockBalance($model_line->product_id);
                                    $model_trans_line->balance = $balance;
                                    $model_trans_line->save(false);

                                    // --------------------------------
                                    //  บันทึก StockTrans เฉพาะ cancel_qty
                                    // --------------------------------
                                    $model_stock_trans = new \common\models\StockTrans();
                                    $model_stock_trans->trans_date = date('Y-m-d H:i:s');
                                    $model_stock_trans->journal_trans_id = $model_trans->id;
                                    $model_stock_trans->trans_type_id = $new_trans_type_id;
                                    $model_stock_trans->product_id = $model_line->product_id;
                                    $model_stock_trans->qty = (float)$cancel_qty;       // ← ใช้ยอดยกเลิกจริง
                                    $model_stock_trans->warehouse_id = $model_line->warehouse_id;
                                    $model_stock_trans->stock_type_id = ($effective_stock_type == 1 ? 2 : 1);
                                    $model_stock_trans->line_price = $model_line->line_price;
                                    $model_stock_trans->remark = $model_line->remark;
                                    $model_stock_trans->created_by = Yii::$app->user->id;
                                    $model_stock_trans->save(false);
                                }

                            }


                        }
                    }else {
                        // case drop ship ไม่ต้องปรับ logic
                        if ($model->trans_type_id == 9) {

                            $model_stock_trans = new \common\models\StockTrans();
                            $model_stock_trans->trans_date = date('Y-m-d H:i:s');
                            $model_stock_trans->journal_trans_id = $model->id;
                            $model_stock_trans->trans_type_id = \common\models\JournalTrans::TYPE_DROP_CANCELED;
                            $model_stock_trans->product_id = $model_line->product_id;
                            $model_stock_trans->qty = (float)$cancel_qty;      // ← ใช้ยอดยกเลิกจริง
                            $model_stock_trans->warehouse_id = 0;
                            $model_stock_trans->stock_type_id = ($effective_stock_type == 1 ? 2 : 1);
                            $model_stock_trans->remark = $model_line->remark;
                            $model_stock_trans->created_by = Yii::$app->user->id;

                            if ($model_stock_trans->save(false)) {
                                $res += 1;
                            }
                        }else{
                            $model_trans = new \backend\models\JournalTrans();
                            $new_trans_type_id = 0;
                            if($origin_trans_type_id == 3 || $origin_trans_type_id == 4){
                                $new_trans_type_id = \common\models\JournalTrans::TYPE_SALE_CANCELED;
                            }else if($origin_trans_type_id == 5 || $origin_trans_type_id == 6){
                                $new_trans_type_id = \common\models\JournalTrans::TYPE_LOAN_CANCELED;
                            }
                            else if($origin_trans_type_id == 7 || $origin_trans_type_id == 8){
                                $new_trans_type_id = \common\models\JournalTrans::TYPE_SEND_CANCELED;
                            }else if($origin_trans_type_id == 9){
                                $new_trans_type_id = \common\models\JournalTrans::TYPE_DROP_CANCELED;
                            }else if($origin_trans_type_id == 10){
                                $new_trans_type_id = \common\models\JournalTrans::TYPE_ADJUST_IN_CANCELED;
                            }
                            $model_trans->trans_type_id = $new_trans_type_id;
                            $model_trans->stock_type_id = ($effective_stock_type == 1 ? 2 : 1);
                            $model_trans->created_by = Yii::$app->user->id;
                            $model_trans->trans_date = date('Y-m-d H:i:s');
                            $model_trans->status=3; //3 completed
                            if($model_trans->save(false)) {
                                $model_trans_line = new \common\models\JournalTransLine();
                                $model_trans_line->journal_trans_id = $model_trans->id;
                                $model_trans_line->product_id = $model_line->product_id;
                                $model_trans_line->warehouse_id = $model_line->warehouse_id;
                                $model_trans_line->qty = (float)$cancel_qty;
                                $model_trans_line->line_price = $model_line->line_price;
                                $model_trans_line->remark = 'ยกเลิกจากรายการ' . $model->getTransactionTypeName();
                                if ($model_trans_line->save(false)) {
                                    // Update balance for this line
                                    $balance = $this->getStockBalance($model_line->product_id);
                                    $model_trans_line->balance = $balance;
                                    $model_trans_line->save(false);

                                    $model_stock_trans = new \common\models\StockTrans();
                                    $model_stock_trans->trans_date = date('Y-m-d H:i:s');
                                    $model_stock_trans->journal_trans_id = $model_trans->id;
                                    $model_stock_trans->trans_type_id = $new_trans_type_id;
                                    $model_stock_trans->product_id = $model_line->product_id;
                                    $model_stock_trans->qty = (float)$cancel_qty;       // ← ใช้ยอดยกเลิกจริง
                                    $model_stock_trans->warehouse_id = $model_line->warehouse_id;
                                    $model_stock_trans->stock_type_id = ($effective_stock_type == 1 ? 2 : 1);
                                    $model_stock_trans->line_price = $model_line->line_price;
                                    $model_stock_trans->remark = $model_line->remark;
                                    $model_stock_trans->created_by = Yii::$app->user->id;
                                    $model_stock_trans->save(false);
                                }
                            }
                        }
                    }

                    // อัปเดต product stock
                    $this->updateProductStock($model_line->product_id);

                    // --------------------------------
                    //   UPDATE OR REMOVE LINE
                    // --------------------------------
                    $new_qty = $model_line->qty - $cancel_qty;

                    if ($new_qty > 0) {
                        // ลดจำนวนลงตามที่ยกเลิก
                        $model_line->qty = $new_qty;
                        $model_line->save(false);
                    } else {
                        // ถ้าหมดแล้วลบทั้งบรรทัด
                       // $model_line->delete();
                        $model_line->qty = 0;
                        $model_line->status  = 300; // ยกเลิก ไม่ใช้งาน
                        $model_line->save(false);
                    }

                    // Recalculate moving average cost after line quantity/status update
                    \backend\models\Product::recalculateCostAvg($model_line->product_id);

//                // ❗ โครงสร้างเดิมของคุณคือ *ลบบรรทัดเสมอ* ผมไม่แก้ให้ตามที่ขอ
//                if ($res > 0) {
//                    \common\models\JournalTransLine::deleteAll(['id' => $model_line->id]);
//                }
                }
                    if ($res > 0) {
                        Yii::$app->session->setFlash('msg-success', 'บันทึกรายการสำเร็จ');
                    }
                    $transaction->commit();
                } catch (\Exception $e) {
                    $transaction->rollBack();
                    $this->releaseSubmitToken($submit_token);
                    Yii::$app->session->setFlash('msg-error', 'เกิดข้อผิดพลาด: ' . $e->getMessage());
                }
            } finally {
                $this->releaseActionLock($lockKey);
            }
        }

        return $this->redirect(['view', 'id' => $journal_id]);
    }

    public function actionSyncStock()
    {
        $transaction = \Yii::$app->db->beginTransaction();
        try {
            // First, zero out all StockSum quantities for clean recalculation
            // (Only for those that have at least one stock transaction record)
            $pids = \Yii::$app->db->createCommand("SELECT DISTINCT product_id FROM stock_trans")->queryColumn();
            
            if ($pids) {
                // We keep reserv_qty as it might be managed by other parts of the system not in stock_trans
                \common\models\StockSum::updateAll(['qty' => 0], ['product_id' => $pids]);

                foreach ($pids as $product_id) {
                    $summary = \common\models\StockTrans::find()
                        ->select(['warehouse_id', 'SUM(CASE WHEN stock_type_id = 1 THEN qty ELSE -qty END) as total_qty'])
                        ->where(['product_id' => $product_id])
                        ->groupBy(['warehouse_id'])
                        ->asArray()
                        ->all();

                    foreach ($summary as $row) {
                        $wh_id = $row['warehouse_id'];
                        $total = (float)$row['total_qty'];

                        $model_sum = \common\models\StockSum::find()
                            ->where(['product_id' => $product_id, 'warehouse_id' => $wh_id])
                            ->one();

                        if (!$model_sum) {
                            $model_sum = new \common\models\StockSum();
                            $model_sum->product_id = $product_id;
                            $model_sum->warehouse_id = $wh_id;
                            $model_sum->reserv_qty = 0;
                        }
                        $model_sum->qty = $total;
                        $model_sum->updated_at = date('Y-m-d H:i:s');
                        $model_sum->save(false);
                    }
                    $this->updateProductStock($product_id);
                }
            }

            $transaction->commit();
            \Yii::$app->session->setFlash('success', 'ปรับปรุงยอดคงเหลือจากประวัติการทำรายการเรียบร้อยแล้ว');
        } catch (Exception $e) {
            $transaction->rollBack();
            \Yii::$app->session->setFlash('error', 'เกิดข้อผิดพลาดในการ Sync: ' . $e->getMessage());
        }
        return $this->redirect(['index']);
    }

    public function actionCalallstock()
    {
        $model_product = \backend\models\Product::find()->where(['status' => 1])->all();
        if ($model_product) {
            foreach ($model_product as $value) {
                $this->updateProductStock($value->id);
            }
        }
    }

    private function getStockBalance($product_id)
    {
        $sum = \common\models\StockSum::find()
            ->where(['product_id' => $product_id])
            ->andWhere(['not', ['warehouse_id' => null]])
            ->andWhere(['<>', 'warehouse_id', ''])
            ->sum('qty');
        $res = \common\models\StockSum::find()
            ->where(['product_id' => $product_id])
            ->andWhere(['not', ['warehouse_id' => null]])
            ->andWhere(['<>', 'warehouse_id', ''])
            ->sum('reserv_qty');
        return (float)$sum + (float)$res;
    }

    public function actionInitAvgCost(){
        $cnt = 0;
        $model = \backend\models\Product::find()->where(['status' => 1])->all();
        if($model){
            foreach($model as $value){
                $value->cost_avg = $value->cost_price;
                $value->save(false);
                $cnt++;
            }
        }
       echo "Update {$cnt} records";
    }

    public function actionUpdateAllCosts()
    {
        $lines = \common\models\JournalTransLine::find()->all();
        $updated_count = 0;
        $no_product_cost_count = 0;
        $updated_products = [];

        foreach ($lines as $line) {
            $changed = false;
            $cost = 0;

            if ($line->cost_price !== null && (float)$line->cost_price > 0) {
                $cost = (float)$line->cost_price;
                if ((float)$line->line_price <= 0 || $line->line_price === null) {
                    $line->line_price = $cost;
                    $changed = true;
                }
            } elseif ($line->line_price !== null && (float)$line->line_price > 0) {
                $cost = (float)$line->line_price;
                if ((float)$line->cost_price <= 0 || $line->cost_price === null) {
                    $line->cost_price = $cost;
                    $changed = true;
                }
            } else {
                $product = \common\models\Product::findOne($line->product_id);
                if ($product) {
                    $p_cost = (float)($product->cost_price > 0 ? $product->cost_price : $product->cost_avg);
                    if ($p_cost > 0) {
                        $line->cost_price = $p_cost;
                        $line->line_price = $p_cost;
                        $cost = $p_cost;
                        $changed = true;
                    }
                } else {
                    $no_product_cost_count++;
                }
            }

            if ($changed) {
                $line->save(false);
                $updated_count++;
            }

            if ($cost > 0) {
                \common\models\StockTrans::updateAll(['line_price' => $cost], [
                    'journal_trans_id' => $line->journal_trans_id,
                    'product_id' => $line->product_id,
                    'line_price' => [0, null]
                ]);
            }

            if ($line->product_id > 0) {
                $updated_products[$line->product_id] = true;
            }
        }

        \Yii::$app->session->setFlash('success', "อัพเดทสำเร็จ {$updated_count} รายการ, สินค้าไม่มีต้นทุน {$no_product_cost_count} รายการ");
        // Also update any remaining StockTrans records where line_price is 0/null
        $zeroStockTrans = \common\models\StockTrans::find()
            ->where(['or', ['line_price' => 0], ['line_price' => null]])
            ->all();
        foreach ($zeroStockTrans as $st) {
            $product = \common\models\Product::findOne($st->product_id);
            if ($product) {
                $p_cost = (float)($product->cost_price > 0 ? $product->cost_price : $product->cost_avg);
                if ($p_cost > 0) {
                    $st->line_price = $p_cost;
                    $st->save(false);
                    $updated_count++;
                    $updated_products[$st->product_id] = true;
                }
            }
        }

        // Recalculate cost_avg for all products
        $prodCount = 0;
        foreach (array_keys($updated_products) as $pid) {
            if ($pid > 0) {
                \backend\models\Product::recalculateCostAvg($pid);
                $prodCount++;
            }
        }

        \Yii::$app->session->setFlash('success', "อัพเดทต้นทุนสำเร็จ {$updated_count} รายการ, คำนวณต้นทุนเฉลี่ยใหม่ {$prodCount} สินค้า");
        return $this->redirect(['index']);
    }

    /**
     * Acquire a MySQL session advisory lock to prevent concurrent duplicate actions.
     */
    private function acquireActionLock(string $lockKey, int $timeout = 10): bool
    {
        $res = \Yii::$app->db->createCommand("SELECT GET_LOCK(:key, :timeout)", [
            ':key' => $lockKey,
            ':timeout' => $timeout,
        ])->queryScalar();
        return (int)$res === 1;
    }

    /**
     * Release a previously acquired MySQL session advisory lock safely.
     */
    private function releaseActionLock(string $lockKey): void
    {
        try {
            \Yii::$app->db->createCommand("SELECT RELEASE_LOCK(:key)", [':key' => $lockKey])->queryScalar();
        } catch (\Throwable $e) {
            // Do not mask an earlier exception during cleanup
        }
    }

    /**
     * Atomically consume a one-time submit token via cache; returns false if already used.
     */
    private function consumeSubmitToken(?string $token): bool
    {
        if (empty($token)) {
            return true;
        }
        return (bool)\Yii::$app->cache->add('jt_submit_token_' . $token, 1, 300);
    }

    /**
     * Release a one-time submit token when a request fails and rolls back so user can retry.
     */
    private function releaseSubmitToken(?string $token): void
    {
        if (!empty($token)) {
            \Yii::$app->cache->delete('jt_submit_token_' . $token);
        }
    }

}