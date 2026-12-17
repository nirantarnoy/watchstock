<?php

use backend\models\StocktransSearch;
use kartik\grid\GridView;
use yii\helpers\Html;
use yii\widgets\DetailView;
use yii\widgets\LinkPager;

/** @var yii\web\View $this */
/** @var backend\models\Product $model */

$this->title = $model->name;
$this->params['breadcrumbs'][] = ['label' => 'สินค้า', 'url' => ['index']];
$this->params['breadcrumbs'][] = $this->title;
\yii\web\YiiAsset::register($this);
?>
<div class="product-view">
    <?php
    $flashSuccess = \Yii::$app->session->getFlash('success');
    $flashError = \Yii::$app->session->getFlash('error');
    ?>
    <?php if (!empty($flashSuccess)): ?>
        <div class="alert alert-success alert-dismissible fade show" role="alert">
            <i class="fa fa-check-circle"></i> <?= Html::encode($flashSuccess) ?>
            <button type="button" class="close" data-dismiss="alert" aria-label="Close"><span aria-hidden="true">&times;</span></button>
        </div>
    <?php endif; ?>
    <?php if (!empty($flashError)): ?>
        <div class="alert alert-danger alert-dismissible fade show" role="alert">
            <i class="fa fa-exclamation-circle"></i> <?= Html::encode($flashError) ?>
            <button type="button" class="close" data-dismiss="alert" aria-label="Close"><span aria-hidden="true">&times;</span></button>
        </div>
    <?php endif; ?>

    <p>
        <?= Html::a('Update', ['update', 'id' => $model->id], ['class' => 'btn btn-primary']) ?>
        <?= Html::a('Delete', ['delete', 'id' => $model->id], [
            'class' => 'btn btn-danger',
            'data' => [
                'confirm' => 'Are you sure you want to delete this item?',
                'method' => 'post',
            ],
        ]) ?>
    </p>
    <?php
    $attributes = [
        'name',
        'description',
        [
            'attribute' => 'product_group_id',
            'value' => function ($data) {
                return \backend\models\Productgroup::findName($data->product_group_id);
            }
        ],
        [
            'attribute' => 'brand_id',
            'value' => function ($data) {
                return \backend\models\Productbrand::findName($data->brand_id);
            }
        ],


        [
            'attribute' => 'status',
            'format' => 'raw',
            'value' => function ($model) {
                return $model->status == 1 ? '<div class="badge badge-success" style="padding: 10px;">ใช้งาน</div>' : '<div class="badge badge-secondary">ไม่ใช้งาน</div>';
            }
        ],
        [
            'attribute' => 'created_at',
            'format' => ['date', 'php:d-m-Y H:i:s'],
        ],
        [
            'attribute' => 'created_by',
            'value' => function ($model) {
                return \backend\models\User::findName($model->created_by);
            }
        ],
        [
            'attribute' => 'updated_at',
            'format' => ['date', 'php:d-m-Y H:i:s'],
        ],
        [
            'attribute' => 'updated_by',
            'value' => function ($model) {
                return \backend\models\User::findName($model->updated_by);
            }
        ],
    ];

    $attributes2 = [
        [
            'attribute' => 'product_type_id',
            'value' => function ($data) {
                return \backend\helpers\ProductType::getTypeById($data->product_type_id);
            }
        ],
        [
            'attribute' => 'type_id',
            'value' => function ($data) {
                return \backend\helpers\CatType::getTypeById($data->type_id);
            }
        ],
    ];
    if (\Yii::$app->user->can('ViewCostPrice')) {
        $attributes2[] = [
            'attribute' => 'cost_price',
            'value' => function ($model) {
                return number_format($model->cost_price, 2);
            }
        ];
        $attributes2[] = [
            'attribute' => 'cost_avg',
            'label' => 'ต้นทุนเฉลี่ย',
            'format' => 'raw',
            'value' => function ($model) {
                $btnRecalc = Html::a('<i class="fa fa-sync-alt"></i> คำนวณใหม่', ['recalculate-cost-avg', 'id' => $model->id], [
                    'class' => 'btn btn-xs btn-outline-info ml-2',
                    'title' => 'คำนวณต้นทุนเฉลี่ยใหม่จากประวัติรายการ',
                    'data' => ['confirm' => 'ต้องการคำนวณต้นทุนเฉลี่ยใหม่ของสินค้านี้ใช่หรือไม่?'],
                ]);
                $btnHistory = Html::a('<i class="fa fa-history"></i> ดูที่มา', ['cost-history', 'search' => $model->name], [
                    'class' => 'btn btn-xs btn-outline-secondary ml-1',
                    'title' => 'แสดงที่มาการคำนวณราคาเฉลี่ย',
                ]);
                return '<strong>' . number_format((float)$model->cost_avg, 2) . '</strong> ' . $btnRecalc . $btnHistory;
            }
        ];
    }
    if (\Yii::$app->user->can('ViewSalePrice')) {
        $attributes2[] = [
            'attribute' => 'sale_price',
            'value' => function ($model) {
                return number_format($model->sale_price, 2);
            }
        ];
    }

    ?>
    <div class="row">
        <div class="col-lg-6">
            <?= DetailView::widget(['model' => $model,
                'attributes' => $attributes,]) ?>
        </div>
        <div class="col-lg-6">
            <?= DetailView::widget(['model' => $model,
                'attributes' => $attributes2,]) ?>
        </div>
    </div>
    <br/>
    <?php
    $searchModel = new StocktransSearch();
    $dataProvider = $searchModel->search([]);
    $dataProvider->query->where(['product_id' => $model->id]);
    $dataProvider->setSort(['defaultOrder' => ['id' => SORT_DESC]]);
    ?>
    <h5><b>ประวัติการทำรายการ</b></h5>
    <div class="row">
        <div class="col-lg-12">
            <div class="table-responsive">
                <?= GridView::widget([
                    'dataProvider' => $dataProvider,
                    // 'filterModel' => $searchModel,
                    'emptyCell' => '-',
                    'layout' => "{items}\n{summary}\n<div class='text-center'>{pager}</div>",
                    'summary' => "แสดง {begin} - {end} ของทั้งหมด {totalCount} รายการ",
                    'showOnEmpty' => false,
                    'responsive' => false,
                    'responsiveWrap' => false,
                    //    'bordered' => true,
                    //     'striped' => false,
                    //    'hover' => true,
                    'id' => 'product-grid',
                    'tableOptions' => ['class' => 'table table-hover table-bordered table-striped'],
                    'emptyText' => '<div style="color: red;text-align: center;"> <b>ไม่พบรายการไดๆ</b></div>',
                    'columns' => [
                        [
                            'class' => 'yii\grid\SerialColumn',
                            'headerOptions' => ['style' => 'text-align: center'],
                            'contentOptions' => ['style' => 'text-align: center'],
                        ],

                        [
                            'attribute' => 'journal_no',
                            'label' => 'เลขที่เอกสาร',
                            'value' => function ($data) {
                                if ($data->journal_trans_id) {
                                    return \backend\models\JournalTrans::findJournalNoFromStockTransId($data->journal_trans_id);
                                }
                                return '-';
                            }
                        ],
                        [
                            'label' => 'ประเภทกิจกรรม',
                            'headerOptions' => ['style' => 'text-align: center'],
                            'contentOptions' => ['style' => 'text-align: center'],
                            'value' => function ($data) {
                                $is_cancel = (strpos(strtolower($data->remark), 'cancel') !== false || strpos($data->remark, 'ยกเลิก') !== false);
                                
                                $list = \backend\models\JournalTrans::getTransactionTypeList();
                                $name = '';
                                if (isset($list[$data->trans_type_id]) && $data->trans_type_id > 0) {
                                    $name = $list[$data->trans_type_id];
                                } else if ($data->journal_trans_id) {
                                    $name = \backend\models\JournalTrans::findJournalTypeFromStockTransId($data->journal_trans_id);
                                } else {
                                    $name = 'ประวัติคืน/ปรับปรุง';
                                }
                                
                                if ($is_cancel && strpos($name, 'ยกเลิก') === false) {
                                    return 'ยกเลิก ' . $name;
                                }
                                return $name;
                            }
                        ],
                        [
                            'attribute' => 'trans_date',
                            'value' => function ($data) {
                                return date('d/m/Y H:i:s', strtotime($data->trans_date));
                            }
                        ],
                        [
                            'attribute' => 'product_id',
                            'value' => function ($data) {
                                return \backend\models\Product::findName($data->product_id);
                            }
                        ],
                        [
                            'attribute' => 'warehouse_id',
                            'value' => function ($data) {
                                return \backend\models\Warehouse::findName($data->warehouse_id);
                            }
                        ],
                        [
                            'attribute' => 'qty',
                            'headerOptions' => ['style' => 'text-align: right'],
                            'contentOptions' => ['style' => 'text-align: right'],
                            'value' => function ($data) {
                                return number_format($data->qty, 0);
                            }
                        ],
                        [
                            'attribute' => 'line_price',
                            'label' => 'ต้นทุน',
                            'headerOptions' => ['style' => 'text-align: right'],
                            'contentOptions' => ['style' => 'text-align: right'],
                            'visible' => \Yii::$app->user->can('ViewCostPrice'),
                            'value' => function ($data) {
                                $cost = (float)$data->line_price;
                                if ($cost <= 0 && $data->journal_trans_id) {
                                    $line = \common\models\JournalTransLine::find()
                                        ->where(['journal_trans_id' => $data->journal_trans_id, 'product_id' => $data->product_id])
                                        ->one();
                                    if ($line) {
                                        $cost = (float)($line->cost_price > 0 ? $line->cost_price : $line->line_price);
                                    }
                                }
                                if ($cost <= 0) {
                                    $cost = (float)\backend\models\Product::findCostAvgPrice($data->product_id);
                                }
                                return number_format($cost, 2);
                            }
                        ],
                        [
                            'label' => 'คงเหลือ',
                            'headerOptions' => ['style' => 'text-align: right'],
                            'contentOptions' => ['style' => 'text-align: right'],
                            'value' => function ($data) {
                                 // For stock trans, it's better to show the running balance at the time, 
                                 // but if we rely on journal_trans_line, we should check if it's a cancellation.
                                 $is_cancel = (strpos(strtolower($data->remark), 'cancel') !== false || strpos($data->remark, 'ยกเลิก') !== false);
                                 if ($is_cancel) {
                                     // Calculate current stock balance as fallback since line balance might be old or null
                                     $sum = \backend\models\Stocksum::find()->where(['product_id' => $data->product_id, 'warehouse_id' => $data->warehouse_id])->one();
                                     return $sum ? number_format($sum->qty, 0) : '-';
                                 }
                                 
                                 $line = \common\models\JournalTransLine::find()->where(['journal_trans_id' => $data->journal_trans_id, 'product_id' => $data->product_id, 'warehouse_id' => $data->warehouse_id])->one();
                                 if ($line != null && $line->balance !== null) {
                                     return number_format($line->balance, 0);
                                 }
                                 
                                 // Fallback if JournalTransLine is not found (e.g. for new products created from returns)
                                 $sum = \backend\models\Stocksum::find()->where(['product_id' => $data->product_id, 'warehouse_id' => $data->warehouse_id])->one();
                                 return $sum ? number_format($sum->qty, 0) : '-';
                            }
                        ],
                        [
                            'attribute' => 'stock_type_id',
                            'headerOptions' => ['style' => 'text-align: center'],
                            'contentOptions' => ['style' => 'text-align: center'],
                            'format' => 'html',
                            'value' => function ($data) {
                                if ($data->stock_type_id == 1) {
                                    return '<div class="btn btn-sm btn-success" style="text-align: center;">IN</div>';
                                } else if ($data->stock_type_id == 2) {
                                    return '<div class="btn btn-sm btn-danger" style="text-align: center;">OUT</div>';
                                }
                            }
                        ],
                        [
                            'attribute' => 'created_by',
                            'headerOptions' => ['style' => 'text-align: center'],
                            'contentOptions' => ['style' => 'text-align: center'],
                            'label' => 'ผู้ทํารายการ',
                            'value' => function ($data) {
                                return \backend\models\User::findName($data->created_by);
                            }
                        ],

                        //'created_at',
                        //'stock_type_id',
                    ],
                    'pager' => ['class' => LinkPager::className()],
                ]); ?>
            </div>
        </div>
    </div>


</div>
