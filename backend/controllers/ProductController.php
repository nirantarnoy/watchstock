<?php

namespace backend\controllers;

use backend\models\Product;
use backend\models\ProductSearch;
use backend\models\WarehouseSearch;
use common\models\JournalTrans;
use yii\web\Controller;
use yii\web\NotFoundHttpException;
use yii\filters\VerbFilter;
use yii\web\Response;
use yii\web\UploadedFile;
use yii\web\ForbiddenHttpException;
use yii\filters\AccessControl;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Font;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use Yii;

date_default_timezone_set('Asia/Bangkok');

/**
 * ProductController implements the CRUD actions for Product model.
 */
class ProductController extends Controller
{
    public $enableCsrfValidation = false;

    /**
     * @inheritDoc
     */
    public function behaviors()
    {
        return array_merge(
            parent::behaviors(),
            [
                'verbs' => [
                    'class' => VerbFilter::className(),
                    'actions' => [
                        'delete' => ['POST', 'GET'],
                    ],
                ],
//                'access' => [
//                    'class' => AccessControl::className(),
//                    'denyCallback' => function ($rule, $action) {
//                        throw new ForbiddenHttpException('คุณไม่ได้รับอนุญาติให้เข้าใช้งาน!');
//                    },
//                    'rules' => [
//                        [
//                            'allow' => true,
//                            'roles' => ['@'],
//                            'matchCallback' => function ($rule, $action) {
//                                $currentRoute = \Yii::$app->controller->getRoute();
//                                if (\Yii::$app->user->can($currentRoute)) {
//                                    return true;
//                                }
//                            }
//                        ]
//                    ]
//                ],
            ]
        );
    }

    /**
     * Lists all Product models.
     *
     * @return string
     */
    public function actionIndex()
    {
        $viewstatus = 1;

        if (\Yii::$app->request->get('viewstatus') != null) {
            $viewstatus = \Yii::$app->request->get('viewstatus');
        }

        $searchModel = new ProductSearch();
        $dataProvider = $searchModel->search(\Yii::$app->request->queryParams);

        $dataProvider->setSort(['defaultOrder' => ['name' => SORT_ASC]]);
       // $dataProvider->pagination->pageSize = $pageSize;

      //  print_r($dataProvider->query->createCommand()->rawSql);

        return $this->render('index', [
            'searchModel' => $searchModel,
            'dataProvider' => $dataProvider,
          //  'perpage' => $pageSize,
            'viewstatus' => $viewstatus,
        ]);
    }

    /**
     * Displays a single Product model.
     * @param int $id ID
     * @return string
     * @throws NotFoundHttpException if the model cannot be found
     */
    public function actionView($id)
    {
        return $this->render('view', [
            'model' => $this->findModel($id),
        ]);
    }

    /**
     * Creates a new Product model.
     * If creation is successful, the browser will be redirected to the 'view' page.
     * @return string|\yii\web\Response
     */
    public function actionCreate()
    {
        $model = new Product();
        $model->stock_qty = 0;

        if ($this->request->isPost) {
            if ($model->load($this->request->post())) {
                $line_warehouse = \Yii::$app->request->post('warehouse_id',[]);
                $line_qty = \Yii::$app->request->post('line_qty');
                $line_exp_date = \Yii::$app->request->post('line_exp_date');

                if (empty($line_warehouse)) {
                    Yii::$app->session->setFlash('error', 'กรุณาระบุที่จัดเก็บสินค้าอย่างน้อย 1 รายการ เพื่อป้องกันสินค้าไม่มีที่เก็บในระบบ');
                    return $this->refresh();
                }

                foreach ($line_warehouse as $i => $wid) {
                    if ($wid == -1 || empty($wid)) {
                        Yii::$app->session->setFlash('error', 'กรุณาเลือกที่จัดเก็บในแถวที่ ' . ($i + 1));
                        return $this->refresh();
                    }
                }


                 $model->code = $model->name;
                if ($model->save()) {
                    $uploaded = UploadedFile::getInstanceByName('product_photo');
                    $uploaded2 = UploadedFile::getInstanceByName('product_photo_2');

                    if (!empty($uploaded)) {
                        $upfiles = "photo_" . time() . "." . $uploaded->getExtension();
                        if ($uploaded->saveAs('uploads/product_photo/' . $upfiles)) {
                            \backend\models\Product::updateAll(['photo' => $upfiles], ['id' => $model->id]);
                        }

                    }
                    if (!empty($uploaded2)) {
                        $upfiles2 = "photo_" . time() . "." . $uploaded2->getExtension();
                        if ($uploaded2->saveAs('uploads/product_photo/' . $upfiles2)) {
                            \backend\models\Product::updateAll(['photo_2' => $upfiles2], ['id' => $model->id]);
                        }

                    }

                    if($line_warehouse != null){
                        // Create JournalTrans for the new product stock (Adjust IN)
                        $has_stock = false;
                        foreach($line_qty as $qty){
                            if(!empty($qty) && $qty > 0) $has_stock = true;
                        }

                        $model_journal_trans = null;
                        if ($has_stock) {
                            $model_journal_trans = new \common\models\JournalTrans();
                            $model_journal_trans->trans_date = date('Y-m-d H:i:s');
                            $model_journal_trans->journal_no = '';
                            $model_journal_trans->remark = 'Initial stock on product creation';
                            $model_journal_trans->trans_type_id = \common\models\JournalTrans::TYPE_ADJUST_IN; // 10 = ปรับยอดเข้า
                            $model_journal_trans->status = 3; // 3 complete
                            $model_journal_trans->stock_type_id = 1; // 1 = IN
                            $model_journal_trans->warehouse_id = 0;
                            $model_journal_trans->save(false);
                        }

                        foreach($line_warehouse as $i => $wh_id){
                            if(empty($line_qty[$i]) || $line_qty[$i] == 0){
                                continue;
                            }

                            $add_qty = (float)$line_qty[$i];

                            $model_trans = new \common\models\StockTrans();
                            $model_trans->trans_date = date('Y-m-d H:i:s');
                            if ($model_journal_trans) {
                                $model_trans->journal_trans_id = $model_journal_trans->id;
                            }
                            $model_trans->trans_type_id = \common\models\JournalTrans::TYPE_ADJUST_IN; // TYPE_ADJUST_IN
                            $model_trans->product_id = $model->id;
                            $model_trans->qty = $add_qty;
                            $model_trans->warehouse_id = $line_warehouse[$i];
                            $model_trans->stock_type_id = 1; // 1 IN
                            $model_trans->remark = 'Initial stock on product creation';
                            $model_trans->line_price = $model->cost_price;
                            $model_trans->created_by = Yii::$app->user->id;
                            $model_trans->save(false);

                            if ($model_journal_trans) {
                                $model_jtrans_line = new \common\models\JournalTransLine();
                                $model_jtrans_line->product_id = $model->id;
                                $model_jtrans_line->journal_trans_id = $model_journal_trans->id;
                                $model_jtrans_line->warehouse_id = $line_warehouse[$i];
                                $model_jtrans_line->qty = $add_qty;
                                $model_jtrans_line->cost_price = $model->cost_price;
                                $model_jtrans_line->line_price = $model->cost_price;
                                $model_jtrans_line->status = 1;
                                $model_jtrans_line->save(false);

                                $current_balance = (float)\common\models\StockSum::find()->where(['product_id' => $model->id])->sum('qty + COALESCE(reserv_qty, 0)');
                                $model_jtrans_line->balance = $current_balance + $add_qty; // Will be updated after sum save
                                $model_jtrans_line->save(false);
                            }

                            $model_sum = \backend\models\Stocksum::find()->where(['product_id'=>$model->id,'warehouse_id'=>$line_warehouse[$i]])->one();
                            if($model_sum){
                                $model_sum->qty = $add_qty;
                                $model_sum->save(false);
                            }else{
                                $model_sum = new \backend\models\Stocksum();
                                $model_sum->product_id = $model->id;
                                $model_sum->warehouse_id = $line_warehouse[$i];
                                $model_sum->qty = $add_qty;
                                $model_sum->reserv_qty = 0;
                                $model_sum->save(false);
                            }
                        }
                        $this->updateProductStock($model->id);
                    }
                    return $this->redirect(['view', 'id' => $model->id]);
                }


            }
        } else {
            $model->loadDefaultValues();
        }

        return $this->render('create', [
            'model' => $model,
        ]);
    }

    /**
     * Updates an existing Product model.
     * If update is successful, the browser will be redirected to the 'view' page.
     * @param int $id ID
     * @return string|\yii\web\Response
     * @throws NotFoundHttpException if the model cannot be found
     */
    public function actionUpdate($id)
    {
        $model = $this->findModel($id);
        $model_line = \common\models\StockSum::find()->where(['product_id'=>$id])->andFilterWhere(['>','qty',0])->orderBy(['id'=>SORT_ASC])->all();
        $work_photo = '';
        if ($this->request->isPost && $model->load($this->request->post())) {
            $uploaded = UploadedFile::getInstanceByName('product_photo');


            $line_rec_id = \Yii::$app->request->post('line_rec_id');
            $removelist = \Yii::$app->request->post('remove_list');
            $old_photo = \Yii::$app->request->post('old_photo');

            $line_warehouse = \Yii::$app->request->post('warehouse_id',[]);
            $line_qty = \Yii::$app->request->post('line_qty');
            $line_old_qty = \Yii::$app->request->post('line_old_qty');

            if (empty($line_warehouse)) {
                Yii::$app->session->setFlash('error', 'กรุณาระบุที่จัดเก็บสินค้าอย่างน้อย 1 รายการ เพื่อป้องกันสินค้าไม่มีที่เก็บในระบบ');
                return $this->refresh();
            }

            // echo $model->edit_stock_qty;return;
            // if($model->edit_stock_qty == 1) {
                foreach ($line_warehouse as $i => $wid) {
                    if ($wid == -1 || empty($wid)) {
                        Yii::$app->session->setFlash('error', 'กรุณาเลือกที่จัดเก็บในแถวที่ ' . ($i + 1));
                        return $this->refresh();
                    }
                }
            // }

            //  print_r($line_customer_rec_id);return;

            if ($model->save(false)) {
                if (!empty($uploaded)) {
                    $upfiles = "photo_" . time() . "." . $uploaded->getExtension();
                    if ($uploaded->saveAs('uploads/product_photo/' . $upfiles)) {
                        \backend\models\Product::updateAll(['photo' => $upfiles], ['id' => $model->id]);

                        if($old_photo != null){
                            if(file_exists('uploads/product_photo/'.$old_photo)){
                                unlink('uploads/product_photo/'.$old_photo);
                            }
                        }
                    }

                }

                if($line_warehouse != null){
                    $model_journal_trans = new \common\models\JournalTrans();
                    $model_journal_trans->trans_date = date('Y-m-d H:i:s');
                    $model_journal_trans->journal_no = '';
                    $model_journal_trans->remark = '';
                    $model_journal_trans->trans_type_id = JournalTrans::TYPE_ADJUST;
                    $model_journal_trans->status = 3; // 3 complete
                    $model_journal_trans->stock_type_id = 1; // 1 = IN
                    $model_journal_trans->warehouse_id = 0;

                    if($model_journal_trans->save(false)){
//                        if($line_warehouse!=null){
//                            \backend\models\Stocksum::updateAll(['qty'=>0],['product_id'=>$model->id]);
//                        }
                        foreach($line_warehouse as $i => $wh_id){

                            if($wh_id == null || $line_qty[$i] === '' || $line_qty[$i] === null || $wh_id <= 0 || $wh_id == ''){
                                continue;
                            }

                            if($this->checkEditChange($model->id,$line_warehouse[$i],$line_qty[$i]) == 0){ // check is not edited
                                continue;
                            }

                            /// create stock trans
                            $check_stock_change = \backend\models\Stocksum::find()
                                ->where(['product_id' => $model->id, 'warehouse_id' => $line_warehouse[$i]])
                                ->one();

                            $find_stock_type_id = 0; // 1 = IN, 2 = OUT
                            $diff_qty = 0;

                            if ($check_stock_change) {

                                $old_qty = (float)$check_stock_change->qty;
                                $new_qty = (float)$line_qty[$i];

                                // มากกว่า = Stock IN
                                if ($new_qty > $old_qty) {
                                    $diff_qty = $new_qty - $old_qty;
                                    $find_stock_type_id = 1;
                                }
                                // น้อยกว่า = Stock OUT
                                else if ($new_qty < $old_qty) {
                                    $reserv = (float)($check_stock_change->reserv_qty ?? 0);
                                    if ($new_qty < $reserv) {
                                        $wh_name = \backend\models\Warehouse::findName($line_warehouse[$i]);
                                        throw new \yii\db\Exception("ไม่สามารถปรับลดสต๊อกสินค้า {$model->name} ในคลัง {$wh_name} ต่ำกว่าจำนวนที่ติดยืมอยู่ได้ (ติดยืม " . (int)$reserv . " เรือน) กรุณาทำรายการคืนยืมก่อน");
                                    }
                                    $diff_qty = $old_qty - $new_qty;
                                    $find_stock_type_id = 2;
                                }
                            } else {
                                $diff_qty = (float)$line_qty[$i];
                                $find_stock_type_id = 1; // IN
                            }

                            // ถ้ามีการเปลี่ยนแปลงค่อยบันทึก StockTrans
                            if ($diff_qty > 0) {

                                $model_stock_trans = new \common\models\StockTrans();
                                $model_stock_trans->trans_date = date('Y-m-d H:i:s');
                                $model_stock_trans->journal_trans_id = $model_journal_trans->id;
                                $model_stock_trans->trans_type_id = JournalTrans::TYPE_ADJUST;
                                $model_stock_trans->product_id = $model->id;

                                // ❗ Qty ของรายการควรเป็น diff จริง ไม่ใช่ qty ใหม่ทั้งหมด
                                $model_stock_trans->qty = $diff_qty;

                                $model_stock_trans->warehouse_id = $line_warehouse[$i];
                                $model_stock_trans->stock_type_id = $find_stock_type_id; // 1 IN , 2 OUT
                                $model_stock_trans->remark = 'Adjust from Product Form';
                                $model_stock_trans->line_price = $model->cost_price;
                                $model_stock_trans->created_by = Yii::$app->user->id;
                                $model_stock_trans->save(false);



                                $model_trans = new \common\models\JournalTransLine();
                                $model_trans->product_id = $model->id;
                                $model_trans->journal_trans_id = $model_journal_trans->id;
                                $model_trans->warehouse_id = $line_warehouse[$i];
                                $model_trans->qty = $diff_qty;
                                $model_trans->cost_price = $model->cost_price; // Save current cost price
                                $model_trans->line_price = $model->cost_price;
                                $model_trans->status = 1;
                                if($model_trans->save(false)){
                                    $model_sum = \backend\models\Stocksum::find()->where(['product_id'=>$model->id,'warehouse_id'=>$line_warehouse[$i]])->one();
                                    if($model_sum){
                                        $model_sum->qty = $line_qty[$i];
                                        $model_sum->save(false);
                                    }else{
                                        $model_sum = new \backend\models\Stocksum();
                                        $model_sum->product_id = $model->id;
                                        $model_sum->warehouse_id = $line_warehouse[$i];
                                        $model_sum->qty = $line_qty[$i];
                                        $model_sum->reserv_qty = 0;
                                        $model_sum->save(false);
                                    }

                                    // Update balance for this line to show correctly in history
                                    $current_balance = (float)\common\models\StockSum::find()->where(['product_id' => $model->id])->sum('qty + COALESCE(reserv_qty, 0)');
                                    $model_trans->balance = $current_balance;
                                    $model_trans->save(false);
                                }
                            }
                        }
                    }

                }

                if ($model->transfer_warehouse_stock == 1) {

                    $from_warehouse = Yii::$app->request->post('from_warehouse_id');
                    $to_warehouse = Yii::$app->request->post('to_warehouse_id');

                    if ($from_warehouse) {
                        $model_journal_trans = new \common\models\JournalTrans();
                        $model_journal_trans->trans_date = date('Y-m-d H:i:s');
                        $model_journal_trans->journal_no = '';
                        $model_journal_trans->remark = '';
                        $model_journal_trans->trans_type_id = JournalTrans::TYPE_TRANSFER;
                        $model_journal_trans->status = 3; // 3 complete
                        $model_journal_trans->stock_type_id = 1; // 1 = IN
                        $model_journal_trans->warehouse_id = 0;

                        if($model_journal_trans->save(false)) {
                            for ($x = 0; $x < count($from_warehouse); $x++) {

                                // ข้ามถ้าปลายทางไม่มีค่า
                                if (empty($to_warehouse[$x])) continue;

                                $from_wh = (int)$from_warehouse[$x];
                                $to_wh = (int)$to_warehouse[$x];

                                if ($from_wh == $to_wh) continue;

                                // หา stock คลังต้นทาง
                                $stock_from = \backend\models\Stocksum::find()
                                    ->where(['product_id' => $model->id, 'warehouse_id' => $from_wh])
                                    ->one();

                                $line_transfer_qty = Yii::$app->request->post('line_transfer_qty');
                                $move_qty = (int)$line_transfer_qty[$x];  // ปริมาณที่จะย้ายตามที่ผู้ใช้กรอก
                                
                                if ($move_qty <= 0 || $move_qty > $stock_from->qty) {
                                    continue; // ข้ามถ้าย้าย 0 หรือมากกว่าที่มี
                                }

                                $model_trans = new \common\models\JournalTransLine();
                                $model_trans->product_id = $model->id;
                                $model_trans->journal_trans_id = $model_journal_trans->id;
                                $model_trans->warehouse_id = $from_wh;
                                $model_trans->qty = $move_qty;
                                $model_trans->cost_price = $model->cost_price;
                                $model_trans->line_price = $model->cost_price;
                                $model_trans->status = 1;
                                if($model_trans->save(false)){
                                    $current_balance = (float)\common\models\StockSum::find()->where(['product_id' => $model->id])->sum('qty + COALESCE(reserv_qty, 0)');
                                    $model_trans->balance = $current_balance;
                                    $model_trans->save(false);
                                }

                                // Add JournalTransLine for destination warehouse
                                $model_trans_to = new \common\models\JournalTransLine();
                                $model_trans_to->product_id = $model->id;
                                $model_trans_to->journal_trans_id = $model_journal_trans->id;
                                $model_trans_to->warehouse_id = $to_wh;
                                $model_trans_to->qty = $move_qty;
                                $model_trans_to->cost_price = $model->cost_price;
                                $model_trans_to->line_price = $model->cost_price;
                                $model_trans_to->status = 1;
                                if($model_trans_to->save(false)){
                                    $current_balance = (float)\common\models\StockSum::find()->where(['product_id' => $model->id])->sum('qty + COALESCE(reserv_qty, 0)');
                                    $model_trans_to->balance = $current_balance;
                                    $model_trans_to->save(false);
                                }

                                // หา stock คลังปลายทาง
                                $stock_to = \backend\models\Stocksum::find()
                                    ->where(['product_id' => $model->id, 'warehouse_id' => $to_wh])
                                    ->one();

                                //------------------------------
                                // 1) บันทึก StockTrans – OUT (คลังต้นทาง)
                                //------------------------------
                                $trans_out = new \common\models\StockTrans();
                                $trans_out->trans_date = date('Y-m-d H:i:s');
                                $trans_out->journal_trans_id = $model_journal_trans->id;
                                $trans_out->trans_type_id = JournalTrans::TYPE_TRANSFER;
                                $trans_out->product_id = $model->id;
                                $trans_out->qty = $move_qty;          // จำนวนที่ออก
                                $trans_out->warehouse_id = $from_wh;
                                $trans_out->stock_type_id = 2;        // OUT
                                $trans_out->remark = 'Transfer OUT';
                                $trans_out->line_price = $model->cost_price;
                                $trans_out->created_by = Yii::$app->user->id;
                                $trans_out->save(false);

                                //------------------------------
                                // 2) บันทึก StockTrans – IN (คลังปลายทาง)
                                //------------------------------
                                $trans_in = new \common\models\StockTrans();
                                $trans_in->trans_date = date('Y-m-d H:i:s');
                                $trans_in->journal_trans_id = $model_journal_trans->id;
                                $trans_in->trans_type_id = JournalTrans::TYPE_TRANSFER;
                                $trans_in->product_id = $model->id;
                                $trans_in->qty = $move_qty;           // จำนวนที่เข้า
                                $trans_in->warehouse_id = $to_wh;
                                $trans_in->stock_type_id = 1;         // IN
                                $trans_in->remark = 'Transfer IN';
                                $trans_in->line_price = $model->cost_price;
                                $trans_in->created_by = Yii::$app->user->id;
                                $trans_in->save(false);

                                //------------------------------
                                // 3) อัปเดตรายการสต๊อกจริง
                                //------------------------------
                                // ต้นทาง = จำนวนเดิม - ปริมาณที่ย้าย
                                $stock_from->qty -= $move_qty;
                                $stock_from->save(false);

                                // ปลายทาง = จำนวนเดิม + ปริมาณที่ย้าย
                                if ($stock_to) {
                                    $stock_to->qty += $move_qty;
                                    $stock_to->save(false);
                                } else {
                                    $stock_to = new \backend\models\Stocksum();
                                    $stock_to->product_id = $model->id;
                                    $stock_to->warehouse_id = $to_wh;
                                    $stock_to->qty = $move_qty;
                                    $stock_to->reserv_qty = 0;
                                    $stock_to->save(false);
                                }
                            }
                        }
                    }
                }


//                if($model->transfer_warehouse_stock == 1){
//                    $from_warehouse = \Yii::$app->request->post('from_warehouse_id');
//                    $to_warehouse = \Yii::$app->request->post('to_warehouse_id');
//                    if($from_warehouse != null){
//                        for($x=0;$x<=count($from_warehouse)-1;$x++){
//                            if($to_warehouse[$x] == null || $to_warehouse[$x] == 0 || $to_warehouse[$x] =='0' || $to_warehouse[$x] =='')continue;
//                            $model_stock = \backend\models\Stocksum::find()->where(['product_id'=>$model->id,'warehouse_id'=>$from_warehouse[$x]])->one();
//                            if($model_stock){
//                              $model_to_stock = \backend\models\Stocksum::find()->where(['product_id'=>$model->id,'warehouse_id'=>$to_warehouse[$x]])->one();
//                              if($model_to_stock){
//                                $model_to_stock->qty = $model_stock->qty;
//                                if($model_to_stock->save(false)){
//                                    $model_stock->qty = 0;
//                                    $model_stock->save(false);
//                                }
//                              }else{
//                                $model_to_stock = new \backend\models\Stocksum();
//                                $model_to_stock->product_id = $model->id;
//                                $model_to_stock->warehouse_id = $to_warehouse[$x];
//                                $model_to_stock->qty = $model_stock->qty;
//                                if($model_to_stock->save(false)){
//                                    $model_stock->qty = 0;
//                                    $model_stock->save(false);
//                                }
//                              }
//                            }
//                        }
//                    }
//
//                }

                $this->updateProductStock($model->id);
                \backend\models\Product::recalculateCostAvg($model->id);
                if($removelist!=null){
                    $xdel = explode(',', $removelist);
                    for($i=0;$i<count($xdel);$i++){
                        \backend\models\Stocksum::deleteAll(['id'=>$xdel[$i]]);
                    }

                    $this->updateProductStock($model->id);
                }
            }

            return $this->redirect(['view', 'id' => $model->id]);
        }

        return $this->render('update', [
            'model' => $model,
            'work_photo' => $work_photo,
            'model_line' => $model_line,
            'model_customer_line'=>null,
        ]);
    }

    function checkEditChange($product_id,$warehouse_id,$qty){
        $res = 0;
        $model = \backend\models\Stocksum::find()->where(['product_id'=>$product_id,'warehouse_id'=>$warehouse_id])->one();
        if($model){
            if($model->qty != $qty){ // is edited
                $res = 1;
            }
        }else{
            $res = 1;
        }
        return $res;
    }

    function updateProductStock($product_id){
        if($product_id){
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
     * Deletes an existing Product model.
     * If deletion is successful, the browser will be redirected to the 'index' page.
     * @param int $id ID
     * @return \yii\web\Response
     * @throws NotFoundHttpException if the model cannot be found
     */
    public function actionDelete($id)
    {
        $this->findModel($id)->delete();

        return $this->redirect(['index']);
    }

    /**
     * Finds the Product model based on its primary key value.
     * If the model is not found, a 404 HTTP exception will be thrown.
     * @param int $id ID
     * @return Product the loaded model
     * @throws NotFoundHttpException if the model cannot be found
     */
    protected function findModel($id)
    {
        if (($model = Product::findOne(['id' => $id])) !== null) {
            return $model;
        }

        throw new NotFoundHttpException('The requested page does not exist.');
    }
    public function actionImportpage()
    {
        return $this->render('_import');
    }
//    public function actionImportproduct()
//    {
//        $uploaded = UploadedFile::getInstanceByName('file_import');
//        if (!empty($uploaded)) {
//            //echo "ok";return;
//            $upfiles = time() . "." . $uploaded->getExtension();
//            // if ($uploaded->saveAs(Yii::$app->request->baseUrl . '/uploads/files/' . $upfiles)) {
//            if ($uploaded->saveAs('../web/uploads/files/products/' . $upfiles)) {
//                //  echo "okk";return;
//                // $myfile = Yii::$app->request->baseUrl . '/uploads/files/' . $upfiles;
//                $myfile = '../web/uploads/files/products/' . $upfiles;
//                $file = fopen($myfile, "r+");
//                fwrite($file, "\xEF\xBB\xBF");
//
//                setlocale(LC_ALL, 'th_TH.TIS-620');
//                $i = -1;
//                $res = 0;
//                $data = [];
//                while (($rowData = fgetcsv($file, 10000, ",")) !== FALSE) {
//                    $i += 1;
//                    $catid = 0;
//                    $qty = 0;
//                    $price = 0;
//                    $cost = 0;
//                    if ($rowData[1] == '' || $i == 0) {
//                        continue;
//                    }
//
//                    $model_dup = \backend\models\Product::find()->where(['sku' => trim($rowData[1])])->one();
//                    if ($model_dup != null) {
//                        continue;
//                    }
//
//
//                    $modelx = new \backend\models\Product();
//                    // $modelx->code = $rowData[0];
//                    $modelx->code = $rowData[2];
//                    $modelx->sku = $rowData[2];
//                    $modelx->name = $rowData[1];
//                    $modelx->barcode = $rowData[3];
//                    $modelx->total_qty = $rowData[4];
//                    $modelx->sale_price = $rowData[5];
//                    $modelx->status = 1;
//                    if ($modelx->save(false)) {
//                        $res += 1;
//                    }
//                }
//                //    print_r($qty_text);return;
//
//                if ($res > 0) {
//                    $session = \Yii::$app->session;
//                    $session->setFlash('msg', 'นำเข้าข้อมูลเรียบร้อย');
//                    return $this->redirect(['index']);
//                } else {
//                    $session = \Yii::$app->session;
//                    $session->setFlash('msg-error', 'พบข้อมผิดพลาดนะ');
//                    return $this->redirect(['index']);
//                }
//                // }
//                fclose($file);
////            }
////        }
//            }
//            echo "ok";
//        }
//    }

    public function actionFinditem()
    {
        $html = '';
        $has_data = 0;
        //$model = \backend\models\Workqueue::find()->where(['is_invoice' => 0])->all();
        // $model = \backend\models\Stocksum::find()->where(['warehouse_id' => 7])->all();
        $model = \backend\models\Product::find()->where(['status'=>1])->all();
        if ($model) {
            $has_data = 1;
            foreach ($model as $value) {
                $onhand_qty = $this->getProductOnhand($value->id);
                $code = $value->name;
                $name = $value->name;
                $price = 0;
                $unit_id = $value->unit_id;
                $unit_name = \backend\models\Unit::findName($unit_id);
                $is_drummy  = '' ;// $value->is_special;
                $html .= '<tr>';
                $html .= '<td style="text-align: center">
                            <div class="btn btn-outline-success btn-sm" onclick="addselecteditem($(this))" data-var="' . $value->id . '">เลือก</div>
                            <input type="hidden" class="line-find-item-id" value="' . $value->id . '">
                            <input type="hidden" class="line-find-item-code" value="' . $code . '">
                            <input type="hidden" class="line-find-item-name" value="' . $name . '">
                            <input type="hidden" class="line-find-price" value="' . $price . '">
                            <input type="hidden" class="line-find-unit-id" value="' . $unit_id . '">
                            <input type="hidden" class="line-find-unit-name" value="' . $unit_name . '">
                            <input type="hidden" class="line-find-is-drummy" value="' . $is_drummy . '">
                           </td>';
                $html .= '<td style="text-align: left">' . $code . '</td>';
                $html .= '<td style="text-align: left">' . $name . '</td>';
                $html .= '<td style="text-align: left">' . $unit_name . '</td>';
                $html .= '<td style="text-align: left">' . $onhand_qty . '</td>';
                $html .= '</tr>';
            }
        }

        if ($has_data == 0) {
            $html .= '<tr>';
            $html .= '<td colspan="5" style="text-align: center;color: red;">ไม่พบข้อมูล</td>';
            $html .= '</tr>';
        }
        echo $html;
    }

    function getProductOnhand($product_id){
        return \common\models\StockSum::find()->where(['product_id' => $product_id])->sum('qty');
    }

    public function actionImportproduct()
    {
        $uploaded = UploadedFile::getInstanceByName('file_product');
        if (!empty($uploaded)) {
            //echo "ok";return;
            $upfiles = time() . "." . $uploaded->getExtension();
            // if ($uploaded->saveAs(Yii::$app->request->baseUrl . '/uploads/files/' . $upfiles)) {
            if ($uploaded->saveAs('../web/uploads/files/products/' . $upfiles)) {
                //  echo "okk";return;
                // $myfile = Yii::$app->request->baseUrl . '/uploads/files/' . $upfiles;
                $myfile = '../web/uploads/files/products/' . $upfiles;
                $file = fopen($myfile, "r+");
                fwrite($file, "\xEF\xBB\xBF");

                setlocale(LC_ALL, 'th_TH.TIS-620');
                $i = -1;
                $res = 0;
                $data = [];
                while (($rowData = fgetcsv($file, 10000, ",")) !== FALSE) {
                    $i += 1;
                    $catid = 0;
                    $qty = 0;
                    $price = 0;
                    $cost = 0;
                    if ($rowData[2] == '' || $i == 0) {
                        continue;
                    }

                    $model_dup = \backend\models\Product::find()->where(['name' => trim($rowData[0])])->one();
                    if ($model_dup != null) {
                        $new_stock_qty = 0;
                        if($rowData[5] != null || $rowData[5] != ''){
                            $new_stock_qty = $rowData[5];
                        }
                        $model_dup->description = $rowData[1];
                        $model_dup->remark = $rowData[6];
                        $model_dup->stock_qty = $new_stock_qty;
                        if($model_dup->save(false)){
                            $this->calStock($model_dup->id,1,$rowData[7],$rowData[5]);
                            $res+=1;
                        }                        continue;
                    }else{
                        //    echo "must new";
                        $modelx = new \backend\models\Product();
                        // $modelx->code = $rowData[0];
                        $modelx->name = trim($rowData[0]);
                        $modelx->description = trim($rowData[1]);
                        $modelx->product_group_id = $rowData[2]; // watch or phone or etc
                        $modelx->brand_id = $rowData[4];
                        $modelx->product_type_id = 1; // normal or custom
                        $modelx->type_id = 1; // 1 = new 2 = second used
                        $modelx->unit_id = 1;
                        $modelx->status = 1;
                        $modelx->cost_price = 0;
                        $modelx->sale_price = 0;
                        $modelx->stock_qty = 0;//$rowData[5];
                        $modelx->remark = $rowData[6];
                        //
                        if ($modelx->save()) {
                            $this->calStock($modelx->id,1,$rowData[7],$rowData[5]);
                            $res += 1;
                        }
                    }
                }
                //    print_r($qty_text);return;

                if ($res > 0) {
                    $session = \Yii::$app->session;
                    $session->setFlash('msg', 'นำเข้าข้อมูลเรียบร้อย');
                    return $this->redirect(['index']);
                } else {
                    $session = \Yii::$app->session;
                    $session->setFlash('msg-error', 'พบข้อมผิดพลาดนะ');
                    return $this->redirect(['index']);
                }
                // }
                fclose($file);
//            }
//        }
            }
        }
    }

    public function actionImportupdatestock()
    {
        $uploaded = UploadedFile::getInstanceByName('file_product');
        if (!empty($uploaded)) {
            //echo "ok";return;
            $upfiles = time() . "." . $uploaded->getExtension();
            // if ($uploaded->saveAs(Yii::$app->request->baseUrl . '/uploads/files/' . $upfiles)) {
            if ($uploaded->saveAs('../web/uploads/files/products/' . $upfiles)) {
                //  echo "okk";return;
                // $myfile = Yii::$app->request->baseUrl . '/uploads/files/' . $upfiles;
                $myfile = '../web/uploads/files/products/' . $upfiles;
                $file = fopen($myfile, "r+");
                fwrite($file, "\xEF\xBB\xBF");

                setlocale(LC_ALL, 'th_TH.TIS-620');
                $i = -1;
                $res = 0;
                $data = [];
                while (($rowData = fgetcsv($file, 10000, ",")) !== FALSE) {
                    $i += 1;
                    $catid = 0;
                    $qty = 0;
                    $price = 0;
                    $cost = 0;
                    if ($rowData[2] == '' || $i == 0) {
                        continue;
                    }

                    $model_dup = \backend\models\Product::find()->where(['name' => ltrim($rowData[0]),'description'=>ltrim($rowData[1])])->one();
                    if ($model_dup != null) {
                        $new_stock_qty = 0;
                        if($rowData[5] != null || $rowData[5] != ''){
                            $new_stock_qty = $rowData[5];
                        }
                        $model_dup->description = trim($rowData[1]);
                        $model_dup->remark = $rowData[6];
                        $model_dup->stock_qty = $new_stock_qty;
                        if($model_dup->save(false)){
                            $this->calStock($model_dup->id,1,$rowData[7],$rowData[5]);
                            $res+=1;
                        }
                        continue;
                    }else{
//                        //    echo "must new";
//                        $modelx = new \backend\models\Product();
//                        // $modelx->code = $rowData[0];
//                        $modelx->name = trim($rowData[0]);
//                        $modelx->description = trim($rowData[1]);
//                        $modelx->product_group_id = $rowData[2]; // watch or phone or etc
//                        $modelx->brand_id = $rowData[4];
//                        $modelx->product_type_id = 1; // normal or custom
//                        $modelx->type_id = 1; // 1 = new 2 = second used
//                        $modelx->unit_id = 1;
//                        $modelx->status = 1;
//                        $modelx->cost_price = 0;
//                        $modelx->sale_price = 0;
//                        $modelx->stock_qty = 0;//$rowData[5];
//                        $modelx->remark = $rowData[6];
//                        //
//                        if ($modelx->save(false)) {
//                            $this->calStock($modelx->id,1,$rowData[7],$rowData[5]);
//                            $res += 1;
//                        }
                    }


                }
                //    print_r($qty_text);return;

                if ($res > 0) {
                    $session = \Yii::$app->session;
                    $session->setFlash('msg', 'นำเข้าข้อมูลเรียบร้อย');
                    return $this->redirect(['index']);
                } else {
                    $session = \Yii::$app->session;
                    $session->setFlash('msg-error', 'พบข้อมผิดพลาดนะ');
                    return $this->redirect(['index']);
                }
                // }
                fclose($file);
//            }
//        }
            }
        }
    }

    public function calStock($product_id,$stock_type_id,$warehouse_name,$qty){

        $warehouse_id = 0;
        if($warehouse_name!='' || $warehouse_name!=null){
            $warehouse = \common\models\Warehouse::find()->where(['name'=>ltrim($warehouse_name)])->one();
            if($warehouse){
                $warehouse_id = $warehouse->id;
            }else{
                    $warehouse = new \common\models\Warehouse();
                    $warehouse->name = ltrim($warehouse_name);
                    $warehouse->description = ltrim($warehouse_name);
                    $warehouse->status = 1;
                    if($warehouse->save(false)){
                        $warehouse_id = $warehouse->id;
                    }
            }
        }

        if($product_id && $stock_type_id && $qty){
            if($stock_type_id == 1){ // stock in
                $model = \common\models\StockSum::find()->where(['product_id'=>$product_id,'warehouse_id'=>$warehouse_id])->one();
                if($model){
                    $model->qty = $qty; // initial stock
                    $model->reserv_qty = 0; // reset reserv to 0
                    if($model->save(false)){
                       $this->calUpdateProductStock($product_id);
                    }
                }else{
                    $model = new \common\models\StockSum();
                    $model->product_id = $product_id;
                    $model->warehouse_id = $warehouse_id;
                    $model->qty = $qty;
                    $model->reserv_qty = 0;
                    $model->updated_at = date('Y-m-d H:i:s');
                    if($model->save(false)){
                        $this->calUpdateProductStock($product_id);
                    }
                }
            }
        }
    }

    public function calUpdateProductStock($product_id){
        if($product_id){
            $model_stock = \backend\models\Stocksum::find()->where(['product_id'=>$product_id])->all();
            if($model_stock){
                $all_stock = 0;
                foreach($model_stock as $model){
                    $res_qty = $model->reserv_qty != null ? $model->reserv_qty : 0;
                    $all_stock += ($model->qty + $res_qty);
                }

                \backend\models\Product::updateAll(['stock_qty'=>$all_stock],['id'=>$product_id]);
            }
        }
    }

    /**
     * AJAX action for Select2 widget
     * Returns product list in JSON format with stock information
     */
    public function actionProductList($q = null, $page = 1, $warehouse_id = null)
    {
        \Yii::$app->response->format = Response::FORMAT_JSON;

        $limit = 20; // Number of items per page
        $offset = ($page - 1) * $limit;

        $query = Product::find()
            ->alias('p')
            ->select([
                'p.id',
                'p.code',
                'p.name',
                'p.sale_price',
                'p.unit_id',
                'p.photo',
                // ถ้ามี stock table แยกตาม warehouse
                // 'COALESCE(s.qty, 0) as stock_qty'
            ])
            ->where(['p.status' => 1]); // Only active products

        // Join กับ stock table ถ้ามี
        /*
        if ($warehouse_id) {
            $query->leftJoin(['s' => 'product_stock'],
                'p.id = s.product_id AND s.warehouse_id = :warehouse_id',
                [':warehouse_id' => $warehouse_id]
            );
        }
        */

        if (!empty($q)) {
            $query->andWhere(['or',
                ['like', 'p.code', $q],
                ['like', 'p.name', $q],
                ['like', 'p.description', $q],
            ]);
        }

        $countQuery = clone $query;
        $count = $countQuery->count();

        $products = $query
            ->orderBy(['p.name' => SORT_ASC])
            ->limit($limit)
            ->offset($offset)
            ->asArray()
            ->all();

        $results = [];
        foreach ($products as $product) {
            // Get stock quantity for specific warehouse
            $stockQty = $this->getProductStock($product['id'], $warehouse_id);

            // Get unit name
            $unit = \backend\models\Unit::findOne($product['unit_id']);
            $unitName = $unit ? $unit->name : 'ชิ้น';

            $results[] = [
                'id' => $product['id'],
                'text' => '[' . $product['code'] . '] ' . $product['name'],
                'code' => $product['code'],
                'name' => $product['name'],
                'price' => $product['sale_price'],
                'stock_qty' => $stockQty,
                'unit' => $unitName,
                'photo' => $product['photo'],
            ];
        }

        return [
            'results' => $results,
            'pagination' => [
                'more' => ($offset + $limit) < $count,
            ],
        ];
    }

    /**
     * Get product details with stock information
     */
    public function actionGetProductDetail($id, $warehouse_id = null)
    {
        \Yii::$app->response->format = Response::FORMAT_JSON;

        $product = Product::find()
            ->where(['id' => $id])
            ->one();

        if ($product) {
            $stockQty = $this->getProductStock($id, $warehouse_id);
            $unit = \backend\models\Unit::findOne($product->unit_id);

            return [
                'id' => $product->id,
                'code' => $product->code,
                'name' => $product->name,
                'unit_price' => $product->cost_price,
                'cost_price' => $product->cost_price,
                'sale_price' => $product->sale_price,
                'stock_qty' => $stockQty,
                'unit' => $unit ? $unit->name : 'ชิ้น',
                'description' => $product->description,
                'photo' => $product->photo,
            ];
        }

        return null;
    }

    /**
     * Get product stock for specific warehouse
     */
    private function getProductStock($product_id, $warehouse_id = null)
    {
        // ถ้ามี table product_stock แยกตาม warehouse
        /*
        if ($warehouse_id) {
            $stock = ProductStock::find()
                ->where(['product_id' => $product_id, 'warehouse_id' => $warehouse_id])
                ->one();
            return $stock ? $stock->qty : 0;
        }
        */

        // ถ้าเก็บ stock ใน product table
        $product = Product::findOne($product_id);
        return $product ? $product->stock_qty : 0;

        // หรือคำนวณจาก journal_trans
        /*
        $inQty = (new Query())
            ->from('journal_trans_line jtl')
            ->innerJoin('journal_trans jt', 'jtl.journal_trans_id = jt.id')
            ->where(['jtl.product_id' => $product_id])
            ->andWhere(['jt.trans_type_id' => 1]) // สมมติ 1 = รับเข้า
            ->andWhere(['jt.status' => 1]);

        if ($warehouse_id) {
            $inQty->andWhere(['jt.warehouse_id' => $warehouse_id]);
        }

        $totalIn = $inQty->sum('jtl.qty') ?: 0;

        // คำนวณจำนวนที่ออกไป
        $outQty = (new Query())
            ->from('journal_trans_line jtl')
            ->innerJoin('journal_trans jt', 'jtl.journal_trans_id = jt.id')
            ->where(['jtl.product_id' => $product_id])
            ->andWhere(['jt.trans_type_id' => 2]) // สมมติ 2 = จ่ายออก
            ->andWhere(['jt.status' => 1]);

        if ($warehouse_id) {
            $outQty->andWhere(['jt.warehouse_id' => $warehouse_id]);
        }

        $totalOut = $outQty->sum('jtl.qty') ?: 0;

        return $totalIn - $totalOut;
        */
    }

    /**
     * Check product availability before save
     */
    public function actionCheckStock()
    {
        \Yii::$app->response->format = Response::FORMAT_JSON;

        $product_id = \Yii::$app->request->post('product_id');
        $warehouse_id = \Yii::$app->request->post('warehouse_id');
        $qty = \Yii::$app->request->post('qty', 0);

        $stockQty = $this->getProductStock($product_id, $warehouse_id);

        return [
            'available' => $stockQty >= $qty,
            'stock_qty' => $stockQty,
            'requested_qty' => $qty,
            'message' => $stockQty >= $qty ?
                'สินค้ามีเพียงพอ' :
                'สินค้าไม่เพียงพอ (คงเหลือ: ' . $stockQty . ')'
        ];
    }

    /**
     * Batch check stock for multiple products
     */
    public function actionBatchCheckStock()
    {
        \Yii::$app->response->format = Response::FORMAT_JSON;

        $items = \Yii::$app->request->post('items', []);
        $warehouse_id = \Yii::$app->request->post('warehouse_id');

        $results = [];
        $hasError = false;

        foreach ($items as $item) {
            $product_id = $item['product_id'] ?? null;
            $qty = $item['qty'] ?? 0;

            if ($product_id) {
                $stockQty = $this->getProductStock($product_id, $warehouse_id);
                $product = Product::findOne($product_id);

                $available = $stockQty >= $qty;
                if (!$available) {
                    $hasError = true;
                }

                $results[] = [
                    'product_id' => $product_id,
                    'product_name' => $product ? $product->name : '',
                    'available' => $available,
                    'stock_qty' => $stockQty,
                    'requested_qty' => $qty,
                ];
            }
        }

        return [
            'success' => !$hasError,
            'items' => $results,
            'message' => $hasError ? 'มีสินค้าบางรายการไม่เพียงพอ' : 'สินค้าทุกรายการมีเพียงพอ'
        ];
    }

    public function actionBulkDelete()
    {
        \Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;

        $ids = \Yii::$app->request->post('ids', []);
        if (!empty($ids)) {
            Product::deleteAll(['id' => $ids]);
            return ['success' => true];
        }

        return ['success' => false, 'message' => 'No IDs received'];
    }

    public function actionGetmakerproduct(){
        $id = \Yii::$app->request->post('id');
        $html = '';
        if ($id) {
            $model = \common\models\ViewProductMakerOnhand::find()->where(['product_id' => $id])->andFilterWhere(['!=','status',1])->orderBy(['party_id' => SORT_ASC])->all();
            if ($model) {
                foreach ($model as $value) {
                    $html .= '<tr>';
                    $html .= '<td>' . $value->watchmaker_name . '</td>';
                    $html .= '<td>' . $value->product_name.' '.$value->description . '</td>';
                    $html .= '<td>' . $value->qty . '</td>';
                    $html .= '</tr>';
                }
            }
        }
        echo $html;
    }

    public function actionExportProducts()
    {
        // รับ parameters จาก request
        $searchModel = new ProductSearch();
        $params = Yii::$app->request->queryParams;

        // สร้าง base SQL query
        $sql = "SELECT w.name as warehouse_name,
                   st.qty,
                   p.name,
                   p.description,
                   p.product_group_id,
                   p.unit_id,
                   p.brand_id,
                   p.remark,
                   p.cost_price,
                   p.sale_price,
                   p.product_type_id,
                   pb.name as brand_name,
                   pg.name as product_group_name,
                   u.name as unit_name
            FROM product as p 
            LEFT JOIN stock_sum as st on p.id = st.product_id 
            LEFT JOIN warehouse as w on st.warehouse_id = w.id
            LEFT JOIN product_brand as pb on p.brand_id = pb.id
            LEFT JOIN product_group as pg on p.product_group_id = pg.id
            LEFT JOIN unit as u on p.unit_id = u.id
            WHERE 1=1";

        $sqlParams = [];

        // เพิ่มเงื่อนไขการกรองตาม parameters
        if (isset($params['ProductSearch'])) {
            $search = $params['ProductSearch'];

            // Global Search - ค้นหาใน name และ description
            if (!empty($search['globalSearch'])) {
                $sql .= " AND (p.name LIKE :globalSearch OR p.description LIKE :globalSearch)";
                $sqlParams[':globalSearch'] = '%' . $search['globalSearch'] . '%';
            }

            // Brand filter
            if (!empty($search['brand_id'])) {
                $sql .= " AND p.brand_id = :brand_id";
                $sqlParams[':brand_id'] = $search['brand_id'];
            }

            // Product Type filter
            if (!empty($search['product_type_id'])) {
                $sql .= " AND p.product_type_id = :product_type_id";
                $sqlParams[':product_type_id'] = $search['product_type_id'];
            }

//            // Party (Watchmaker) filter
//            if (!empty($search['party_id'])) {
//                $sql .= " AND p.party_id = :party_id";
//                $sqlParams[':party_id'] = $search['party_id'];
//            }

            // Warehouse filter
            if (!empty($search['warehouse_id'])) {
                $sql .= " AND st.warehouse_id = :warehouse_id";
                $sqlParams[':warehouse_id'] = $search['warehouse_id'];
            }

            // Stock filter
            if (isset($search['stock_empty']) && $search['stock_empty'] !== '') {
                if ($search['stock_empty'] == '1') {
                    // สต๊อก 0
                    $sql .= " AND (st.qty = 0 OR st.qty IS NULL)";
                } elseif ($search['stock_empty'] == '2') {
                    // สต๊อกมากกว่า 0
                    $sql .= " AND st.qty > 0";
                }
                // ถ้า stock_empty = 0 (ทั้งหมด) ไม่ต้องเพิ่มเงื่อนไข
            }
        }

        $sql .= " ORDER BY p.name ASC";

        // Execute query with parameters
        $command = Yii::$app->db->createCommand($sql);
        foreach ($sqlParams as $key => $value) {
            $command->bindValue($key, $value);
        }
        $users = $command->queryAll();

        // Create new Spreadsheet object
        $spreadsheet = new Spreadsheet();
        $sheet = $spreadsheet->getActiveSheet();

        // Set document properties
        $spreadsheet->getProperties()
            ->setCreator('Your App Name')
            ->setLastModifiedBy('Your App Name')
            ->setTitle('Product Export')
            ->setSubject('Product Data')
            ->setDescription('Exported product data from the application');

        // Set column headers based on user permissions
        if(Yii::$app->user->can('Super user') || Yii::$app->user->can('System Administrator')) {
            $headers = [
                'A1' => 'Name',
                'B1' => 'Description',
                'C1' => 'Product Group',
                'D1' => 'Unit',
                'E1' => 'Brand',
                'F1' => 'Qty',
                'G1' => 'Note',
                'H1' => 'Warehouse',
                'I1' => 'Cost Price',
                'J1' => 'Sale Price',
            ];
            $lastColumn = 'J';
        } else {
            $headers = [
                'A1' => 'Name',
                'B1' => 'Description',
                'C1' => 'Product Group',
                'D1' => 'Unit',
                'E1' => 'Brand',
                'F1' => 'Qty',
                'G1' => 'Note',
                'H1' => 'Warehouse',
                'I1' => 'Sale Price',
            ];
            $lastColumn = 'I';
        }

        // Apply headers
        foreach ($headers as $cell => $value) {
            $sheet->setCellValue($cell, $value);
        }

        // Style the header row
        $headerStyle = [
            'font' => [
                'bold' => true,
                'size' => 12,
                'color' => ['rgb' => 'FFFFFF']
            ],
            'fill' => [
                'fillType' => Fill::FILL_SOLID,
                'startColor' => ['rgb' => '4472C4']
            ],
            'alignment' => [
                'horizontal' => Alignment::HORIZONTAL_CENTER,
                'vertical' => Alignment::VERTICAL_CENTER
            ],
            'borders' => [
                'allBorders' => [
                    'borderStyle' => Border::BORDER_THIN,
                    'color' => ['rgb' => '000000']
                ]
            ]
        ];

        $sheet->getStyle('A1:' . $lastColumn . '1')->applyFromArray($headerStyle);

        // Set column widths
        $columnWidths = ['A' => 20, 'B' => 30, 'C' => 20, 'D' => 15, 'E' => 20,
            'F' => 10, 'G' => 30, 'H' => 20, 'I' => 15, 'J' => 15];

        foreach ($columnWidths as $col => $width) {
            $sheet->getColumnDimension($col)->setWidth($width);
        }

        // Fill data rows
        $row = 2;
        foreach ($users as $user) {
            if((int)$user['qty']<=0)continue;
            $sheet->setCellValue('A' . $row, $user['name']);
            $sheet->setCellValue('B' . $row, $user['description']);
            $sheet->setCellValue('C' . $row, $user['product_group_name']); // แสดงชื่อแทน ID
            $sheet->setCellValue('D' . $row, $user['unit_name']); // แสดงชื่อแทน ID
            $sheet->setCellValue('E' . $row, $user['brand_name']); // แสดงชื่อแทน ID
            $sheet->setCellValue('F' . $row, $user['qty'] == null ? 0 : $user['qty']);
            $sheet->setCellValue('G' . $row, $user['remark']);
            $sheet->setCellValue('H' . $row, $user['warehouse_name']);

            if(Yii::$app->user->can('Super user') || Yii::$app->user->can('System Administrator')) {
                $sheet->setCellValue('I' . $row, $user['cost_price']);
                $sheet->setCellValue('J' . $row, $user['sale_price']);
            } else {
                $sheet->setCellValue('I' . $row, $user['sale_price']);
            }
            $row++;
        }

        // Apply borders to data
        $dataRange = 'A1:' . $lastColumn . ($row - 1);
        $sheet->getStyle($dataRange)->getBorders()->getAllBorders()
            ->setBorderStyle(Border::BORDER_THIN)
            ->getColor()->setRGB('CCCCCC');

        // Generate filename with current filters info
        $filename = 'products_export_' . date('Y-m-d_H-i-s');
        if (!empty($sqlParams)) {
            $filename .= '_filtered';
        }
        $filename .= '.xlsx';

        // Set response headers for download
        Yii::$app->response->format = Response::FORMAT_RAW;
        Yii::$app->response->headers->add('Content-Type', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        Yii::$app->response->headers->add('Content-Disposition', 'attachment;filename="' . $filename . '"');
        Yii::$app->response->headers->add('Cache-Control', 'max-age=0');

        // Write file to output
        $writer = new Xlsx($spreadsheet);

        ob_start();
        $writer->save('php://output');
        $content = ob_get_clean();

        return $content;
    }

    public function actionExportProductsOld()
    {
        // Get data from your model
       // $users = Product::find()->joinWith('stocksum')->all();

        $users = null;
        $sql = "SELECT w.name as warehouse_name,st.qty,p.name,p.description,p.product_group_id,p.unit_id,p.brand_id,p.remark,p.cost_price,p.sale_price
                FROM product as p 
                    left join stock_sum as st on p.id = st.product_id 
                    left join warehouse as w on st.warehouse_id = w.id ORDER BY p.name ASC";
        $users = Yii::$app->db->createCommand($sql)->queryAll();

        // Create new Spreadsheet object
        $spreadsheet = new Spreadsheet();
        $sheet = $spreadsheet->getActiveSheet();

        // Set document properties
        $spreadsheet->getProperties()
            ->setCreator('Your App Name')
            ->setLastModifiedBy('Your App Name')
            ->setTitle('Product Export')
            ->setSubject('Product Data')
            ->setDescription('Exported product data from the application');

        // Set column headers

        if(Yii::$app->user->can('Super user') || Yii::$app->user->can('System Administrator')) {
            $headers = [
                'A1' => 'Name',
                'B1' => 'Description',
                'C1' => 'Product Type',
                'D1' => 'Unit',
                'E1' => 'Brand',
                'F1' => 'Qty',
                'G1' => 'Note',
                'H1' => 'Warehouse',
                'I1' => 'Cost',
                'J1' => 'SalePrice',
            ];

            // Apply headers
            foreach ($headers as $cell => $value) {
                $sheet->setCellValue($cell, $value);
            }

            // Style the header row
            $headerStyle = [
                'font' => [
                    'bold' => true,
                    'size' => 12,
                    'color' => ['rgb' => 'FFFFFF']
                ],
                'fill' => [
                    'fillType' => Fill::FILL_SOLID,
                    'startColor' => ['rgb' => '4472C4']
                ],
                'alignment' => [
                    'horizontal' => Alignment::HORIZONTAL_CENTER,
                    'vertical' => Alignment::VERTICAL_CENTER
                ],
                'borders' => [
                    'allBorders' => [
                        'borderStyle' => Border::BORDER_THIN,
                        'color' => ['rgb' => '000000']
                    ]
                ]
            ];

            $sheet->getStyle('A1:J1')->applyFromArray($headerStyle);

            // Set column widths
            $sheet->getColumnDimension('A')->setWidth(10);
            $sheet->getColumnDimension('B')->setWidth(20);
            $sheet->getColumnDimension('C')->setWidth(30);
            $sheet->getColumnDimension('D')->setWidth(15);
            $sheet->getColumnDimension('E')->setWidth(20);
            $sheet->getColumnDimension('F')->setWidth(20);
            $sheet->getColumnDimension('G')->setWidth(20);
            $sheet->getColumnDimension('H')->setWidth(20);
            $sheet->getColumnDimension('I')->setWidth(20);
            $sheet->getColumnDimension('J')->setWidth(20);

            // Fill data rows
            $row = 2;
//        foreach ($users as $user) {
//            $sheet->setCellValue('A' . $row, $user->name);
//            $sheet->setCellValue('B' . $row, $user->description);
//            $sheet->setCellValue('C' . $row, $user->product_group_id);
//            $sheet->setCellValue('D' . $row, $user->unit_id);
//            $sheet->setCellValue('E' . $row, $user->brand_id);
//            $sheet->setCellValue('F' . $row, $user->stock_qty);
//            $sheet->setCellValue('G' . $row, $user->remark);
//            $sheet->setCellValue('H' . $row, $user->stocksum->warehouse_id);
//            $row++;
//        }
            for ($i = 0; $i < count($users); $i++) {
                $sheet->setCellValue('A' . $row, $users[$i]['name']);
                $sheet->setCellValue('B' . $row, $users[$i]['description']);
                $sheet->setCellValue('C' . $row, $users[$i]['product_group_id']);
                $sheet->setCellValue('D' . $row, $users[$i]['unit_id']);
                $sheet->setCellValue('E' . $row, $users[$i]['brand_id']);
                $sheet->setCellValue('F' . $row, $users[$i]['qty'] == null ? 0 : $users[$i]['qty']);
                $sheet->setCellValue('G' . $row, $users[$i]['remark']);
                $sheet->setCellValue('H' . $row, $users[$i]['warehouse_name']);
                $sheet->setCellValue('I' . $row, $users[$i]['cost_price']);
                $sheet->setCellValue('J' . $row, $users[$i]['sale_price']);
                $row++;
            }
        }else{
            $headers = [
                'A1' => 'Name',
                'B1' => 'Description',
                'C1' => 'Product Type',
                'D1' => 'Unit',
                'E1' => 'Brand',
                'F1' => 'Qty',
                'G1' => 'Note',
                'H1' => 'Warehouse',
                'I1' => 'SalePrice',
            ];

            // Apply headers
            foreach ($headers as $cell => $value) {
                $sheet->setCellValue($cell, $value);
            }

            // Style the header row
            $headerStyle = [
                'font' => [
                    'bold' => true,
                    'size' => 12,
                    'color' => ['rgb' => 'FFFFFF']
                ],
                'fill' => [
                    'fillType' => Fill::FILL_SOLID,
                    'startColor' => ['rgb' => '4472C4']
                ],
                'alignment' => [
                    'horizontal' => Alignment::HORIZONTAL_CENTER,
                    'vertical' => Alignment::VERTICAL_CENTER
                ],
                'borders' => [
                    'allBorders' => [
                        'borderStyle' => Border::BORDER_THIN,
                        'color' => ['rgb' => '000000']
                    ]
                ]
            ];

            $sheet->getStyle('A1:I1')->applyFromArray($headerStyle);

            // Set column widths
            $sheet->getColumnDimension('A')->setWidth(10);
            $sheet->getColumnDimension('B')->setWidth(20);
            $sheet->getColumnDimension('C')->setWidth(30);
            $sheet->getColumnDimension('D')->setWidth(15);
            $sheet->getColumnDimension('E')->setWidth(20);
            $sheet->getColumnDimension('F')->setWidth(20);
            $sheet->getColumnDimension('G')->setWidth(20);
            $sheet->getColumnDimension('H')->setWidth(20);
            $sheet->getColumnDimension('I')->setWidth(20);

            // Fill data rows
            $row = 2;
//        foreach ($users as $user) {
//            $sheet->setCellValue('A' . $row, $user->name);
//            $sheet->setCellValue('B' . $row, $user->description);
//            $sheet->setCellValue('C' . $row, $user->product_group_id);
//            $sheet->setCellValue('D' . $row, $user->unit_id);
//            $sheet->setCellValue('E' . $row, $user->brand_id);
//            $sheet->setCellValue('F' . $row, $user->stock_qty);
//            $sheet->setCellValue('G' . $row, $user->remark);
//            $sheet->setCellValue('H' . $row, $user->stocksum->warehouse_id);
//            $row++;
//        }
            for ($i = 0; $i < count($users); $i++) {
                $sheet->setCellValue('A' . $row, $users[$i]['name']);
                $sheet->setCellValue('B' . $row, $users[$i]['description']);
                $sheet->setCellValue('C' . $row, $users[$i]['product_group_id']);
                $sheet->setCellValue('D' . $row, $users[$i]['unit_id']);
                $sheet->setCellValue('E' . $row, $users[$i]['brand_id']);
                $sheet->setCellValue('F' . $row, $users[$i]['qty'] == null ? 0 : $users[$i]['qty']);
                $sheet->setCellValue('G' . $row, $users[$i]['remark']);
                $sheet->setCellValue('H' . $row, $users[$i]['warehouse_name']);
                $sheet->setCellValue('I' . $row, $users[$i]['sale_price']);
                $row++;
            }
        }

        // Apply borders to data
        $dataRange = 'A1:J1' . ($row - 1);
        $sheet->getStyle($dataRange)->getBorders()->getAllBorders()
            ->setBorderStyle(Border::BORDER_THIN)
            ->getColor()->setRGB('CCCCCC');

        // Set response headers for download
        \Yii::$app->response->format = Response::FORMAT_RAW;
        \Yii::$app->response->headers->add('Content-Type', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        \Yii::$app->response->headers->add('Content-Disposition', 'attachment;filename="products_export_' . date('Y-m-d_H-i-s') . '.xlsx"');
        \Yii::$app->response->headers->add('Cache-Control', 'max-age=0');

        // Write file to output
        $writer = new Xlsx($spreadsheet);

        ob_start();
        $writer->save('php://output');
        $content = ob_get_clean();

        return $content;
    }

    public function actionExportCheckStock()
    {
        $spreadsheet = new Spreadsheet();
        $sheet = $spreadsheet->getActiveSheet();

        // Header
        $headers = [
            'A1' => 'Code',
            'B1' => 'Name',
            'C1' => 'Master Stock Qty',
            'D1' => 'Warehouse',
            'E1' => 'Warehouse Qty',
            'F1' => 'Reserve Qty',
            'G1' => 'Total (Qty + Reserve)',
            'H1' => 'Status',
        ];

        foreach ($headers as $cell => $value) {
            $sheet->setCellValue($cell, $value);
        }

        $headerStyle = [
            'font' => ['bold' => true],
            'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER],
            'borders' => ['bottom' => ['borderStyle' => Border::BORDER_THIN]]
        ];
        $sheet->getStyle('A1:H1')->applyFromArray($headerStyle);

        // Fetch Data
        $sql = "SELECT p.id, p.code, p.name, p.stock_qty, s.qty, s.reserv_qty, w.name as warehouse_name 
                FROM product p 
                LEFT JOIN stock_sum s ON p.id = s.product_id 
                LEFT JOIN warehouse w ON s.warehouse_id = w.id
                WHERE p.status = 1
                ORDER BY p.code, w.name";
        $data = Yii::$app->db->createCommand($sql)->queryAll();

        // Pre-calculate sum per product
        $productSums = [];
        foreach ($data as $item) {
            $pid = $item['id'];
            if (!isset($productSums[$pid])) {
                $productSums[$pid] = 0;
            }
            $qty = isset($item['qty']) ? (float)$item['qty'] : 0;
            $res = isset($item['reserv_qty']) ? (float)$item['reserv_qty'] : 0;
            $productSums[$pid] += ($qty + $res);
        }

        $row = 2;
        foreach ($data as $item) {
            $pid = $item['id'];
            $stock_qty = (float)$item['stock_qty'];
            $wh_qty = isset($item['qty']) ? (float)$item['qty'] : 0;
            $res_qty = isset($item['reserv_qty']) ? (float)$item['reserv_qty'] : 0;
            $line_total = $wh_qty + $res_qty;
            
            $total_sum = isset($productSums[$pid]) ? $productSums[$pid] : 0;
            
            $status = 'Match';
            if (abs($stock_qty - $total_sum) > 0.0001) {
                if ($stock_qty > $total_sum) {
                    $status = 'Master > Sum (Diff: ' . ($stock_qty - $total_sum) . ')';
                } else {
                    $status = 'Master < Sum (Diff: ' . ($stock_qty - $total_sum) . ')';
                }
            }

            $sheet->setCellValue('A' . $row, $item['code']);
            $sheet->setCellValue('B' . $row, $item['name']);
            $sheet->setCellValue('C' . $row, $stock_qty);
            $sheet->setCellValue('D' . $row, $item['warehouse_name'] ?? '-');
            $sheet->setCellValue('E' . $row, $wh_qty);
            $sheet->setCellValue('F' . $row, $res_qty);
            $sheet->setCellValue('G' . $row, $line_total);
            $sheet->setCellValue('H' . $row, $status);
            
            // Highlight mismatch rows
            if ($status !== 'Match') {
                 $sheet->getStyle('H' . $row)->getFont()->getColor()->setRGB('FF0000');
            }

            $row++;
        }

        foreach(range('A','H') as $columnID) {
            $sheet->getColumnDimension($columnID)->setAutoSize(true);
        }

        // Set response headers for download
        \Yii::$app->response->format = Response::FORMAT_RAW;
        \Yii::$app->response->headers->add('Content-Type', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        \Yii::$app->response->headers->add('Content-Disposition', 'attachment;filename="stock_check_export_' . date('Y-m-d_H-i-s') . '.xlsx"');
        \Yii::$app->response->headers->add('Cache-Control', 'max-age=0');

        $writer = new Xlsx($spreadsheet);
        ob_start();
        $writer->save('php://output');
        $content = ob_get_clean();

        return $content;
    }

    public function actionCostHistory()
    {
        $search = \Yii::$app->request->get('search');
        $product = null;
        $history = [];
        $current_qty = 0;
        $current_cost = 0;

        if ($search) {
            $product = \backend\models\Product::find()->where(['name' => trim($search)])->one();
            if (!$product) {
                \Yii::$app->session->setFlash('error', 'ไม่พบสินค้าจากรหัสที่ค้นหา');
            } else {
                $product_id = $product->id;
                $current_cost = $product && $product->cost_price > 0 ? (float)$product->cost_price : 0;
                
                $sql = "SELECT jt.journal_no, jt.trans_date, jl.qty, jl.cost_price, jl.line_price, jt.stock_type_id, jt.trans_type_id
                        FROM journal_trans_line jl 
                        INNER JOIN journal_trans jt ON jl.journal_trans_id = jt.id 
                        WHERE jl.product_id = :product_id 
                        AND (jt.status IS NULL OR jt.status NOT IN (4, 300))
                        AND (jl.status IS NULL OR jl.status != 300)
                        AND jl.qty > 0
                        AND jt.trans_type_id NOT IN (9, 12, 13, 14, 15, 16)
                        ORDER BY jt.trans_date ASC, jt.id ASC, jl.id ASC";
                
                $transactions = \Yii::$app->db->createCommand($sql, [':product_id' => $product_id])->queryAll();
                
                foreach ($transactions as $trans) {
                    $qty = (float)$trans['qty'];
                    $cost = (float)($trans['cost_price'] > 0 ? $trans['cost_price'] : ($trans['line_price'] ?? 0));
                    $stock_type = (int)$trans['stock_type_id'];
                    $trans_type = (int)$trans['trans_type_id'];

                    $step = [
                        'journal_no' => $trans['journal_no'],
                        'trans_date' => $trans['trans_date'],
                        'trans_type_id' => $trans_type,
                        'stock_type_id' => $stock_type,
                        'qty' => $qty,
                        'cost_price' => $cost,
                        'prev_qty' => $current_qty,
                        'prev_cost' => $current_cost,
                        'action' => '',
                        'new_qty' => $current_qty,
                        'new_cost' => $current_cost,
                    ];

                    if ($stock_type == 1) { // IN
                        $step['action'] = 'IN';
                        if (in_array($trans_type, [1, 10]) && $cost > 0) {
                            if ($current_qty <= 0) {
                                $current_cost = $cost;
                                $current_qty = $qty;
                            } else {
                                $total_value = ($current_qty * $current_cost) + ($qty * $cost);
                                $current_qty += $qty;
                                $current_cost = $total_value / $current_qty;
                            }
                            $step['action'] .= ' (คำนวณเฉลี่ย)';
                        } else {
                            $current_qty += $qty;
                            $step['action'] .= ' (รับเข้าไม่คิดเฉลี่ย)';
                        }
                    } else if ($stock_type == 2) { // OUT
                        $step['action'] = 'OUT (ตัดจำนวน)';
                        $current_qty -= $qty;
                        if ($current_qty < 0) $current_qty = 0;
                    }

                    $step['new_qty'] = $current_qty;
                    $step['new_cost'] = $current_cost;
                    
                    $history[] = $step;
                }
            }
        }

        return $this->render('cost-history', [
            'search' => $search,
            'product' => $product,
            'history' => $history,
        ]);
    }

    /**
     * Directly adjust reserved/loan qty for a product (e.g. ?r=product/set-reserve&id=123&qty=0)
     */
    public function actionSetReserve($id, $qty = 0)
    {
        \Yii::$app->response->format = Response::FORMAT_JSON;
        $userId = (!\Yii::$app->user->isGuest) ? (int)\Yii::$app->user->id : 0;
        return \backend\models\Stocksum::setReserveQty((int)$id, (float)$qty, $userId);
    }

    /**
     * Manually recalculate moving average cost for a product.
     */
    public function actionRecalculateCostAvg($id)
    {
        $model = $this->findModel($id);
        $old_avg = (float)$model->cost_avg;
        $new_avg = (float)\backend\models\Product::recalculateCostAvg($model->id);
        $msg = "คำนวณต้นทุนเฉลี่ยสินค้า {$model->name} ใหม่เรียบร้อยแล้ว (เดิม: " . number_format($old_avg, 2) . " → ใหม่: " . number_format($new_avg, 2) . " บาท)";

        if (\Yii::$app->request->isAjax) {
            \Yii::$app->response->format = Response::FORMAT_JSON;
            return [
                'success' => true,
                'old_avg' => $old_avg,
                'new_avg' => $new_avg,
                'message' => $msg,
            ];
        }

        \Yii::$app->session->setFlash('success', $msg);
        return $this->redirect(\Yii::$app->request->referrer ?: ['view', 'id' => $model->id]);
    }

}
